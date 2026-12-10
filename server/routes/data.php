<?php
declare(strict_types=1);

/** @var Router $router */

// Your data as JSON: export everything you've tracked, or import such a file
// (merged: highest progress wins, nothing local is removed, nothing is sent to AniList/Trakt).

const EXPORT_VERSION = 1;

// GET /api/export — library, progress, history, skip times and settings
$router->get('/export', function (array $params, array $user) {
    $uid = $user['id'];
    $media = [];
    $ref = function (array $r) use (&$media): string {
        $key = (string) $r['media_id'];
        $media[$key] ??= [
            'type' => $r['type'], 'tmdb_id' => $r['tmdb_id'] === null ? null : (int) $r['tmdb_id'],
            'anilist_id' => $r['anilist_id'] === null ? null : (int) $r['anilist_id'], 'title' => $r['title'],
            'poster_path' => $r['poster_path'], 'backdrop_path' => $r['backdrop_path'],
            'year' => $r['year'] === null ? null : (int) $r['year'],
            'total_episodes' => $r['total_episodes'] === null ? null : (int) $r['total_episodes'],
        ];
        return $key;
    };
    $join = 'JOIN media m ON m.id = x.media_id';
    $cols = 'x.media_id, m.type, m.tmdb_id, m.anilist_id, m.title, m.poster_path, m.backdrop_path, m.year, m.total_episodes';

    $library = array_map(fn ($r) => ['media' => $ref($r), 'status' => $r['status'], 'rating' => $r['rating'] === null ? null : (int) $r['rating'],
        'rewatch_count' => (int) $r['rewatch_count'], 'started_at' => $r['started_at'], 'finished_at' => $r['finished_at']],
        q_all("SELECT $cols, x.status, x.rating, x.rewatch_count, x.started_at, x.finished_at FROM library x $join WHERE x.user_id = ?", [$uid]));
    $progress = array_map(fn ($r) => ['media' => $ref($r), 'season' => (int) $r['season'], 'episode' => (int) $r['episode'],
        'position_sec' => (int) $r['position_sec'], 'duration_sec' => $r['duration_sec'] === null ? null : (int) $r['duration_sec'], 'watched' => (bool) $r['watched']],
        q_all("SELECT $cols, x.season, x.episode, x.position_sec, x.duration_sec, x.watched FROM progress x $join WHERE x.user_id = ?", [$uid]));
    $history = array_map(fn ($r) => ['media' => $ref($r), 'season' => $r['season'] === null ? null : (int) $r['season'],
        'episode' => $r['episode'] === null ? null : (int) $r['episode'], 'watched_at' => $r['watched_at'], 'seconds' => $r['seconds'] === null ? null : (int) $r['seconds']],
        q_all("SELECT $cols, x.season, x.episode, x.watched_at, x.seconds FROM history x $join WHERE x.user_id = ? ORDER BY x.watched_at", [$uid]));
    $skip = array_map(fn ($r) => ['media' => $ref($r), 'kind' => $r['kind'], 'start' => (int) $r['start_sec'], 'end' => (int) $r['end_sec']],
        q_all("SELECT $cols, x.kind, x.start_sec, x.end_sec FROM skip_times x $join WHERE x.user_id = ?", [$uid]));
    $settings = [];
    foreach (q_all('SELECT setting_key, value FROM user_settings WHERE user_id = ?', [$uid]) as $s) $settings[$s['setting_key']] = $s['value'];

    json_response([
        'app' => 'watchtower', 'version' => EXPORT_VERSION, 'exported_at' => date('c'), 'username' => $user['username'],
        'media' => (object) $media, 'library' => $library, 'progress' => $progress, 'history' => $history,
        'skip_times' => $skip, 'settings' => (object) $settings,
    ]);
});

/** Local media.id for an exported media entry (catalog row created from the file if missing). */
function import_media(array $m): ?int
{
    $type = $m['type'] ?? null;
    if (!in_array($type, MEDIA_TYPES, true)) return null;
    $tmdb = is_int($m['tmdb_id'] ?? null) ? $m['tmdb_id'] : null;
    $anilist = is_int($m['anilist_id'] ?? null) ? $m['anilist_id'] : null;
    if ($type === 'anime' ? !$anilist : !$tmdb) return null;
    $id = find_media_id(['type' => $type, 'id' => $type === 'anime' ? $anilist : $tmdb]);
    if ($id) return $id;
    $str = fn ($v) => is_string($v) ? $v : null;
    $int = fn ($v) => is_int($v) ? $v : null;
    return upsert_media(['type' => $type, 'tmdb_id' => $type === 'anime' ? null : $tmdb, 'anilist_id' => $type === 'anime' ? $anilist : null,
        'title' => $str($m['title'] ?? null) ?? 'Untitled', 'poster_path' => $str($m['poster_path'] ?? null),
        'backdrop_path' => $str($m['backdrop_path'] ?? null), 'year' => $int($m['year'] ?? null), 'total_episodes' => $int($m['total_episodes'] ?? null)]);
}

