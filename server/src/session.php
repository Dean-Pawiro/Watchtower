<?php
declare(strict_types=1);

const SESSION_COOKIE = 'wt_sid';
const SESSION_TTL = 30 * 24 * 3600; // rolls for 30 days

/**
 * Stores PHP sessions in the `sessions` table (session_id, user_id, expires,
 * data), plus the device's IP and user agent and when it was last seen, for
 * "Active devices" in the Users tab.
 */
final class DbSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }

    public function read(string $id): string|false
    {
        $row = q_one('SELECT data FROM sessions WHERE session_id = ? AND expires > ?', [$id, time()]);
        return $row['data'] ?? '';
    }

    public function write(string $id, string $data): bool
    {
        $userId = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
        q('INSERT INTO sessions (session_id, user_id, ip, user_agent, created_at, last_seen, expires, data)
           VALUES (?, ?, ?, ?, NOW(), NOW(), ?, ?)
           ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), ip = VALUES(ip), user_agent = VALUES(user_agent),
                                   last_seen = NOW(), expires = VALUES(expires), data = VALUES(data)',
          [$id, $userId, client_ip(), str_cut((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 400) ?: null, time() + SESSION_TTL, $data]);
        return true;
    }

    public function destroy(string $id): bool
    {
        q('DELETE FROM sessions WHERE session_id = ?', [$id]);
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        return q('DELETE FROM sessions WHERE expires < ?', [time()])->rowCount();
    }

    // Strict mode: only IDs we issued are accepted.
    public function validateId(string $id): bool
    {
        return (bool) q_one('SELECT 1 AS ok FROM sessions WHERE session_id = ? AND expires > ?', [$id, time()]);
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        q('UPDATE sessions SET expires = ?, last_seen = NOW(), ip = ? WHERE session_id = ?', [time() + SESSION_TTL, client_ip(), $id]);
        return true;
    }
}

function session_cookie_params(): array
{
    return [
        'lifetime' => SESSION_TTL,
        'path' => '/',
        'secure' => config()['session_secure'],
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string) SESSION_TTL);
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');
    ini_set('session.sid_length', '48');
    ini_set('session.sid_bits_per_character', '6');
    session_name(SESSION_COOKIE);
    session_set_cookie_params(session_cookie_params());
    session_set_save_handler(new DbSessionHandler(), true);
    session_start();
}

/** Re-sends the cookie with a fresh expiry, so active devices stay logged in. */
function roll_session_cookie(): void
{
    $p = session_cookie_params();
    setcookie(SESSION_COOKIE, session_id(), [
        'expires' => time() + $p['lifetime'],
        'path' => $p['path'],
        'secure' => $p['secure'],
        'httponly' => $p['httponly'],
        'samesite' => $p['samesite'],
    ]);
}

function end_session(): void
{
    $_SESSION = [];
    session_destroy();
    $p = session_cookie_params();
    setcookie(SESSION_COOKIE, '', [
        'expires' => time() - 3600,
        'path' => $p['path'],
        'secure' => $p['secure'],
        'httponly' => true,
        'samesite' => $p['samesite'],
    ]);
}
