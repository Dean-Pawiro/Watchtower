<?php
declare(strict_types=1);

// Release reminders (Dean, 9 Dec 2026): "Notify me" on a title that isn't out
// yet. Each time the bell loads, the waiting reminders are checked against the
// title's details (cached, so TMDB/AniList are asked at most once per cache TTL).
// Once a title is out it shows in the bell for REMINDER_SHOW_DAYS days and is
// removed after REMINDER_KEEP_DAYS.

const REMINDER_SHOW_DAYS = 14;
const REMINDER_KEEP_DAYS = 30;

function reminder_ref(array $row): array
{
    return [
        'type' => $row['type'],
        'id' => (int) ($row['type'] === 'anime' ? $row['anilist_id'] : $row['tmdb_id']),
    ];
}

/** Whether you have a reminder on this title (for the title page). */
function has_reminder(int $userId, ?int $mediaId): bool
{
    if (!$mediaId) return false;
    return (bool) q_one('SELECT 1 AS ok FROM reminders WHERE user_id = ? AND media_id = ? AND released_at IS NULL', [$userId, $mediaId]);
}

/** Adds a reminder; the details must say the title isn't out yet. */
function add_reminder(int $userId, array $details): void
{
    $up = $details['upcoming'] ?? null;
    if (!$up) throw new HttpError(409, 'This title is already out');
    $mediaId = upsert_media($details);
    q('INSERT INTO reminders (user_id, media_id, kind, season, release_date) VALUES (?, ?, ?, ?, ?)
       ON DUPLICATE KEY UPDATE kind = VALUES(kind), season = VALUES(season), release_date = VALUES(release_date),
                               released_at = NULL, created_at = NOW()',
      [$userId, $mediaId, $up['kind'], $up['season'] ?? null, $up['date']]);
}

function remove_reminder(int $userId, int $mediaId): void
{
    q('DELETE FROM reminders WHERE user_id = ? AND media_id = ?', [$userId, $mediaId]);
}

/** Marks waiting reminders whose title is out now, and keeps the others' dates current. */
function check_reminders(int $userId): void
{
    q('DELETE FROM reminders WHERE user_id = ? AND released_at < NOW() - INTERVAL ? DAY', [$userId, REMINDER_KEEP_DAYS]);
    $waiting = q_all(
        'SELECT r.media_id, r.kind, r.season, r.release_date, m.type, m.tmdb_id, m.anilist_id
           FROM reminders r JOIN media m ON m.id = r.media_id
          WHERE r.user_id = ? AND r.released_at IS NULL',
        [$userId]
    );
    $today = date('Y-m-d');
    foreach ($waiting as $r) {
        try {
            $d = get_details(reminder_ref($r));
        } catch (Throwable $e) {
            error_log('[reminders] ' . $r['type'] . ':' . $r['media_id'] . ': ' . $e->getMessage());
            continue;
        }
        $up = $d['upcoming'] ?? null;
        if ($r['kind'] === 'season' && $r['season'] !== null) {
            // out once that season has aired; a show that ended without it drops the reminder
            $aired = false;
            foreach ($d['seasons'] ?? [] as $s) {
                if ($s['season_number'] >= (int) $r['season'] && !empty($s['air_date']) && $s['air_date'] <= $today) $aired = true;
            }
            if (!$aired && !$up) {
                remove_reminder($userId, (int) $r['media_id']);
                continue;
            }
            if ($aired) $up = null;
        }
        if (!$up || ($up['date'] !== null && $up['date'] <= $today)) {
            q('UPDATE reminders SET released_at = NOW() WHERE user_id = ? AND media_id = ?', [$userId, $r['media_id']]);
        } elseif ($up['date'] !== $r['release_date'] || $up['kind'] !== $r['kind'] || ($up['season'] ?? null) !== ($r['season'] === null ? null : (int) $r['season'])) {
            q('UPDATE reminders SET kind = ?, season = ?, release_date = ? WHERE user_id = ? AND media_id = ?',
              [$up['kind'], $up['season'] ?? null, $up['date'], $userId, $r['media_id']]);
        }
    }
}

/**
 * For the bell: titles that came out (the last REMINDER_SHOW_DAYS days) and the
 * ones still waiting, soonest first (no date last).
 */
function reminder_lists(int $userId): array
{
    check_reminders($userId);
    $rows = q_all(
        'SELECT r.kind, r.season, r.release_date, r.released_at, m.type, m.tmdb_id, m.anilist_id, m.title, m.poster_path
           FROM reminders r JOIN media m ON m.id = r.media_id
          WHERE r.user_id = ? AND (r.released_at IS NULL OR r.released_at >= NOW() - INTERVAL ? DAY)
          ORDER BY r.released_at DESC, r.release_date IS NULL, r.release_date',
        [$userId, REMINDER_SHOW_DAYS]
    );
    $out = ['released' => [], 'waiting' => []];
    foreach ($rows as $r) {
        $item = reminder_ref($r) + [
            'title' => $r['title'],
            'poster' => media_image($r['poster_path'], 'w185'),
            'kind' => $r['kind'],
            'season' => $r['season'] === null ? null : (int) $r['season'],
            'date' => $r['release_date'],
        ];
        if ($r['released_at'] === null) {
            $out['waiting'][] = $item;
        } else {
            $out['released'][] = $item + ['released_at' => date('c', strtotime($r['released_at']))];
        }
    }
    return $out;
}
