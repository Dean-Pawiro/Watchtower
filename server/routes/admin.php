<?php
declare(strict_types=1);

/** @var Router $router */

// The Users tab in Settings (Dean, 9 Dec 2026). Admins only: every route here
// starts with require_admin(). The older GET/POST/DELETE /users routes live in
// routes/settings.php.

// GET /api/admin/activity?user=&result=ok|failed&before= — sign-in log, newest first, 100 per page
$router->get('/admin/activity', function (array $params, array $user) {
    require_admin($user);
    $where = [];
    $args = [];
    if (isset($_GET['user']) && ctype_digit((string) $_GET['user'])) { $where[] = 'e.user_id = ?'; $args[] = (int) $_GET['user']; }
    if (($_GET['user'] ?? '') === 'unknown') $where[] = 'e.user_id IS NULL';
    if (($_GET['result'] ?? '') === 'ok') $where[] = 'e.success = 1';
    if (($_GET['result'] ?? '') === 'failed') $where[] = 'e.success = 0';
    if (isset($_GET['before']) && ctype_digit((string) $_GET['before'])) { $where[] = 'e.id < ?'; $args[] = (int) $_GET['before']; }
    // only fixed SQL fragments are joined here; every value goes through ?
    $rows = q_all('SELECT e.id, e.user_id, u.display_name, e.method, e.success, e.reason, e.ip, e.country, e.user_agent,
                          e.browser_tz, e.browser_lang, e.created_at
                     FROM login_events e LEFT JOIN users u ON u.id = e.user_id'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY e.id DESC LIMIT 101', $args);
    $more = count($rows) > 100;
    $rows = array_slice($rows, 0, 100);

    $since = q_one('SELECT SUM(success = 1) AS ok, SUM(success = 0) AS failed, COUNT(DISTINCT ip) AS ips
                      FROM login_events WHERE created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)');
    json_response([
        'events' => array_map(fn ($e) => [
            'id' => (int) $e['id'],
            'user' => $e['user_id'] ? ['id' => (int) $e['user_id'], 'name' => $e['display_name']] : null,
            'method' => $e['method'],
            'success' => (bool) $e['success'],
            'reason' => $e['reason'],
            'at' => $e['created_at'],
            'device' => describe_device($e['user_agent']),
            'user_agent' => $e['user_agent'],
            'browser' => ['tz' => $e['browser_tz'], 'lang' => $e['browser_lang']],
        ] + activity_place($e['ip'], $e['country']), $rows),
        'more' => $more,
        'last_day' => ['ok' => (int) $since['ok'], 'failed' => (int) $since['failed'], 'ips' => (int) $since['ips']],
        'keep_days' => LOGIN_EVENTS_KEEP_DAYS,
        'geoip' => (bool) q_one('SELECT 1 AS x FROM ip_country LIMIT 1'),
    ]);
});

