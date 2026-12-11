<?php

declare(strict_types=1);

// Watchtower's own subtitles: search Wyzie (first) and SubDL (backup) by TMDB/IMDb id,
// and hand the chosen file to the client as UTF-8 text. Both keys stay in .env
// (WYZIE_API_KEY, SUBDL_API_KEY); provider URLs (SubDL's carry the key) never leave
// the server: the client only sees an opaque option id.

/** Languages offered in the subtitle picker (ISO 639-1 => name). */
const SUB_LANGS = [
    'en' => 'English', 'nl' => 'Dutch', 'es' => 'Spanish', 'fr' => 'French', 'de' => 'German',
    'pt' => 'Portuguese', 'it' => 'Italian', 'tr' => 'Turkish', 'ar' => 'Arabic', 'id' => 'Indonesian',
];

/**
 * What to search for: ['id' => TMDB or IMDb id, 'season' => ?int, 'episode' => ?int],
 * in TMDB's numbering; null when the title can't be matched (anime without mappings).
 */
function subtitle_target(array $ref, ?int $season, ?int $episode): ?array
{
    if ($ref['type'] === 'movie') return ['id' => (string) $ref['id'], 'season' => null, 'episode' => null];
    if ($ref['type'] === 'tv') {
        if (!$season || !$episode) return null;
        $t = episode_group_to_tmdb($ref['id'], $season, $episode);
        return $t ? ['id' => (string) $ref['id'], 'season' => $t[0], 'episode' => $t[1]] : null;
    }
    // anime: ani.zip maps AniList ids to IMDb/TMDB and episodes to season/episode
    $map = anizip_mapping($ref['id']);
    $id = $map['imdb'] ?? $map['tmdb'] ?? null;
    if (!$id) return null;
    if ($map['movie'] || !$episode) return ['id' => $id, 'season' => null, 'episode' => null];
    [$s, $e] = $map['episodes'][$episode] ?? [1, $episode];
    return ['id' => $id, 'season' => $s, 'episode' => $e];
}

/** ani.zip ids for an anime: ['imdb', 'tmdb', 'movie', 'episodes' => [n => [season, episode]]]. */
function anizip_mapping(int $anilistId): array
{
    try {
        return cached('anizip.map:' . $anilistId, 24 * 3600, function () use ($anilistId) {
            [$status, $body] = http_request('anizip', 'GET',
                'https://api.ani.zip/mappings?anilist_id=' . $anilistId, ['Accept: application/json']);
            if ($status === 404) return ['imdb' => null, 'tmdb' => null, 'movie' => false, 'episodes' => []];
            $data = json_decode($body, true);
            if ($status !== 200 || !is_array($data)) throw new UpstreamError('anizip', $status, 'bad response');
            $m = $data['mappings'] ?? [];
            $eps = [];
            foreach ($data['episodes'] ?? [] as $key => $e) {
                if (!ctype_digit((string) $key) || !is_array($e)) continue;
                $s = (int) ($e['seasonNumber'] ?? 0);
                $n = (int) ($e['episodeNumber'] ?? 0);
                if ($s > 0 && $n > 0) $eps[(int) $key] = [$s, $n];
            }
            $imdb = $m['imdb_id'] ?? null;
            return [
                'imdb' => is_string($imdb) && preg_match('/^tt\d+$/', $imdb) ? $imdb : null,
                'tmdb' => isset($m['themoviedb_id']) && ctype_digit((string) $m['themoviedb_id']) ? (string) $m['themoviedb_id'] : null,
                'movie' => ($m['type'] ?? '') === 'MOVIE',
                'episodes' => $eps,
            ];
        });
    } catch (Throwable $e) {
        error_log("[subtitles] ani.zip $anilistId: " . $e->getMessage());
        return ['imdb' => null, 'tmdb' => null, 'movie' => false, 'episodes' => []];
    }
}

