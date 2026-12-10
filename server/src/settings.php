<?php
declare(strict_types=1);

// Per-user settings with defaults. Values are stored as strings in user_settings.
const SETTING_DEFAULTS = [
    'watched_threshold' => 0.9, // fraction of duration that counts as watched
    'notifications_seen_at' => '', // ISO time the bell was last opened
];

function user_setting(int $userId, string $key): mixed
{
    if (!array_key_exists($key, SETTING_DEFAULTS)) throw new InvalidArgumentException("Unknown setting $key");
    $row = q_one('SELECT value FROM user_settings WHERE user_id = ? AND setting_key = ?', [$userId, $key]);
    if (!$row) return SETTING_DEFAULTS[$key];
    $default = SETTING_DEFAULTS[$key];
    return match (true) {
        is_float($default) => (float) $row['value'],
        is_int($default) => (int) $row['value'],
        is_bool($default) => $row['value'] === '1',
        default => $row['value'],
    };
}

function watched_threshold(int $userId): float
{
    $t = (float) user_setting($userId, 'watched_threshold');
    return ($t >= 0.5 && $t <= 1.0) ? $t : SETTING_DEFAULTS['watched_threshold'];
}

function set_user_setting(int $userId, string $key, string $value): void
{
    if (!array_key_exists($key, SETTING_DEFAULTS)) throw new InvalidArgumentException("Unknown setting $key");
    q('INSERT INTO user_settings (user_id, setting_key, value) VALUES (?, ?, ?)
       ON DUPLICATE KEY UPDATE value = VALUES(value)', [$userId, $key, $value]);
}
