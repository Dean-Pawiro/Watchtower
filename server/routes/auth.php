<?php
declare(strict_types=1);

/** @var Router $router */

// POST /api/auth/login — public. Body is one of:
//   { user_id, pin }        a tile on the "Who's watching?" screen, unlocked by PIN
//   { user_id, password }   a tile unlocked by password
//   { username, password }  the classic form (a new device, or no tiles)
// Limits: 5 failures from one IP block it for 12 h (all forms), and 5 wrong
// PINs lock that user's PIN for 12 h (the password still works).
// With RECAPTCHA_SECRET set, a reCAPTCHA v3 token is checked first.
// Every attempt past the basic checks is written to login_events (src/activity.php).
$router->post('/auth/login', function () {
    $body = request_body();
    $userId = $body['user_id'] ?? null;
    $username = is_string($body['username'] ?? null) ? trim($body['username']) : '';
    $password = is_string($body['password'] ?? null) ? $body['password'] : '';
    $pin = is_string($body['pin'] ?? null) ? $body['pin'] : '';
    if (!is_int($userId) && $username === '') throw new HttpError(400, 'Choose who is watching');
    if ($password === '' && $pin === '') throw new HttpError(400, 'Enter your PIN or password');

    $method = $pin !== '' ? 'pin' : (is_int($userId) ? 'password' : 'username');
    $user = is_int($userId)
        ? q_one('SELECT ' . USER_COLUMNS . ', password_hash FROM users WHERE id = ?', [$userId])
        : q_one('SELECT ' . USER_COLUMNS . ', password_hash FROM users WHERE username = ?', [$username]);
    $uid = $user ? (int) $user['id'] : null;

    try {
        check_login_rate_limit();
    } catch (HttpError $e) {
        record_login_event($uid, $method, false, 'ip_blocked');
        throw $e;
    }
    try {
        verify_recaptcha($body['recaptcha'] ?? null);
    } catch (HttpError $e) {
        record_login_event($uid, $method, false, 'captcha');
        throw $e;
    }
    if ($user && $pin !== '') {
        try {
            check_pin_lock($user);
        } catch (HttpError $e) {
            record_login_event($uid, $method, false, 'pin_locked');
            throw $e;
        }
    }

    if ($pin !== '') {
        // A PIN only works while it is this user's unlock method
        $ok = $user && unlock_method($user) === 'pin' && password_verify($pin, $user['pin_hash']);
    } else {
        // For unknown users, still do one argon2id round so both paths take as long.
        $ok = $user ? password_verify($password, $user['password_hash']) : (hash_password($password) && false);
    }
    if (!$user || !$ok) {
        record_failed_login();
        if ($user && $pin !== '') record_failed_pin((int) $user['id']);
        record_login_event($uid, $method, false, !$user ? 'unknown_user' : ($pin !== '' ? 'wrong_pin' : 'wrong_password'));
        throw new HttpError(401, $pin !== '' ? 'Wrong PIN' : (is_int($userId) ? 'Wrong password' : 'Wrong username or password'));
    }

    clear_failed_logins();
    clear_pin_lock((int) $user['id']); // any good sign-in, PIN or password, unlocks the PIN
    if ($pin === '' && password_needs_rehash($user['password_hash'], PASSWORD_ARGON2ID)) {
        q('UPDATE users SET password_hash = ? WHERE id = ?', [hash_password($password), $user['id']]);
    }

    start_session();
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    q('UPDATE users SET last_login_at = NOW() WHERE id = ?', [$user['id']]);
    record_login_event($uid, $method, true);

    $user['failed_unlocks'] = 0;
    $user['lock_left'] = 0;
    json_response(['user' => public_user($user)]);
}, public: true);

// POST /api/auth/logout
$router->post('/auth/logout', function () {
    end_session();
    no_content();
});

// GET /api/auth/me — the logged-in user, or 401
$router->get('/auth/me', function (array $params, array $user) {
    json_response(['user' => $user]);
});