/**
 * Subtitle files for a target in one language, best first: made by people before
 * machine translations, without hearing-impaired notes before with. Each option:
 * { id, label, release, machine, hi, provider }. Cached 3 days (6 h when empty).
 */
function subtitle_options(array $target, string $lang): array
{
    $key = 'subs:' . $lang . ':' . $target['id'] . ':' . ($target['season'] ?? '') . ':' . ($target['episode'] ?? '');
    $hit = q_one('SELECT body FROM api_cache WHERE cache_key = ? AND expires_at > NOW()', [cache_key($key)]);
    if ($hit) return json_decode($hit['body'], true) ?: [];

    $options = [];
    foreach (['wyzie_search', 'subdl_search'] as $search) {
        try {
            foreach ($search($target, $lang) as $o) $options[] = $o;
        } catch (Throwable $e) {
            error_log("[subtitles] $search: " . $e->getMessage());
        }
    }
    // stable sort: people-made first, then without hearing-impaired notes, then provider order
    $i = 0;
    foreach ($options as &$o) $o['_i'] = $i++;
    unset($o);
    usort($options, fn ($a, $b) => [$a['machine'], $a['hi'], $a['_i']] <=> [$b['machine'], $b['hi'], $b['_i']]);
    $out = [];
    foreach (array_slice($options, 0, 20) as $o) {
        $id = substr(sha1($o['url']), 0, 16);
        q('INSERT INTO api_cache (cache_key, body, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 7 DAY))
           ON DUPLICATE KEY UPDATE body = VALUES(body), expires_at = VALUES(expires_at)',
          ['subsrc:' . $id, json_encode(['provider' => $o['provider'], 'url' => $o['url'], 'name' => $o['release']])]);
        $out[] = ['id' => $id] + array_intersect_key($o, array_flip(['label', 'release', 'machine', 'hi', 'provider']));
    }
    q('INSERT INTO api_cache (cache_key, body, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))
       ON DUPLICATE KEY UPDATE body = VALUES(body), expires_at = VALUES(expires_at)',
      [cache_key($key), json_encode($out), $out ? 3 * 86400 : 6 * 3600]);
    return $out;
}

/** Wyzie (sub.wyzie.io): plain srt/vtt files; flags machine and AI translations. */
function wyzie_search(array $t, string $lang): array
{
    $key = env('WYZIE_API_KEY');
    if (!$key) return [];
    $q = ['id' => $t['id'], 'language' => $lang, 'key' => $key];
    if ($t['season']) $q += ['season' => $t['season'], 'episode' => $t['episode']];
    [$status, $body] = http_request('wyzie', 'GET', 'https://sub.wyzie.io/search?' . http_build_query($q), ['Accept: application/json']);
    if ($status === 404) return [];
    $data = json_decode($body, true);
    if ($status !== 200 || !is_array($data)) throw new UpstreamError('wyzie', $status, 'bad response');
    $out = [];
    foreach ($data as $r) {
        $url = (string) ($r['url'] ?? '');
        if (!str_starts_with($url, 'https://') || !in_array($r['format'] ?? 'srt', ['srt', 'vtt'], true)) continue;
        $machine = !empty($r['machine']) || !empty($r['ai']);
        $release = trim((string) ($r['release'] ?? '')) ?: trim((string) ($r['fileName'] ?? ''));
        $out[] = [
            'provider' => 'wyzie', 'url' => $url, 'release' => str_cut($release ?: 'Subtitles', 160),
            'machine' => $machine, 'hi' => !empty($r['isHearingImpaired']),
            'label' => $machine ? 'Machine translation' : ($release ?: 'Subtitles'),
        ];
    }
    return $out;
}

