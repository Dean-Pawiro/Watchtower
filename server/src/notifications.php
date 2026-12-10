<?php
declare(strict_types=1);

/**
 * New-episode notifications: episodes of the shows on your "watching" list that
 * aired in the last 14 days and that you haven't watched (the same list as the
 * home page's "New episodes for you" row). `unread` counts the ones that aired
 * after you last opened the bell.
 *
 * Release reminders join the list once their title is out (kind 'release'), and
 * the ones still waiting come back as `waiting` (src/reminders.php).
 */
function notifications(int $userId): array
{
    $items = array_values(array_filter(new_episodes($userId, time()), fn ($e) => $e['is_new']));
    $seenAt = (string) user_setting($userId, 'notifications_seen_at');
    $seen = $seenAt !== '' ? strtotime($seenAt) : 0;
    $out = [];
    foreach ($items as $e) {
        $aired = strtotime($e['air_at']);
        $out[] = [
            'kind' => 'episode',
            'key' => $e['type'] . ':' . $e['id'] . ':' . $e['season'] . ':' . $e['episode'],
            'type' => $e['type'],
            'id' => $e['id'],
            'title' => $e['title'],
            'season' => $e['season'],
            'episode' => $e['episode'],
            'poster' => $e['poster'],
            'air_at' => $e['air_at'],
            'unread' => $aired > $seen,
        ];
    }
    $reminders = reminder_lists($userId);
    foreach ($reminders['released'] as $r) {
        $out[] = [
            'key' => 'out:' . $r['type'] . ':' . $r['id'],
            'kind' => 'release',
            'type' => $r['type'],
            'id' => $r['id'],
            'title' => $r['title'],
            'season' => $r['season'],
            'release_kind' => $r['kind'],
            'poster' => $r['poster'],
            'air_at' => $r['released_at'],
            'unread' => strtotime($r['released_at']) > $seen,
        ];
    }
    usort($out, fn ($a, $b) => strtotime($b['air_at']) <=> strtotime($a['air_at']));
    return [
        'items' => $out,
        'waiting' => $reminders['waiting'],
        'unread' => count(array_filter($out, fn ($n) => $n['unread'])),
    ];
}
