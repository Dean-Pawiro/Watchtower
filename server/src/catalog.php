<?php
declare(strict_types=1);

// Turns TMDB/AniList responses into one shape for the client, and keeps the
// shared `media` catalog in step with them.

const MEDIA_TYPES = ['movie', 'tv', 'anime'];

/**
 * The Asian tab: East and Southeast Asian live action (anime keeps its own tab).
 * ko Korean, ja Japanese, zh Mandarin, cn Cantonese (TMDB's code), th Thai,
 * tl Filipino, id Indonesian, vi Vietnamese, ms Malay.
 */
/**
 * TMDB TV genres that mean a story: Drama, Crime, Mystery, Action & Adventure,
 * Sci-Fi & Fantasy, Comedy, Family, War & Politics, Western. TMDB marks many
 * music and variety shows "Scripted", but they carry none of these (or no genre).
 */
const STORY_TV_GENRES = '18|80|9648|10759|10765|35|10751|10768|37';

const ASIAN_LANGUAGES = ['ko', 'ja', 'zh', 'cn', 'th', 'tl', 'id', 'vi', 'ms'];

/**
 * Params for the shared row filter (? IS NULL OR m.type = ? OR asian...): $type is
 * null (everything), a media type, or 'asian' (movies/TV in ASIAN_LANGUAGES).
 */
const TYPE_FILTER_SQL = "(? IS NULL OR m.type = ? OR (? = 'asian' AND m.type <> 'anime' AND FIND_IN_SET(m.original_language, ?) > 0))";
function type_filter_params(?string $type): array
{
    return [$type, $type, $type, implode(',', ASIAN_LANGUAGES)];
}

/** Fills original_language for titles stored before migration 007 (a few per run). */
function backfill_media_language(int $limit = 25): int
{
    q("UPDATE media SET original_language = 'ja' WHERE type = 'anime' AND original_language IS NULL");
    $done = 0;
    foreach (q_all("SELECT id, type, tmdb_id FROM media
                     WHERE type IN ('movie', 'tv') AND original_language IS NULL AND tmdb_id IS NOT NULL
                     LIMIT $limit") as $m) {
        try {
            $d = get_details(['type' => $m['type'], 'id' => (int) $m['tmdb_id']]);
            q('UPDATE media SET original_language = ? WHERE id = ?', [str_cut((string) ($d['original_language'] ?? ''), 8), $m['id']]);
            $done++;
        } catch (Throwable $e) {
            error_log('[backfill] language for media ' . $m['id'] . ': ' . $e->getMessage());
        }
    }
    return $done;
}
const PROVIDER_REGIONS = ['SR', 'US']; // TMDB data for SR is thin; fall back to US

/** Validates a type + id pair from the URL or body. */
function parse_ref(mixed $type, mixed $id): array
{
    $n = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 4294967295]]);
    if (!in_array($type, MEDIA_TYPES, true) || $n === false) {
        throw new HttpError(400, 'Invalid media type or id');
    }
    return ['type' => $type, 'id' => $n];
}

function year_of(?string $date): ?int
{
    return $date && preg_match('/^\d{4}/', $date, $m) ? (int) $m[0] : null;
}

function round1(mixed $v): ?float
{
    return $v ? round((float) $v, 1) : null;
}

function strip_tags_text(?string $s): string
{
    if (!$s) return '';
    $s = preg_replace('#<br\s*/?>#i', "\n", $s);
    $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace("/\n{3,}/", "\n\n", $s));
}

function anime_title(?array $t): string
{
    return $t['english'] ?? $t['userPreferred'] ?? $t['romaji'] ?? $t['native'] ?? 'Untitled';
}

// ---- search results ----

function from_tmdb_result(array $r): array
{
    return [
        'type' => $r['media_type'],
        'id' => $r['id'],
        'title' => $r['title'] ?? $r['name'] ?? 'Untitled',
        'year' => year_of($r['release_date'] ?? $r['first_air_date'] ?? null),
        'poster' => tmdb_img($r['poster_path'] ?? null, 'w342'),
        'rating' => round1($r['vote_average'] ?? null),
        'source' => 'tmdb',
    ];
}

function from_anilist_result(array $m): array
{
    return [
        'type' => 'anime',
        'id' => $m['id'],
        'title' => anime_title($m['title'] ?? null),
        'year' => $m['seasonYear'] ?? $m['startDate']['year'] ?? null,
        'poster' => $m['coverImage']['large'] ?? null,
        'rating' => isset($m['averageScore']) ? $m['averageScore'] / 10 : null,
        'format' => $m['format'] ?? null,
        'source' => 'anilist',
    ];
}

