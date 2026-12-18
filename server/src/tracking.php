<?php
declare(strict_types=1);

// Tracking rules from the build plan: status changes, the watched rule,
// completion, resume and next episode. The client only reports events.

const RESUME_MIN_SEC = 30;   // don't resume in the first 30 s
const RESUME_MAX_FRACTION = 0.95; // or past 95 %

/** media.id for a title, inserting the catalog row from the source if needed. */
function ensure_media(array $ref, ?array $details = null): int
{
    $id = find_media_id($ref);
    return $id ?? upsert_media($details ?? get_details($ref));
}

/** First play: status becomes watching (unless completed) and started_at is set once. */
function mark_started(int $userId, int $mediaId): void
{
    q("INSERT INTO library (user_id, media_id, status, started_at) VALUES (?, ?, 'watching', NOW())
       ON DUPLICATE KEY UPDATE
         status = IF(status = 'completed', status, 'watching'),
         started_at = COALESCE(started_at, VALUES(started_at))",
      [$userId, $mediaId]);
}

/** Upserts the position for one movie/episode (seconds and episode numbers only). */
function save_progress(int $userId, int $mediaId, int $season, int $episode, int $position, ?int $duration): void
{
    q('INSERT INTO progress (user_id, media_id, season, episode, position_sec, duration_sec)
       VALUES (?, ?, ?, ?, ?, ?)
       ON DUPLICATE KEY UPDATE position_sec = IF(VALUES(position_sec) = 0, position_sec, VALUES(position_sec)),
                               duration_sec = COALESCE(VALUES(duration_sec), duration_sec)',
      [$userId, $mediaId, $season, $episode, $position, $duration]);
}

/**
 * Marks one movie/episode watched: sets watched=1, logs history once,
 * queues a sync push and completes the title when its last episode is done.
 * Returns true if it was newly marked.
 */
function mark_watched(int $userId, array $details, int $mediaId, int $season, int $episode, ?int $seconds, bool $batch = false): bool
{
    $row = q_one('SELECT watched FROM progress WHERE user_id = ? AND media_id = ? AND season = ? AND episode = ?',
        [$userId, $mediaId, $season, $episode]);
    if ($row && (int) $row['watched'] === 1) return false;

    q('INSERT INTO progress (user_id, media_id, season, episode, position_sec, duration_sec, watched)
       VALUES (?, ?, ?, ?, ?, ?, 1)
       ON DUPLICATE KEY UPDATE watched = 1',
      [$userId, $mediaId, $season, $episode, $seconds ?? 0, $seconds]);

    $isMovie = $details['type'] === 'movie';
    q('INSERT INTO history (user_id, media_id, season, episode, seconds) VALUES (?, ?, ?, ?, ?)',
      [$userId, $mediaId, $isMovie ? null : $season, $isMovie ? null : $episode, $seconds]);

    mark_started($userId, $mediaId);
    if ($batch && $details['type'] === 'anime') return true; // mark_many queues one AniList update
    queue_sync($userId, $details, $season, $episode);
    if ($batch) return true;                                  // mark_many checks completion once

    if (title_is_complete($userId, $details, $mediaId)) {
        q("UPDATE library SET status = 'completed', finished_at = NOW() WHERE user_id = ? AND media_id = ?",
          [$userId, $mediaId]);
    }
    return true;
}

/** Adds a push for the phase 4 sync worker: AniList (and MAL, when linked) for anime, Trakt for movies/TV. */
function queue_sync(int $userId, array $d, int $season, int $episode): void
{
    $payload = [
        'action' => 'watched',
        'type' => $d['type'],
        'tmdb_id' => $d['tmdb_id'],
        'anilist_id' => $d['anilist_id'],
        'season' => $season,
        'episode' => $episode,
        'watched_at' => gmdate('c'),
    ];
    q('INSERT INTO sync_queue (user_id, target, payload) VALUES (?, ?, ?)',
      [$userId, $d['type'] === 'anime' ? 'anilist' : 'trakt', json_encode($payload)]);
    if ($d['type'] === 'anime') queue_mal_entry($userId, (int) $d['anilist_id']);
}

/** Regular (non-special) TV seasons with episodes, in order. */
function regular_seasons(array $d): array
{
    return array_values(array_filter($d['seasons'] ?? [], fn ($s) => $s['season_number'] > 0 && ($s['episode_count'] ?? 0) > 0));
}

/**
 * Completed: a movie once watched; TV once every regular episode is watched
 * and TMDB says the show has ended; anime once AniList's episode count is reached.
 */
function title_is_complete(int $userId, array $d, int $mediaId): bool
{
    if ($d['type'] === 'movie') return true;

    $watched = (int) q_one('SELECT COUNT(*) AS n FROM progress WHERE user_id = ? AND media_id = ? AND watched = 1 AND season > 0',
        [$userId, $mediaId])['n'];

    if ($d['type'] === 'tv') {
        if (!in_array($d['status'], ['Ended', 'Canceled'], true)) return false;
        $total = array_sum(array_column(regular_seasons($d), 'episode_count'));
        return $total > 0 && $watched >= $total;
    }

    // anime: episodes are season 0 in progress
    $watched = (int) q_one('SELECT COUNT(*) AS n FROM progress WHERE user_id = ? AND media_id = ? AND watched = 1 AND season = 0',
        [$userId, $mediaId])['n'];
    $total = $d['total_episodes'];
    return $total && $d['status'] === 'FINISHED' && $watched >= $total;
}

