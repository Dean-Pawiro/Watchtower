<?php
declare(strict_types=1);

/** @var Router $router */

// GET /api/auth/profiles — public: the "Who's watching?" tiles (nickname, picture,
// PIN or password) and the reCAPTCHA site key (public by design; null when off)
$router->get('/auth/profiles', function () {
    json_response(['profiles' => profile_list(), 'recaptcha_site_key' => recaptcha_site_key()]);
}, public: true);

// GET /api/avatars/{file} — public: an uploaded picture (the tiles show before login)
$router->get('/avatars/{file}', function (array $params) {
    $file = $params['file'];
    $path = AVATAR_DIR . '/' . $file;
    if (!preg_match('/^\d+-[a-f0-9]{16}\.jpg$/', $file) || !is_file($path)) throw new HttpError(404, 'Not found');
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: public, max-age=31536000, immutable'); // a new picture gets a new name
    readfile($path);
    exit;
}, public: true);

// POST /api/me/profile — body { display_name?, avatar_icon?, avatar_color? }; picking an icon drops an upload
$router->post('/me/profile', function (array $params, array $user) {
    $body = request_body();
    $row = q_one('SELECT avatar, avatar_color FROM users WHERE id = ?', [$user['id']]);
    $name = $user['display_name'];
    $avatar = $row['avatar'];
    $color = $row['avatar_color'];
    if (array_key_exists('display_name', $body)) {
        $name = trim((string) $body['display_name']);
        if (!preg_match('/^.{1,30}$/su', $name)) throw new HttpError(400, 'A nickname is 1 to 30 characters');
    }
    if (array_key_exists('avatar_icon', $body)) {
        if (!in_array($body['avatar_icon'], AVATAR_ICONS, true)) throw new HttpError(400, 'Unknown picture');
        delete_avatar_file($avatar);
        $avatar = 'icon:' . $body['avatar_icon'];
    }
    if (array_key_exists('avatar_color', $body)) {
        if (!is_string($body['avatar_color']) || !preg_match('/^#[0-9a-f]{6}$/i', $body['avatar_color'])) throw new HttpError(400, 'Unknown colour');
        $color = strtolower($body['avatar_color']);
    }
    q('UPDATE users SET display_name = ?, avatar = ?, avatar_color = ? WHERE id = ?', [$name, $avatar, $color, $user['id']]);
    json_response(['user' => public_user(q_one('SELECT ' . USER_COLUMNS . ' FROM users WHERE id = ?', [$user['id']]))]);
});

// POST /api/me/avatar — body: the image itself (Content-Type image/*), up to 6 MB
$router->post('/me/avatar', function (array $params, array $user) {
    if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'image/')) throw new HttpError(415, 'Send an image');
    $bytes = file_get_contents('php://input', false, null, 0, AVATAR_MAX_BYTES + 1) ?: '';
    if ($bytes === '') throw new HttpError(400, 'No picture received');
    $name = save_avatar_upload((int) $user['id'], $bytes);
    $old = q_one('SELECT avatar FROM users WHERE id = ?', [$user['id']])['avatar'];
    q('UPDATE users SET avatar = ? WHERE id = ?', ['upload:' . $name, $user['id']]);
    delete_avatar_file($old);
    json_response(['user' => public_user(q_one('SELECT ' . USER_COLUMNS . ' FROM users WHERE id = ?', [$user['id']]))]);
});

// POST /api/me/unlock — body { current_password, method: 'pin'|'password', pin? }
// Choosing PIN needs a new PIN (or keeps the one set); the password confirms it's you.
$router->post('/me/unlock', function (array $params, array $user) {
    $body = request_body();
    check_login_rate_limit();
    $row = q_one('SELECT password_hash, pin_hash FROM users WHERE id = ?', [$user['id']]);
    if (!is_string($body['current_password'] ?? null) || !password_verify($body['current_password'], $row['password_hash'])) {
        record_failed_login();
        throw new HttpError(400, 'Current password is wrong');
    }
    $method = $body['method'] ?? '';
    if ($method === 'pin') {
        $pinHash = $row['pin_hash'];
        if (isset($body['pin']) && $body['pin'] !== '') $pinHash = hash_password(valid_pin($body['pin']));
        if (!$pinHash) throw new HttpError(400, 'Choose a PIN');
        q("UPDATE users SET unlock_method = 'pin', pin_hash = ?, failed_unlocks = 0, locked_until = NULL WHERE id = ?", [$pinHash, $user['id']]);
    } elseif ($method === 'password') {
        q("UPDATE users SET unlock_method = 'password', pin_hash = NULL, failed_unlocks = 0, locked_until = NULL WHERE id = ?", [$user['id']]);
    } else {
        throw new HttpError(400, 'Choose PIN or password');
    }
    json_response(['user' => public_user(q_one('SELECT ' . USER_COLUMNS . ' FROM users WHERE id = ?', [$user['id']]))]);
});