// ---- details ----

function tmdb_providers(?array $wp): ?array
{
    $results = $wp['results'] ?? [];
    foreach (PROVIDER_REGIONS as $region) {
        if (empty($results[$region])) continue;
        $p = $results[$region];
        $map = fn ($list) => array_map(
            fn ($x) => ['name' => $x['provider_name'], 'logo' => tmdb_img($x['logo_path'] ?? null, 'w92')],
            $list ?? []
        );
        return [
            'region' => $region,
            'link' => $p['link'] ?? null,
            'flatrate' => $map($p['flatrate'] ?? null),
            'rent' => $map($p['rent'] ?? null),
            'buy' => $map($p['buy'] ?? null),
        ];
    }
    return null;
}

function tmdb_trailer_key(?array $videos): ?string
{
    $list = array_values(array_filter($videos['results'] ?? [], fn ($v) => ($v['site'] ?? '') === 'YouTube'));
    foreach ($list as $v) if ($v['type'] === 'Trailer' && !empty($v['official'])) return $v['key'];
    foreach ($list as $v) if ($v['type'] === 'Trailer') return $v['key'];
    return $list[0]['key'] ?? null;
}

/**
 * Age rating ("16", "PG-13") with its country, from the regions in TMDB_REGIONS
 * (SR first, then US). Movies: release_dates; series: content_ratings.
 */
function tmdb_certification(string $type, array $d): ?array
{
    foreach (TMDB_REGIONS as $region) {
        if ($type === 'movie') {
            foreach ($d['release_dates']['results'] ?? [] as $r) {
                if (($r['iso_3166_1'] ?? '') !== $region) continue;
                // theatrical (3) first, then any other release that has one
                $dates = $r['release_dates'] ?? [];
                usort($dates, fn ($a, $b) => (($a['type'] ?? 0) !== 3) <=> (($b['type'] ?? 0) !== 3));
                foreach ($dates as $x) {
                    if (trim($x['certification'] ?? '') !== '') return ['rating' => trim($x['certification']), 'region' => $region];
                }
            }
        } else {
            foreach ($d['content_ratings']['results'] ?? [] as $r) {
                if (($r['iso_3166_1'] ?? '') === $region && trim($r['rating'] ?? '') !== '') {
                    return ['rating' => trim($r['rating']), 'region' => $region];
                }
            }
        }
    }
    return null;
}

/** How long after a cinema release a movie without a digital date still counts as "not out". */
const MOVIE_DIGITAL_WAIT_DAYS = 120;

/**
 * When a title that isn't out yet comes out, for "Notify me": null once it's out.
 * kind: 'digital' (movie on streaming/VOD), 'release' (movie, no digital date known),
 * 'premiere' (a series' first episode), 'season' (the first episode of a new season).
 * date: YYYY-MM-DD, or null when the source has no date yet.
 * A movie in cinemas without a digital date counts as upcoming for MOVIE_DIGITAL_WAIT_DAYS;
 * a returning series with nothing scheduled waits for its next season.
 */
