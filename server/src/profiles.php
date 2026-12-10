<?php
declare(strict_types=1);

// "Who's watching?" profiles. Every user is a tile; picking one asks for that
// user's PIN or password. GET /api/auth/profiles and GET /api/avatars/{file} are
// public (Dean, 9 Dec 2026): they show nicknames and pictures only, never
// usernames.

/** Built-in pictures (Lucide icon names, drawn by the client). */
const AVATAR_ICONS = [
    'cat', 'dog', 'rabbit', 'bird', 'fish', 'squirrel', 'turtle', 'panda',
    'ghost', 'skull', 'rocket', 'star', 'flame', 'crown', 'gem', 'zap',
    'gamepad', 'popcorn', 'clapperboard', 'music', 'sword', 'leaf', 'moon', 'sun',
];

const AVATAR_DIR = __DIR__ . '/../storage/avatars';
const AVATAR_MAX_BYTES = 6 * 1024 * 1024;
const AVATAR_SIZE = 256;

// 5 wrong PINs lock the PIN for 12 hours. The password still works (it has the
// per-IP limit in auth.php), so a stranger can't lock someone out by guessing.
const UNLOCK_LOCK_AFTER = 5;
const UNLOCK_LOCK_SEC = 12 * 3600;

/** Columns every user lookup needs for public_user(). */
const USER_COLUMNS = 'id, username, display_name, is_admin, avatar, avatar_color, unlock_method, pin_hash, failed_unlocks,
    GREATEST(COALESCE(TIMESTAMPDIFF(SECOND, NOW(), locked_until), 0), 0) AS lock_left';

/** How this user unlocks right now: their PIN, unless they have none or it is locked. */
function unlock_method(array $u): string
{
    return ($u['unlock_method'] ?? 'password') === 'pin' && !empty($u['pin_hash'])
        && (int) ($u['lock_left'] ?? 0) <= 0 ? 'pin' : 'password';
}

/** The picture as the client needs it: { icon, color } or { url }. */
function avatar_public(array $u): array
{
    $a = (string) ($u['avatar'] ?? '');
    if (str_starts_with($a, 'upload:')) return ['url' => 'api/avatars/' . substr($a, 7)];
    $icon = str_starts_with($a, 'icon:') ? substr($a, 5) : null;
    return [
        'icon' => in_array($icon, AVATAR_ICONS, true) ? $icon : null,
        'color' => $u['avatar_color'] ?: null,
    ];
}

/** The tiles on the login screen. */
function profile_list(): array
{
    return array_map(fn ($u) => [
        'id' => (int) $u['id'],
        'name' => $u['display_name'],
        'avatar' => avatar_public($u),
        'unlock' => unlock_method($u),
    ], q_all('SELECT ' . USER_COLUMNS . ' FROM users ORDER BY created_at, id'));
}

function valid_pin(mixed $pin): string
{
    if (!is_string($pin) || !preg_match('/^\d{4,6}$/', $pin)) throw new HttpError(400, 'A PIN is 4 to 6 digits');
    $same = count(array_unique(str_split($pin))) === 1;
    $run = str_contains('0123456789', $pin) || str_contains('9876543210', $pin);
    if ($same || $run) throw new HttpError(400, 'That PIN is too easy to guess');
    return $pin;
}

/** Refuses a PIN while it is locked after wrong tries. */
function check_pin_lock(array $u): void
{
    // lock_left is worked out by the database, so PHP's and MySQL's time zones can differ
    $left = (int) ($u['lock_left'] ?? 0);
    if ($left > 0) {
        header('Retry-After: ' . $left);
        throw new HttpError(429, 'PIN locked for ' . wait_text($left) . ' after 5 wrong tries. Use your password.');
    }
}

/** A wrong PIN. Every 5th locks the PIN for 12 hours. */
function record_failed_pin(int $userId): void
{
    // MySQL applies SET left to right: locked_until reads the count before the increment
    q('UPDATE users SET locked_until = IF((failed_unlocks + 1) % ? = 0, DATE_ADD(NOW(), INTERVAL ? SECOND), locked_until),
              failed_unlocks = failed_unlocks + 1
        WHERE id = ?', [UNLOCK_LOCK_AFTER, UNLOCK_LOCK_SEC, $userId]);
}

function clear_pin_lock(int $userId): void
{
    q('UPDATE users SET failed_unlocks = 0, locked_until = NULL WHERE id = ?', [$userId]);
}

/**
 * Stores an uploaded picture: any image GD can read, cropped to a centred
 * square, resized to 256 px and saved as JPEG under storage/avatars. Returns the
 * file name. The old upload is removed by the caller.
 */
function save_avatar_upload(int $userId, string $bytes): string
{
    if (strlen($bytes) > AVATAR_MAX_BYTES) throw new HttpError(413, 'Pictures can be up to 6 MB');
    $info = @getimagesizefromstring($bytes);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
        throw new HttpError(400, 'Use a JPG, PNG, GIF or WebP picture');
    }
    if ($info[0] * $info[1] > 40_000_000) throw new HttpError(400, 'That picture is too large');
    $src = @imagecreatefromstring($bytes);
    if (!$src) throw new HttpError(400, 'Could not read that picture');

    $w = imagesx($src);
    $h = imagesy($src);
    $side = min($w, $h);
    $dst = imagecreatetruecolor(AVATAR_SIZE, AVATAR_SIZE);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 23, 23, 23)); // transparent PNGs get a dark background
    imagecopyresampled($dst, $src, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), AVATAR_SIZE, AVATAR_SIZE, $side, $side);

    if (!is_dir(AVATAR_DIR) && !mkdir(AVATAR_DIR, 0750, true) && !is_dir(AVATAR_DIR)) {
        throw new RuntimeException('Cannot create ' . AVATAR_DIR);
    }
    $name = $userId . '-' . bin2hex(random_bytes(8)) . '.jpg';
    if (!imagejpeg($dst, AVATAR_DIR . '/' . $name, 85)) throw new RuntimeException('Could not save the picture');
    return $name;
}

function delete_avatar_file(?string $avatar): void
{
    if (!$avatar || !str_starts_with($avatar, 'upload:')) return;
    $file = substr($avatar, 7);
    if (preg_match('/^\d+-[a-f0-9]{16}\.jpg$/', $file) && is_file(AVATAR_DIR . '/' . $file)) {
        @unlink(AVATAR_DIR . '/' . $file);
    }
}
