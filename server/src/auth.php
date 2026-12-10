<?php
declare(strict_types=1);

const LOGIN_MAX_ATTEMPTS = 5;
const LOGIN_WINDOW_SEC = 12 * 3600; // 5 failures from one IP block it for 12 hours

function public_user(array $u): array
{
    return [
        'id' => (int) $u['id'],
        'username' => $u['username'],
        'display_name' => $u['display_name'],
        'is_admin' => (bool) $u['is_admin'],
        'avatar' => avatar_public($u),
        'unlock' => unlock_method($u),
        'has_pin' => !empty($u['pin_hash']),
    ];
}

/** Returns the logged-in user, or answers 401. */
function require_auth(): array
{
    // No cookie: don't create a session row for an anonymous request.
    if (empty($_COOKIE[SESSION_COOKIE])) throw new HttpError(401, 'Not logged in');

    start_session();
    $userId = $_SESSION['user_id'] ?? null;
    if (!$userId) {
        end_session(); // drop the empty session strict mode just issued
        throw new HttpError(401, 'Not logged in');
    }

    $user = q_one('SELECT ' . USER_COLUMNS . ' FROM users WHERE id = ?', [$userId]);
    if (!$user) {
        end_session();
        throw new HttpError(401, 'Not logged in');
    }
    roll_session_cookie();
    return public_user($user);
}

function client_ip(): string
{
    return substr($_SERVER['REMOTE_ADDR'] ?? 'unknown', 0, 45);
}

/** Failed logins per IP: 5 per 12 hours. */
function check_login_rate_limit(): void
{
    q('DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL ? SECOND)', [LOGIN_WINDOW_SEC]);
    $row = q_one('SELECT COUNT(*) AS n FROM login_attempts WHERE ip = ?', [client_ip()]);
    if ((int) $row['n'] >= LOGIN_MAX_ATTEMPTS) {
        header('Retry-After: ' . LOGIN_WINDOW_SEC);
        $left = q_one('SELECT GREATEST(TIMESTAMPDIFF(SECOND, NOW(), DATE_ADD(MIN(attempted_at), INTERVAL ? SECOND)), 60) AS s FROM login_attempts WHERE ip = ?', [LOGIN_WINDOW_SEC, client_ip()])['s'];
        throw new HttpError(429, 'Too many failed sign-ins from this network. Try again in ' . wait_text((int) $left) . '.');
    }
}

function record_failed_login(): void
{
    q('INSERT INTO login_attempts (ip) VALUES (?)', [client_ip()]);
}

function clear_failed_logins(): void
{
    q('DELETE FROM login_attempts WHERE ip = ?', [client_ip()]);
}

/** password_hash options: argon2id only, as the plan requires. */
function hash_password(string $password): string
{
    if (!defined('PASSWORD_ARGON2ID')) {
        throw new RuntimeException('This PHP build has no argon2id support (PASSWORD_ARGON2ID).');
    }
    return password_hash($password, PASSWORD_ARGON2ID);
}

/** "3 h 20 min", "12 min" */
function wait_text(int $sec): string
{
    $h = intdiv($sec, 3600);
    $m = (int) ceil(($sec % 3600) / 60);
    if ($m === 60) { $h++; $m = 0; }
    return $h > 0 ? $h . ' h' . ($m ? " $m min" : '') : max(1, $m) . ' min';
}