function upcoming_release(string $type, array $d): ?array
{
    $today = date('Y-m-d');
    $future = fn (?string $date) => $date !== null && $date !== '' && substr($date, 0, 10) > $today;

    if ($type === 'movie') {
        // TMDB digital dates (type 4) are hit-and-miss: the earliest one in our regions
        $digital = null;
        foreach ($d['release_dates']['results'] ?? [] as $r) {
            if (!in_array($r['iso_3166_1'] ?? '', TMDB_REGIONS, true)) continue;
            foreach ($r['release_dates'] ?? [] as $x) {
                if (($x['type'] ?? 0) === 4 && !empty($x['release_date'])) {
                    $day = substr($x['release_date'], 0, 10);
                    if ($digital === null || $day < $digital) $digital = $day;
                }
            }
        }
        if ($digital !== null) return $digital > $today ? ['kind' => 'digital', 'date' => $digital] : null;
        $release = $d['release_date'] ?? '';
        if ($future($release)) return ['kind' => 'release', 'date' => $release];
        if ($release !== '' && strtotime($release) > strtotime("-" . MOVIE_DIGITAL_WAIT_DAYS . " days")) {
            return ['kind' => 'digital', 'date' => null];
        }
        if ($release === '' && ($d['status'] ?? 'Released') !== 'Released') return ['kind' => 'release', 'date' => null];
        return null;
    }

    if ($type === 'tv') {
        $first = $d['first_air_date'] ?? '';
        if ($future($first)) return ['kind' => 'premiere', 'date' => $first];
        if ($first === '' && in_array($d['status'] ?? '', ['Planned', 'In Production', 'Pilot'], true)) {
            return ['kind' => 'premiere', 'date' => null];
        }
        $next = $d['next_episode_to_air'] ?? null;
        if ($next && (int) ($next['episode_number'] ?? 0) === 1 && $future($next['air_date'] ?? null)) {
            return ['kind' => 'season', 'date' => $next['air_date'], 'season' => (int) $next['season_number']];
        }
        $last = $d['last_episode_to_air'] ?? null;
        if (!$next && $last && ($d['status'] ?? '') === 'Returning Series') {
            return ['kind' => 'season', 'date' => null, 'season' => (int) $last['season_number'] + 1];
        }
        return null;
    }

    // anime (AniList)
    $next = $d['nextAiringEpisode'] ?? null;
    if (($d['status'] ?? '') === 'NOT_YET_RELEASED') {
        if ($next && (int) $next['episode'] === 1) return ['kind' => 'premiere', 'date' => date('Y-m-d', (int) $next['airingAt'])];
        $s = $d['startDate'] ?? [];
        $date = !empty($s['year']) && !empty($s['month']) && !empty($s['day'])
            ? sprintf('%04d-%02d-%02d', $s['year'], $s['month'], $s['day']) : null;
        return ['kind' => 'premiere', 'date' => $future($date) ? $date : null];
    }
    return null;
}

function from_tmdb_details(string $type, array $d): array
{
    $isTv = $type === 'tv';

    $seasons = null;
    if ($isTv) {
        $seasons = array_map(fn ($s) => [
            'season_number' => $s['season_number'],
            'name' => $s['name'],
            'episode_count' => $s['episode_count'] ?? null,
            'air_date' => $s['air_date'] ?? null,
            'poster' => tmdb_img($s['poster_path'] ?? null, 'w185'),
        ], $d['seasons'] ?? []);
        // Specials (season 0) last
        usort($seasons, fn ($a, $b) => ($a['season_number'] ?: 1e4) <=> ($b['season_number'] ?: 1e4));
    }

    $next = $isTv ? ($d['next_episode_to_air'] ?? null) : null;

    return [
        'type' => $type,
        'tmdb_id' => $d['id'],
        'anilist_id' => null,
        'title' => $isTv ? $d['name'] : $d['title'],
        'original_title' => $isTv ? ($d['original_name'] ?? null) : ($d['original_title'] ?? null),
        'original_language' => $d['original_language'] ?? null,
        'year' => year_of($isTv ? ($d['first_air_date'] ?? null) : ($d['release_date'] ?? null)),
        'overview' => $d['overview'] ?? '',
        'tagline' => $d['tagline'] ?? '',
        'genres' => array_column($d['genres'] ?? [], 'name'),
        'runtime' => $isTv ? ($d['episode_run_time'][0] ?? null) : (($d['runtime'] ?? 0) ?: null),
        'rating' => round1($d['vote_average'] ?? null),
        'status' => $d['status'] ?? null,
        'certification' => tmdb_certification($type, $d),
        'upcoming' => upcoming_release($type, $d),
        'fallback' => $d['_fallback'] ?? null, // 'trakt' while TMDB is unreachable
        'poster_path' => $d['poster_path'] ?? null,
        'backdrop_path' => $d['backdrop_path'] ?? null,
        'poster' => tmdb_img($d['poster_path'] ?? null, 'w342'),
        'backdrop' => tmdb_img($d['backdrop_path'] ?? null, 'w1280'),
        'trailer_youtube' => tmdb_trailer_key($d['videos'] ?? null),
        'total_episodes' => $isTv ? ($d['number_of_episodes'] ?? null) : null,
        'seasons' => $seasons,
        'next_episode' => $next ? [
            'season' => $next['season_number'],
            'episode' => $next['episode_number'],
            'air_date' => $next['air_date'] ?? null,
        ] : null,
        'cast' => array_map(fn ($c) => [
            'name' => $c['name'],
            'role' => $c['character'] ?? '',
            'photo' => tmdb_img($c['profile_path'] ?? null, 'w185'),
        ], array_slice($d['credits']['cast'] ?? [], 0, 12)),
        'providers' => tmdb_providers($d['watch/providers'] ?? null),
        'external_ids' => (object) ($d['external_ids'] ?? []),
        'recommendations' => array_map(
            fn ($r) => from_tmdb_result($r + ['media_type' => $type]),
            array_slice($d['recommendations']['results'] ?? [], 0, 12)
        ),
    ];
}