// GET /api/admin/sessions — every signed-in device. Ids are hashes: the real session id never leaves the server.
$router->get('/admin/sessions', function (array $params, array $user) {
    require_admin($user);
    $current = session_id();
    $rows = q_all('SELECT s.session_id, s.user_id, u.display_name, s.ip, s.user_agent, s.created_at, s.last_seen,
                          TIMESTAMPDIFF(SECOND, s.last_seen, NOW()) AS seen_ago
                     FROM sessions s JOIN users u ON u.id = s.user_id
                    WHERE s.expires > ? ORDER BY s.last_seen DESC', [time()]);
    json_response(['sessions' => array_map(fn ($s) => [
        'id' => hash('sha256', $s['session_id']),
        'user' => ['id' => (int) $s['user_id'], 'name' => $s['display_name']],
        'device' => describe_device($s['user_agent']),
        'user_agent' => $s['user_agent'],
        'signed_in' => $s['created_at'],
        'last_seen' => $s['last_seen'],
        'current' => $s['session_id'] === $current,
        // same rule as the users' dots: a request within ONLINE_SEC (5 min)
        'online' => $s['seen_ago'] !== null && (int) $s['seen_ago'] <= ONLINE_SEC,
    ] + activity_place($s['ip'], null), $rows)]);
});

// DELETE /api/admin/sessions/{id} — signs that device out
$router->delete('/admin/sessions/{id}', function (array $params, array $user) {
    require_admin($user);
    if (!preg_match('/^[a-f0-9]{64}$/', $params['id'])) throw new HttpError(400, 'Unknown device');
    foreach (q_all('SELECT session_id FROM sessions WHERE user_id IS NOT NULL') as $s) {
        if (hash_equals(hash('sha256', $s['session_id']), $params['id'])) {
            if ($s['session_id'] === session_id()) throw new HttpError(400, 'That is this device. Use Switch profile instead.');
            q('DELETE FROM sessions WHERE session_id = ?', [$s['session_id']]);
            no_content();
        }
    }
    throw new HttpError(404, 'That device is already signed out');
});

// GET /api/admin/blocks — IPs blocked for 12 h and locked PINs
$router->get('/admin/blocks', function (array $params, array $user) {
    require_admin($user);
    q('DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL ? SECOND)', [LOGIN_WINDOW_SEC]);
    $ips = q_all('SELECT ip, COUNT(*) AS failures, MAX(attempted_at) AS last_try,
                         TIMESTAMPDIFF(SECOND, NOW(), DATE_ADD(MIN(attempted_at), INTERVAL ? SECOND)) AS left_sec
                    FROM login_attempts GROUP BY ip ORDER BY last_try DESC', [LOGIN_WINDOW_SEC]);
    $pins = q_all('SELECT id, display_name, failed_unlocks,
                          TIMESTAMPDIFF(SECOND, NOW(), locked_until) AS left_sec
                     FROM users WHERE locked_until > NOW() OR failed_unlocks > 0');
    json_response([
        'ips' => array_map(fn ($r) => [
            'failures' => (int) $r['failures'],
            'blocked' => (int) $r['failures'] >= LOGIN_MAX_ATTEMPTS,
            'last_try' => $r['last_try'],
            'left_sec' => max(0, (int) $r['left_sec']),
        ] + activity_place($r['ip'], null), $ips),
        'pins' => array_map(fn ($r) => [
            'user' => ['id' => (int) $r['id'], 'name' => $r['display_name']],
            'failures' => (int) $r['failed_unlocks'],
            'locked' => (int) $r['left_sec'] > 0,
            'left_sec' => max(0, (int) $r['left_sec']),
        ], $pins),
        'max' => LOGIN_MAX_ATTEMPTS,
    ]);
});

// POST /api/admin/unblock — body { ip } or { user_id } (clears that PIN lock)
$router->post('/admin/unblock', function (array $params, array $user) {
    require_admin($user);
    $body = request_body();
    if (is_string($body['ip'] ?? null) && filter_var($body['ip'], FILTER_VALIDATE_IP)) {
        q('DELETE FROM login_attempts WHERE ip = ?', [$body['ip']]);
    } elseif (is_int($body['user_id'] ?? null)) {
        clear_pin_lock($body['user_id']);
    } else {
        throw new HttpError(400, 'Nothing to unblock');
    }
    no_content();
});

// POST /api/users/{id} — admin: body { is_admin?, password?, clear_pin? }
// A new password or a cleared PIN signs that user out everywhere.
$router->post('/users/{id}', function (array $params, array $user) {
    require_admin($user);
    $id = (int) $params['id'];
    if (!q_one('SELECT id FROM users WHERE id = ?', [$id])) throw new HttpError(404, 'No such user');
    $body = request_body();
    $signOut = false;
    if (array_key_exists('is_admin', $body)) {
        if ($id === $user['id'] && !$body['is_admin']) throw new HttpError(400, 'You cannot remove your own admin rights');
        q('UPDATE users SET is_admin = ? WHERE id = ?', [$body['is_admin'] ? 1 : 0, $id]);
    }
    if (array_key_exists('password', $body)) {
        q('UPDATE users SET password_hash = ? WHERE id = ?', [hash_password(valid_password($body['password'])), $id]);
        $signOut = true;
    }
    if (!empty($body['clear_pin'])) {
        q("UPDATE users SET unlock_method = 'password', pin_hash = NULL, failed_unlocks = 0, locked_until = NULL WHERE id = ?", [$id]);
        $signOut = true;
    }
    if ($signOut) {
        $id === $user['id']
            ? q('DELETE FROM sessions WHERE user_id = ? AND session_id <> ?', [$id, session_id()])
            : q('DELETE FROM sessions WHERE user_id = ?', [$id]);
    }
    no_content();
});

// GET /api/admin/users/{id}/watched — admin: a small overview of what someone has watched
// (Dean, 12 Dec 2026): how many movies, series and anime, and per title the last episode
// they watched, newest first. Same admin-only exception as "Watching now" in GET /api/users.
$router->get('/admin/users/{id}/watched', function (array $params, array $user) {
    require_admin($user);
    $id = (int) $params['id'];
    if (!q_one('SELECT id FROM users WHERE id = ?', [$id])) throw new HttpError(404, 'No such user');

    $counts = ['movie' => 0, 'tv' => 0, 'anime' => 0, 'episodes' => 0];
    foreach (q_all('SELECT m.type, COUNT(DISTINCT p.media_id) AS titles, SUM(p.watched = 1 AND m.type <> \'movie\') AS episodes
                      FROM progress p JOIN media m ON m.id = p.media_id
                     WHERE p.user_id = ? AND (p.watched = 1 OR p.position_sec > 0)
                     GROUP BY m.type', [$id]) as $c) {
        $counts[$c['type']] = (int) $c['titles'];
        $counts['episodes'] += (int) $c['episodes'];
    }

    // the newest progress row per title is the one we show
    $titles = [];
    foreach (q_all('SELECT p.media_id, p.season, p.episode, p.position_sec, p.duration_sec, p.watched, p.updated_at,
                           m.type, m.tmdb_id, m.anilist_id, m.title, m.poster_path
                      FROM progress p JOIN media m ON m.id = p.media_id
                     WHERE p.user_id = ? AND (p.watched = 1 OR p.position_sec > 0)
                     ORDER BY p.updated_at DESC LIMIT 1000', [$id]) as $p) {
        $mid = (int) $p['media_id'];
        if (isset($titles[$mid])) continue;
        $titles[$mid] = [
            'type' => $p['type'],
            'id' => (int) ($p['type'] === 'anime' ? $p['anilist_id'] : $p['tmdb_id']),
            'title' => $p['title'],
            'poster' => media_image($p['poster_path'], 'w92'),
            'season' => (int) $p['season'],
            'episode' => (int) $p['episode'],
            'position' => (int) $p['position_sec'],
            'duration' => $p['duration_sec'] === null ? null : (int) $p['duration_sec'],
            'watched' => (bool) $p['watched'],
            'at' => $p['updated_at'],
        ];
        if (count($titles) >= 40) break;
    }
    json_response(['counts' => $counts, 'titles' => array_values($titles)]);
});