/** "2026-12-09 11:00:00" style DATETIME from the file, or null. */
function import_time(mixed $v): ?string
{
    return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v) ? $v : null;
}

// POST /api/import — body: a file from /api/export. Merges into your data.
$router->post('/import', function (array $params, array $user) {
    set_time_limit(120);
    $d = request_body(20_000_000); // export files can be several MB
    if (($d['app'] ?? null) !== 'watchtower' || ($d['version'] ?? null) !== EXPORT_VERSION || !is_array($d['media'] ?? null)) {
        throw new HttpError(400, 'This is not a Watchtower export file');
    }
    $uid = $user['id'];
    $ids = [];
    foreach ($d['media'] as $key => $m) if (is_array($m) && ($id = import_media($m))) $ids[(string) $key] = $id;
    $mid = fn ($row) => is_array($row) ? ($ids[(string) ($row['media'] ?? '')] ?? null) : null;
    $count = ['library' => 0, 'progress' => 0, 'history' => 0, 'skip_times' => 0];

    db()->beginTransaction();
    try {
        foreach ($d['library'] ?? [] as $r) {
            if (!($m = $mid($r)) || !in_array($r['status'] ?? null, LIBRARY_STATUSES, true)) continue;
            $rating = is_int($r['rating'] ?? null) && $r['rating'] >= 1 && $r['rating'] <= 10 ? $r['rating'] : null;
            $count['library'] += q('INSERT IGNORE INTO library (user_id, media_id, status, rating, rewatch_count, started_at, finished_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$uid, $m, $r['status'], $rating, max(0, min(65535, (int) ($r['rewatch_count'] ?? 0))), import_time($r['started_at'] ?? null), import_time($r['finished_at'] ?? null)])->rowCount();
        }
        foreach ($d['progress'] ?? [] as $r) {
            if (!($m = $mid($r))) continue;
            $s = (int) ($r['season'] ?? 0); $e = (int) ($r['episode'] ?? 0);
            if ($s < 0 || $s > 1000 || $e < 0 || $e > 65535) continue;
            $changed = q('INSERT INTO progress (user_id, media_id, season, episode, position_sec, duration_sec, watched) VALUES (?, ?, ?, ?, ?, ?, ?)
               ON DUPLICATE KEY UPDATE watched = GREATEST(watched, VALUES(watched)), position_sec = GREATEST(position_sec, VALUES(position_sec)),
                                       duration_sec = COALESCE(duration_sec, VALUES(duration_sec))',
              [$uid, $m, $s, $e, max(0, min(172800, (int) ($r['position_sec'] ?? 0))),
               is_int($r['duration_sec'] ?? null) ? max(1, min(172800, $r['duration_sec'])) : null, !empty($r['watched']) ? 1 : 0]);
            if ($changed->rowCount() > 0) $count['progress']++; // 0 = already the same
        }
        foreach ($d['history'] ?? [] as $r) {
            if (!($m = $mid($r)) || !($at = import_time($r['watched_at'] ?? null))) continue;
            $s = is_int($r['season'] ?? null) ? $r['season'] : null; $e = is_int($r['episode'] ?? null) ? $r['episode'] : null;
            $exists = q_one('SELECT 1 AS ok FROM history WHERE user_id = ? AND media_id = ? AND watched_at = ? AND COALESCE(season, -1) = ? AND COALESCE(episode, -1) = ?',
                [$uid, $m, $at, $s ?? -1, $e ?? -1]);
            if ($exists) continue;
            q('INSERT INTO history (user_id, media_id, season, episode, watched_at, seconds) VALUES (?, ?, ?, ?, ?, ?)',
              [$uid, $m, $s, $e, $at, is_int($r['seconds'] ?? null) ? max(0, $r['seconds']) : null]);
            $count['history']++;
        }
        foreach ($d['skip_times'] ?? [] as $r) {
            if (!($m = $mid($r)) || !in_array($r['kind'] ?? null, ['intro', 'recap'], true)) continue;
            $a = (int) ($r['start'] ?? -1); $b = (int) ($r['end'] ?? -1);
            if ($a < 0 || $b <= $a || $b > 10800) continue;
            $count['skip_times'] += q('INSERT IGNORE INTO skip_times (user_id, media_id, kind, start_sec, end_sec) VALUES (?, ?, ?, ?, ?)', [$uid, $m, $r['kind'], $a, $b])->rowCount();
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
    json_response(['imported' => $count]);
});