function from_anilist_details(array $m): array
{
    $nextAiring = $m['nextAiringEpisode'] ?? null;
    $aired = $nextAiring ? $nextAiring['episode'] - 1 : ($m['episodes'] ?? 0);
    $poster = $m['coverImage']['extraLarge'] ?? $m['coverImage']['large'] ?? null;

    $recs = [];
    foreach ($m['recommendations']['nodes'] ?? [] as $n) {
        $r = $n['mediaRecommendation'] ?? null;
        if ($r && ($r['type'] ?? '') === 'ANIME') $recs[] = from_anilist_result($r);
    }

    // Episode titles and thumbnails, where AniList has them (from the streaming sites)
    $episodes = [];
    foreach ($m['streamingEpisodes'] ?? [] as $e) {
        if (preg_match('/^Episode\s+(\d+)\s*(?:-\s*(.*))?$/u', $e['title'] ?? '', $x)) {
            $episodes[(int) $x[1]] ??= ['title' => trim($x[2] ?? '') ?: null, 'thumb' => $e['thumbnail'] ?? null];
        }
    }
    // This list is often another season's (e.g. a sequel's episodes on the first
    // season). Only trust it when it runs 1..n and fits the episode count.
    ksort($episodes);
    $keys = array_keys($episodes);
    $fits = $keys && $keys[0] === 1 && end($keys) === count($keys)
        && (empty($m['episodes']) || count($keys) <= $m['episodes'])
        && count($m['streamingEpisodes']) === count($keys);
    if (!$fits) $episodes = [];

    $relations = [];
    foreach ($m['relations']['edges'] ?? [] as $e) {
        $n = $e['node'] ?? null;
        if (!$n || ($n['type'] ?? '') !== 'ANIME' || in_array($e['relationType'], ['CHARACTER', 'OTHER', 'COMPILATION'], true)) continue;
        $relations[] = from_anilist_result($n) + ['relation' => $e['relationType'], 'status' => $n['status'] ?? null];
    }

    return [
        'type' => 'anime',
        'tmdb_id' => null,
        'anilist_id' => $m['id'],
        'title' => anime_title($m['title'] ?? null),
        'original_title' => $m['title']['native'] ?? $m['title']['romaji'] ?? null,
        'original_language' => 'ja',
        'year' => $m['seasonYear'] ?? $m['startDate']['year'] ?? null,
        'overview' => strip_tags_text($m['description'] ?? null),
        'tagline' => '',
        'genres' => $m['genres'] ?? [],
        'runtime' => $m['duration'] ?? null,
        'rating' => isset($m['averageScore']) ? $m['averageScore'] / 10 : null,
        'status' => $m['status'] ?? null,
        // AniList has no age ratings, only an adult flag
        'certification' => !empty($m['isAdult']) ? ['rating' => '18+', 'region' => null] : null,
        'upcoming' => upcoming_release('anime', $m),
        'format' => $m['format'] ?? null,
        'studios' => array_column($m['studios']['nodes'] ?? [], 'name'),
        'poster_path' => $poster,
        'backdrop_path' => $m['bannerImage'] ?? null,
        'poster' => $poster,
        'backdrop' => $m['bannerImage'] ?? null,
        'trailer_youtube' => ($m['trailer']['site'] ?? '') === 'youtube' ? $m['trailer']['id'] : null,
        'total_episodes' => $m['episodes'] ?? null,
        'aired_episodes' => $aired,
        'next_episode' => $nextAiring ? [
            'season' => 0,
            'episode' => $nextAiring['episode'],
            'air_date' => gmdate('c', (int) $nextAiring['airingAt']),
        ] : null,
        'seasons' => null,
        'cast' => array_map(fn ($e) => [
            'name' => $e['node']['name']['full'] ?? '',
            'role' => $e['role'] ?? '',
            'photo' => $e['node']['image']['medium'] ?? null,
        ], $m['characters']['edges'] ?? []),
        'providers' => null,
        'links' => array_values(array_map(
            fn ($l) => ['site' => $l['site'], 'url' => $l['url']],
            array_filter($m['externalLinks'] ?? [], fn ($l) => ($l['type'] ?? '') === 'STREAMING')
        )),
        'external_ids' => ['mal_id' => $m['idMal'] ?? null],
        'recommendations' => $recs,
        'relations' => $relations,
        'episode_info' => (object) $episodes,
    ];
}