/** SubDL (api.subdl.com): zip downloads; only results for this exact episode. */
function subdl_search(array $t, string $lang): array
{
    $key = env('SUBDL_API_KEY');
    if (!$key) return [];
    $q = ['api_key' => $key, 'languages' => strtoupper($lang), 'subs_per_page' => 30];
    $q += str_starts_with($t['id'], 'tt') ? ['imdb_id' => $t['id']] : ['tmdb_id' => $t['id']];
    if ($t['season']) $q += ['type' => 'tv', 'season_number' => $t['season'], 'episode_number' => $t['episode']];
    else $q += ['type' => 'movie'];
    [$status, $body] = http_request('subdl', 'GET', 'https://api.subdl.com/api/v1/subtitles?' . http_build_query($q), ['Accept: application/json']);
    $data = json_decode($body, true);
    if ($status !== 200 || !is_array($data)) throw new UpstreamError('subdl', $status, 'bad response');
    if (empty($data['status'])) return []; // "no subtitles found" also comes as status false
    $out = [];
    foreach ($data['subtitles'] ?? [] as $r) {
        if ($t['season']) {
            // SubDL also returns season packs and other seasons: keep this episode only
            if ((int) ($r['season'] ?? -1) !== $t['season'] || (int) ($r['episode'] ?? -1) !== $t['episode']) continue;
        }
        $path = (string) ($r['url'] ?? '');
        if (!str_starts_with($path, '/subtitle/')) continue;
        $release = trim((string) ($r['release_name'] ?? $r['name'] ?? '')) ?: 'Subtitles';
        $out[] = [
            'provider' => 'subdl', 'url' => 'https://dl.subdl.com' . $path, 'release' => str_cut($release, 160),
            'machine' => false, 'hi' => !empty($r['hi']), 'label' => $release,
        ];
    }
    return $out;
}

/** The subtitle file for an option id as UTF-8 text (srt or vtt); cached 30 days. */
function subtitle_file(string $id): array
{
    $src = q_one('SELECT body FROM api_cache WHERE cache_key = ?', ['subsrc:' . $id]);
    if (!$src) throw new HttpError(404, 'Subtitle not found; search again');
    $src = json_decode($src['body'], true);
    return cached('subfile:' . $id, 30 * 86400, function () use ($src) {
        [$status, $body] = http_request($src['provider'], 'GET', $src['url'], []);
        if ($status !== 200 || $body === '') throw new UpstreamError($src['provider'], $status, 'download failed');
        if (str_starts_with($body, "PK\x03\x04")) $body = subtitle_from_zip($body);
        return ['name' => $src['name'], 'text' => subtitle_utf8($body)];
    });
}

/** The first .srt/.vtt in a zip (SubDL). */
function subtitle_from_zip(string $zip): string
{
    if (!class_exists('ZipArchive')) throw new HttpError(502, 'The server cannot unpack zip files');
    $tmp = tempnam(sys_get_temp_dir(), 'wtsub');
    file_put_contents($tmp, $zip);
    try {
        $z = new ZipArchive();
        if ($z->open($tmp) !== true) throw new HttpError(502, 'Broken subtitle archive');
        for ($i = 0; $i < $z->numFiles; $i++) {
            if (preg_match('/\.(srt|vtt)$/i', (string) $z->getNameIndex($i))) {
                $text = (string) $z->getFromIndex($i);
                $z->close();
                return $text;
            }
        }
        $z->close();
        throw new HttpError(502, 'No subtitle file in the archive');
    } finally {
        @unlink($tmp);
    }
}

/** Subtitle text as UTF-8 without BOM (older files are often Windows-1252). */
function subtitle_utf8(string $s): string
{
    if (str_starts_with($s, "\xEF\xBB\xBF")) $s = substr($s, 3);
    elseif (str_starts_with($s, "\xFF\xFE") && function_exists('mb_convert_encoding')) $s = mb_convert_encoding(substr($s, 2), 'UTF-8', 'UTF-16LE');
    if (!preg_match('//u', $s)) {
        $s = function_exists('mb_convert_encoding') ? mb_convert_encoding($s, 'UTF-8', 'Windows-1252')
            : (string) iconv('Windows-1252', 'UTF-8//IGNORE', $s);
    }
    return str_replace("\r\n", "\n", $s);
}
