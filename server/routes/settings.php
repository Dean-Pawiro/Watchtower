<?php
declare(strict_types=1);

/** @var Router $router */

const MIN_PASSWORD_LENGTH = 10;

function require_admin(array $user): void
{
    if (!$user['is_admin']) throw new HttpError(403, 'Admins only');
}

function valid_password(mixed $p): string
{
    if (!is_string($p) || strlen($p) < MIN_PASSWORD_LENGTH) {
        throw new HttpError(400, 'Use at least ' . MIN_PASSWORD_LENGTH . ' characters for the password');
    }
    if (strlen($p) > 1024) throw new HttpError(400, 'Password is too long');
    return $p;
}

// GET /api/settings — your settings
$router->get('/settings', function (array $params, array $user) {
    json_response(['watched_threshold' => watched_threshold($user['id'])]);
});

// POST /api/settings — body { watched_threshold: 0.5-1.0 }
$router->post('/settings', function (array $params, array $user) {
    $body = request_body();
    if (array_key_exists('watched_threshold', $body)) {
        $t = $body['watched_threshold'];
        if (!is_int($t) && !is_float($t) || $t < 0.5 || $t > 1.0) throw new HttpError(400, 'Watched threshold must be between 50% and 100%');
        q('INSERT INTO user_settings (user_id, setting_key, value) VALUES (?, ?, ?)
           ON DUPLICATE KEY UPDATE value = VALUES(value)', [$user['id'], 'watched_threshold', (string) round((float) $t, 2)]);
    }
    json_response(['watched_threshold' => watched_threshold($user['id'])]);
});

// POST /api/auth/password — body { current, password }; other sessions of this user are logged out
$router->post('/auth/password', function (array $params, array $user) {
    $body = request_body();
    $row = q_one('SELECT password_hash FROM users WHERE id = ?', [$user['id']]);
    check_login_rate_limit();
    if (!is_string($body['current'] ?? null) || !password_verify($body['current'], $row['password_hash'])) {
        record_failed_login();
        throw new HttpError(400, 'Current password is wrong');
    }
    $new = valid_password($body['password'] ?? null);
    q('UPDATE users SET password_hash = ? WHERE id = ?', [hash_password($new), $user['id']]);
    session_regenerate_id(true);
    q('DELETE FROM sessions WHERE user_id = ? AND session_id <> ?', [$user['id'], session_id()]);
    no_content();
});

// GET /api/users — admin: everyone with access
$router->get('/users', function (array $params, array $user) {
    require_admin($user);
    $users = q_all('SELECT u.id, u.username, u.display_name, u.avatar, u.avatar_color, u.is_admin, u.created_at, u.last_login_at,
                           u.unlock_method, u.pin_hash, u.failed_unlocks, GREATEST(COALESCE(TIMESTAMPDIFF(SECOND, NOW(), u.locked_until), 0), 0) AS lock_left,
                           (SELECT COUNT(*) FROM sessions s WHERE s.user_id = u.id AND s.expires > UNIX_TIMESTAMP()) AS devices,
                           (SELECT TIMESTAMPDIFF(SECOND, MAX(s.last_seen), NOW()) FROM sessions s
                             WHERE s.user_id = u.id AND s.expires > UNIX_TIMESTAMP()) AS seen_ago,
                           (SELECT GROUP_CONCAT(provider) FROM oauth_tokens t WHERE t.user_id = u.id) AS linked
                      FROM users u ORDER BY u.created_at');
    // Admin-only view across users (Dean, 9 Dec 2026): a progress row saved in the last
    // WATCHING_SEC means that person's player is running now (it saves every 15 s).
    $watching = [];
    foreach (q_all('SELECT p.user_id, p.season, p.episode, p.position_sec, p.duration_sec, m.type, m.tmdb_id, m.anilist_id, m.title, m.poster_path
                      FROM progress p JOIN media m ON m.id = p.media_id
                     WHERE p.updated_at >= NOW() - INTERVAL ? SECOND
                     ORDER BY p.updated_at DESC', [WATCHING_SEC]) as $p) {
        $watching[(int) $p['user_id']] ??= [
            'type' => $p['type'],
            'id' => (int) ($p['type'] === 'anime' ? $p['anilist_id'] : $p['tmdb_id']),
            'title' => $p['title'],
            'poster' => media_image($p['poster_path'], 'w92'),
            'season' => (int) $p['season'],
            'episode' => (int) $p['episode'],
            'position' => (int) $p['position_sec'],
            'duration' => $p['duration_sec'] === null ? null : (int) $p['duration_sec'],
        ];
    }
    // Possible account sharing (Dean, 10 Dec 2026, admins only): devices of one account
    // that are online at the same time, and on how many networks. IPv6 counts per /64,
    // since one home hands each device its own address; LAN addresses count as one.
    $online = [];
    foreach (q_all('SELECT user_id, ip FROM sessions
                     WHERE expires > UNIX_TIMESTAMP() AND last_seen >= NOW() - INTERVAL ? SECOND', [ONLINE_SEC]) as $s) {
        $online[(int) $s['user_id']][] = network_key((string) $s['ip']);
    }
    $backups = [];
    try { $backups = list_backups(); } catch (Throwable) {}
    json_response(['backup' => ['last' => isset($backups[0]) ? date('c', $backups[0]['time']) : null, 'count' => count($backups)], 'users' => array_map(fn ($u) => [
        'id' => (int) $u['id'],
        'username' => $u['username'],
        'display_name' => $u['display_name'],
        'avatar' => avatar_public($u),
        'unlock' => unlock_method($u),
        'has_pin' => !empty($u['pin_hash']),
        'pin_locked' => (int) $u['lock_left'] > 0,
        'devices' => (int) $u['devices'],
        'online' => isset($watching[(int) $u['id']]) || ($u['seen_ago'] !== null && (int) $u['seen_ago'] <= ONLINE_SEC),
        'seen_ago' => $u['seen_ago'] === null ? null : max(0, (int) $u['seen_ago']),
        'watching' => $watching[(int) $u['id']] ?? null,
        'online_devices' => count($online[(int) $u['id']] ?? []),
        'online_networks' => count(array_unique($online[(int) $u['id']] ?? [])),
        'is_admin' => (bool) $u['is_admin'],
        'created_at' => $u['created_at'],
        'last_login_at' => $u['last_login_at'],
        'linked' => $u['linked'] ? explode(',', $u['linked']) : [],
    ], $users)]);
});

// POST /api/users — admin: body { username, display_name, password, is_admin }
$router->post('/users', function (array $params, array $user) {
    require_admin($user);
    $body = request_body();
    $username = strtolower(trim((string) ($body['username'] ?? '')));
    if (!preg_match('/^[a-z0-9_.-]{2,64}$/', $username)) {
        throw new HttpError(400, 'Username: 2-64 characters, letters, numbers, . _ or -');
    }
    $name = trim((string) ($body['display_name'] ?? '')) ?: $username;
    $password = valid_password($body['password'] ?? null);
    if (q_one('SELECT id FROM users WHERE username = ?', [$username])) throw new HttpError(409, 'That username is taken');
    q('INSERT INTO users (username, display_name, password_hash, is_admin) VALUES (?, ?, ?, ?)',
      [$username, str_cut($name, 100), hash_password($password), !empty($body['is_admin']) ? 1 : 0]);
    json_response(['id' => (int) db()->lastInsertId()], 201);
});

// DELETE /api/users/{id} — admin: remove someone's access and all their data (not yourself)
$router->delete('/users/{id}', function (array $params, array $user) {
    require_admin($user);
    $id = (int) $params['id'];
    if ($id === $user['id']) throw new HttpError(400, 'You cannot remove yourself');
    delete_avatar_file(q_one('SELECT avatar FROM users WHERE id = ?', [$id])['avatar'] ?? null);
    q('DELETE FROM users WHERE id = ?', [$id]);
    no_content();
});