function not_found_or(Throwable $e): Throwable
{
    if ($e instanceof UpstreamError && $e->upstreamStatus === 404) {
        return new HttpError(404, 'Title not found');
    }
    return $e;
}

/**
 * Fills anime episode_info from ani.zip, keeping AniList's own entries where
 * ani.zip has nothing. Only the title and watch pages call this, so imports and
 * home rows don't pay for the extra request. Never fails the page.
 */
function with_episode_info(array $d): array
{
    if ($d['type'] !== 'anime') return $d;
    try {
        $zip = anizip_episodes((int) $d['anilist_id']);
    } catch (Throwable $e) {
        error_log('[anizip] ' . $d['anilist_id'] . ': ' . $e->getMessage());
        return $d;
    }
    $info = (array) $d['episode_info'];
    foreach ($zip as $n => $z) {
        $own = $info[$n] ?? [];
        $info[$n] = [
            'title' => $z['title'] ?? $own['title'] ?? null,
            'thumb' => $z['thumb'] ?? $own['thumb'] ?? null,
            'overview' => $z['overview'],
            'air_date' => $z['air_date'],
            'runtime' => $z['runtime'],
        ];
    }
    ksort($info);
    $d['episode_info'] = (object) $info;
    return $d;
}

/** Full, normalized details for one title, from the cached sources. */
function get_details(array $ref): array
{
    try {
        if ($ref['type'] === 'anime') {
            $data = anilist_anime($ref['id']);
            if (empty($data['Media'])) throw new HttpError(404, 'Title not found');
            return from_anilist_details($data['Media']);
        }
        $d = $ref['type'] === 'movie' ? tmdb_movie($ref['id']) : tmdb_tv($ref['id']);
        return from_tmdb_details($ref['type'], $d);
    } catch (Throwable $e) {
        throw not_found_or($e);
    }
}

function get_season(int $tvId, int $season): array
{
    try {
        $s = tmdb_tv_season($tvId, $season);
    } catch (Throwable $e) {
        throw not_found_or($e);
    }
    return [
        'season_number' => $s['season_number'],
        'name' => $s['name'],
        'episodes' => array_map(fn ($e) => [
            'episode_number' => $e['episode_number'],
            'name' => $e['name'],
            'overview' => $e['overview'] ?? '',
            'air_date' => $e['air_date'] ?? null,
            'runtime' => $e['runtime'] ?? null,
            'still' => tmdb_img($e['still_path'] ?? null, 'w300'),
        ], $s['episodes'] ?? []),
    ];
}

// ---- local catalog ----

/** The media.id for a title, or null when it is not in the catalog yet. */
function find_media_id(array $ref): ?int
{
    $row = $ref['type'] === 'anime'
        ? q_one('SELECT id FROM media WHERE anilist_id = ?', [$ref['id']])
        : q_one('SELECT id FROM media WHERE type = ? AND tmdb_id = ?', [$ref['type'], $ref['id']]);
    return $row ? (int) $row['id'] : null;
}

/** Inserts or refreshes the catalog row from source details; returns media.id. */
function upsert_media(array $d): int
{
    q('INSERT INTO media (type, tmdb_id, anilist_id, title, poster_path, backdrop_path, year, original_language, total_episodes)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
       ON DUPLICATE KEY UPDATE
         id = LAST_INSERT_ID(id),
         title = VALUES(title),
         poster_path = VALUES(poster_path),
         backdrop_path = VALUES(backdrop_path),
         year = VALUES(year),
         original_language = COALESCE(VALUES(original_language), original_language),
         total_episodes = VALUES(total_episodes)', [
        $d['type'],
        $d['tmdb_id'],
        $d['anilist_id'],
        str_cut($d['title'], 255),
        str_cut($d['poster_path'], 255),
        str_cut($d['backdrop_path'], 255),
        $d['year'],
        isset($d['original_language']) ? str_cut((string) $d['original_language'], 8) : null,
        $d['total_episodes'],
    ]);
    return (int) db()->lastInsertId();
}