/** True when (s, e) has aired, based on the next unaired episode the source reports. */
function has_aired(array $d, int $season, int $episode): bool
{
    $next = $d['next_episode'] ?? null;
    if (!$next) return true;
    return $season < $next['season'] || ($season === $next['season'] && $episode < $next['episode']);
}

/** The aired episode after (s, e), with season rollover from TMDB's season counts. */
function next_episode(array $d, int $season, int $episode): ?array
{
    if ($d['type'] === 'movie') return null;

    if ($d['type'] === 'anime') {
        $e = $episode + 1;
        return $e <= ($d['aired_episodes'] ?? 0) ? ['season' => 0, 'episode' => $e] : null;
    }

    $candidate = null;
    foreach (regular_seasons($d) as $s) {
        if ($s['season_number'] === $season && $episode < $s['episode_count']) {
            $candidate = ['season' => $season, 'episode' => $episode + 1];
            break;
        }
        if ($s['season_number'] > $season) {
            $candidate = ['season' => $s['season_number'], 'episode' => 1];
            break;
        }
    }
    return $candidate && has_aired($d, $candidate['season'], $candidate['episode']) ? $candidate : null;
}

function first_episode(array $d): array
{
    if ($d['type'] === 'movie') return ['season' => 0, 'episode' => 0];
    if ($d['type'] === 'anime') return ['season' => 0, 'episode' => 1];
    $first = regular_seasons($d)[0] ?? null;
    return ['season' => $first['season_number'] ?? 1, 'episode' => 1];
}

/** Start position for a saved row: skip resuming under 30 s or past 95 %. */
function resume_position(?array $p): int
{
    if (!$p || (int) $p['watched'] === 1) return 0;
    $pos = (int) $p['position_sec'];
    $dur = (int) ($p['duration_sec'] ?? 0);
    if ($pos < RESUME_MIN_SEC) return 0;
    if ($dur > 0 && $pos / $dur > RESUME_MAX_FRACTION) return 0;
    return $pos;
}

/**
 * Where to open a title: the requested episode at its saved position, or the
 * latest unwatched episode (the one after the latest watched one).
 */
function playback_target(int $userId, array $d, ?int $mediaId, ?int $season, ?int $episode): array
{
    $rows = $mediaId ? q_all(
        'SELECT season, episode, position_sec, duration_sec, watched FROM progress
          WHERE user_id = ? AND media_id = ? ORDER BY updated_at DESC, id DESC',
        [$userId, $mediaId]) : [];
    $find = function (int $s, int $e) use ($rows) {
        foreach ($rows as $r) if ((int) $r['season'] === $s && (int) $r['episode'] === $e) return $r;
        return null;
    };

    if ($season !== null && $episode !== null) {
        $target = ['season' => $season, 'episode' => $episode];
    } elseif (!$rows) {
        $target = first_episode($d);
    } else {
        $latest = $rows[0];
        $target = ['season' => (int) $latest['season'], 'episode' => (int) $latest['episode']];
        if ((int) $latest['watched'] === 1 && $d['type'] !== 'movie') {
            $target = next_episode($d, $target['season'], $target['episode']) ?? $target;
        }
    }

    $saved = $find($target['season'], $target['episode']);
    return $target + [
        'start_at' => resume_position($saved),
        'watched' => $saved ? (int) $saved['watched'] === 1 : false,
        'next' => next_episode($d, $target['season'], $target['episode']),
    ];
}

/**
 * Manual marks ("mark season watched", "mark up to here"): marks aired episodes only,
 * then queues one AniList update (anime) and checks completion once. Returns how many were new.
 */
function mark_many(int $userId, array $details, int $mediaId, array $episodes): int
{
    $new = 0;
    foreach ($episodes as [$s, $e]) {
        if (!has_aired($details, $s, $e)) continue;
        if (mark_watched($userId, $details, $mediaId, $s, $e, null, batch: true)) $new++;
    }
    if ($new && $details['type'] === 'anime') queue_anilist_entry($userId, (int) $details['anilist_id']);
    if ($new && title_is_complete($userId, $details, $mediaId)) {
        q("UPDATE library SET status = 'completed', finished_at = NOW() WHERE user_id = ? AND media_id = ?", [$userId, $mediaId]);
    }
    return $new;
}

/**
 * Undo one mark: the episode is unwatched again and its history entries go.
 * AniList/Trakt are not changed (sync never lowers remote progress).
 */
function unmark_watched(int $userId, int $mediaId, int $season, int $episode): void
{
    q('UPDATE progress SET watched = 0, position_sec = 0 WHERE user_id = ? AND media_id = ? AND season = ? AND episode = ?',
      [$userId, $mediaId, $season, $episode]);
    q('DELETE FROM history WHERE user_id = ? AND media_id = ? AND COALESCE(season, 0) = ? AND COALESCE(episode, 0) = ?',
      [$userId, $mediaId, $season, $episode]);
    q("UPDATE library SET status = 'watching', finished_at = NULL WHERE user_id = ? AND media_id = ? AND status = 'completed'",
      [$userId, $mediaId]);
}
