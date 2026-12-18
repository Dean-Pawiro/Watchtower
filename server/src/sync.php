<?php
declare(strict_types=1);

// Sync to AniList and MyAnimeList (anime) and Trakt (movies/TV), from the build plan:
// - The local DB is the source of truth. Changes go into sync_queue; the worker
//   (bin/sync.php, cron every minute) sends them with back-off 1 min, 5 min, 30 min, then 6 h.
// - AniList: one SaveMediaListEntry per title with the current local state, so several
//   episode marks collapse into one call; progress is only sent when it is higher than AniList's.
// - MyAnimeList: same idea as AniList, one my_list_status update per title (MAL id from AniList's idMal).
// - Trakt: watched movies/episodes to /sync/history, plan-to-watch to /sync/watchlist.
// - First import, then a daily pull, merged by "highest progress wins".

const SYNC_LOCK = 'watchtower_sync';
const SYNC_BATCH = 200;          // queue rows per user and provider per run
const ANILIST_PUSHES_PER_RUN = 25; // AniList allows ~30-90 requests a minute
const MAL_PUSHES_PER_RUN = 25;     // two calls each (read, update); MAL has no published limit
const SYNC_PULL_EVERY_SEC = 24 * 3600;

const ANILIST_STATUS = [
    'watching' => 'CURRENT',
    'completed' => 'COMPLETED',
    'plan_to_watch' => 'PLANNING',
    'dropped' => 'DROPPED',
    'on_hold' => 'PAUSED',
];
const ANILIST_STATUS_LOCAL = [
    'CURRENT' => 'watching',
    'REPEATING' => 'watching',
    'COMPLETED' => 'completed',
    'PLANNING' => 'plan_to_watch',
    'DROPPED' => 'dropped',
    'PAUSED' => 'on_hold',
];
// MAL uses Watchtower's own status names; a rewatch is "completed" with is_rewatching.
const MAL_STATUSES = ['watching', 'completed', 'plan_to_watch', 'dropped', 'on_hold'];

// ---- queueing (called from tracking and the library routes) ----

/**
 * "This anime's list entry changed"; the worker sends its current state. Goes to AniList,
 * and to MyAnimeList only for users who linked it (most people use one of the two).
 */
function queue_anilist_entry(int $userId, int $anilistId): void
{
    q("INSERT INTO sync_queue (user_id, target, payload) VALUES (?, 'anilist', ?)",
      [$userId, json_encode(['action' => 'entry', 'type' => 'anime', 'anilist_id' => $anilistId])]);
    queue_mal_entry($userId, $anilistId);
}

function queue_mal_entry(int $userId, int $anilistId): void
{
    if (!mal_linked($userId)) return;
    q("INSERT INTO sync_queue (user_id, target, payload) VALUES (?, 'mal', ?)",
      [$userId, json_encode(['action' => 'entry', 'type' => 'anime', 'anilist_id' => $anilistId])]);
}

function mal_linked(int $userId): bool
{
    return provider_linked($userId, 'mal');
}

function provider_linked(int $userId, string $provider): bool
{
    return (bool) q_one('SELECT 1 AS ok FROM oauth_tokens WHERE user_id = ? AND provider = ?', [$userId, $provider]);
}

/**
 * Cross sync between the two anime services: titles an AniList pull changed go to MAL,
 * and the other way round, when the user linked both. Never back to the service they came
 * from. Pushes never lower the other side, so this settles after one round.
 */
function queue_cross_sync(int $userId, string $from, array $anilistIds): int
{
    $to = $from === 'anilist' ? 'mal' : 'anilist';
    if (!$anilistIds || !provider_linked($userId, $to)) return 0;
    foreach ($anilistIds as $id) {
        q('INSERT INTO sync_queue (user_id, target, payload) VALUES (?, ?, ?)',
          [$userId, $to, json_encode(['action' => 'entry', 'type' => 'anime', 'anilist_id' => (int) $id])]);
    }
    return count($anilistIds);
}

/**
 * "Send my whole anime list": queues every anime in the user's library or with watched
 * episodes for one anime service. The usual push rules apply (nothing is lowered there).
 */
function queue_all_anime(int $userId, string $target): int
{
    $ids = array_column(q_all("SELECT DISTINCT m.anilist_id
                                 FROM media m
                                WHERE m.type = 'anime' AND m.anilist_id IS NOT NULL
                                  AND (EXISTS (SELECT 1 FROM library l WHERE l.user_id = ? AND l.media_id = m.id)
                                       OR EXISTS (SELECT 1 FROM progress p WHERE p.user_id = ? AND p.media_id = m.id AND p.watched = 1))",
        [$userId, $userId]), 'anilist_id');
    // drop what is already waiting, so pressing the button twice does not double the queue
    q("DELETE FROM sync_queue WHERE user_id = ? AND target = ? AND stuck = 0 AND attempts = 0
        AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.action')) = 'entry'", [$userId, $target]);
    foreach ($ids as $id) {
        q('INSERT INTO sync_queue (user_id, target, payload) VALUES (?, ?, ?)',
          [$userId, $target, json_encode(['action' => 'entry', 'type' => 'anime', 'anilist_id' => (int) $id])]);
    }
    return count($ids);
}

/** Trakt: add to or remove from the watchlist. */
function queue_trakt_watchlist(int $userId, string $type, int $tmdbId, bool $add): void
{
    q("INSERT INTO sync_queue (user_id, target, payload) VALUES (?, 'trakt', ?)",
      [$userId, json_encode(['action' => $add ? 'watchlist_add' : 'watchlist_remove', 'type' => $type, 'tmdb_id' => $tmdbId])]);
}

/** Queues what a library change means for the linked services. */
function queue_library_change(int $userId, array $d, ?string $oldStatus, ?string $newStatus, bool $ratingChanged = false): void
{
    if ($d['type'] === 'anime') {
        // Removing from the library does not delete the AniList entry (too easy to lose data).
        if ($newStatus !== null && ($newStatus !== $oldStatus || $ratingChanged)) {
            queue_anilist_entry($userId, (int) $d['anilist_id']);
        }
        return;
    }
    $was = $oldStatus === 'plan_to_watch';
    $is = $newStatus === 'plan_to_watch';
    if ($was !== $is) queue_trakt_watchlist($userId, $d['type'], (int) $d['tmdb_id'], $is);
}

// ---- worker ----

function sync_backoff_sec(int $attempts): int
{
    return [1 => 60, 2 => 300, 3 => 1800][$attempts] ?? 6 * 3600;
}

/**
 * One worker pass. $userId limits it to one user; $pull = false only sends the queue.
 * Returns a summary, or ['busy' => true] when another run holds the lock.
 */
function run_sync(?int $userId = null, bool $pull = true): array
{
    if ((int) (q_one('SELECT GET_LOCK(?, 0) AS ok', [SYNC_LOCK])['ok'] ?? 0) !== 1) return ['busy' => true];
    $summary = [];
    try {
        $accounts = $userId === null
            ? q_all('SELECT user_id, provider, imported_at, pulled_at FROM oauth_tokens')
            : q_all('SELECT user_id, provider, imported_at, pulled_at FROM oauth_tokens WHERE user_id = ?', [$userId]);
        foreach ($accounts as $a) {
            $uid = (int) $a['user_id'];
            $p = $a['provider'];
            $key = "$uid:$p";
            try {
                $summary[$key]['pushed'] = ['anilist' => 'push_anilist', 'trakt' => 'push_trakt', 'mal' => 'push_mal'][$p]($uid);
                $due = !$a['imported_at'] || !$a['pulled_at'] || strtotime($a['pulled_at']) < time() - SYNC_PULL_EVERY_SEC;
                if ($pull && $due) {
                    $summary[$key]['pulled'] = ['anilist' => 'pull_anilist', 'trakt' => 'pull_trakt', 'mal' => 'pull_mal'][$p]($uid);
                    q('UPDATE oauth_tokens SET imported_at = COALESCE(imported_at, NOW()), pulled_at = NOW(), last_error = NULL
                        WHERE user_id = ? AND provider = ?', [$uid, $p]);
                }
            } catch (Throwable $e) {
                // Token or pull problem: shown on the Sync page; queued rows stay as they are.
                $msg = $e instanceof SyncError || $e instanceof UpstreamError ? $e->getMessage() : 'Unexpected error, see the PHP error log';
                if (!($e instanceof SyncError)) error_log("[sync] $key: " . $e);
                q('UPDATE oauth_tokens SET last_error = ? WHERE user_id = ? AND provider = ?', [str_cut($msg, 1000), $uid, $p]);
                $summary[$key]['error'] = $msg;
            }
        }
    } finally {
        q('SELECT RELEASE_LOCK(?)', [SYNC_LOCK]);
    }
    return $summary;
}

/** Queue rows that are due for one user and provider. */
function due_rows(int $userId, string $target): array
{
    $rows = q_all("SELECT id, payload, attempts FROM sync_queue
                    WHERE user_id = ? AND target = ? AND stuck = 0 AND next_try <= NOW()
                    ORDER BY id LIMIT " . SYNC_BATCH, [$userId, $target]);
    foreach ($rows as &$r) $r['payload'] = json_decode($r['payload'], true) ?: [];
    return $rows;
}

function sync_done(int $userId, array $rows): void
{
    if (!$rows) return;
    $ids = array_map(fn ($r) => (int) $r['id'], $rows);
    q('DELETE FROM sync_queue WHERE user_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
      [$userId, ...$ids]);
}

function sync_failed(int $userId, array $rows, string $message, bool $permanent): void
{
    foreach ($rows as $r) {
        $attempts = (int) $r['attempts'] + 1;
        q('UPDATE sync_queue SET attempts = ?, stuck = ?, last_error = ?, next_try = DATE_ADD(NOW(), INTERVAL ? SECOND)
            WHERE id = ? AND user_id = ?',
          [min($attempts, 255), $permanent ? 1 : 0, str_cut($message, 1000), sync_backoff_sec($attempts), $r['id'], $userId]);
    }
}

function mark_pushed(int $userId, string $provider): void
{
    q('UPDATE oauth_tokens SET pushed_at = NOW(), last_error = NULL WHERE user_id = ? AND provider = ?', [$userId, $provider]);
}

// ---- AniList push ----

function push_anilist(int $userId): int
{
    $rows = due_rows($userId, 'anilist');
    if (!$rows) return 0;
    $tok = provider_token($userId, 'anilist');

    $groups = [];
    foreach ($rows as $r) $groups[(int) ($r['payload']['anilist_id'] ?? 0)][] = $r;

    $sent = 0;
    foreach (array_slice($groups, 0, ANILIST_PUSHES_PER_RUN, true) as $anilistId => $group) {
        if (!$anilistId) { sync_done($userId, $group); continue; }
        try {
            anilist_push_entry($userId, $tok, $anilistId);
            sync_done($userId, $group);
            $sent++;
        } catch (SyncError $e) {
            if ($e->auth) throw $e;
            sync_failed($userId, $group, $e->getMessage(), $e->permanent);
        }
    }
    if ($sent) mark_pushed($userId, 'anilist');
    return $sent;
}

/** Local progress = the highest watched episode of an anime. */
function local_anime_progress(int $userId, int $mediaId): int
{
    return (int) (q_one('SELECT MAX(episode) AS ep FROM progress WHERE user_id = ? AND media_id = ? AND watched = 1',
        [$userId, $mediaId])['ep'] ?? 0);
}

/** Sends one anime's local state; never lowers AniList's progress. Returns false when nothing changed. */
function anilist_push_entry(int $userId, array $tok, int $anilistId): bool
{
    $media = q_one('SELECT id FROM media WHERE anilist_id = ?', [$anilistId]);
    if (!$media) return false;
    $mediaId = (int) $media['id'];
    $progress = local_anime_progress($userId, $mediaId);
    $lib = q_one('SELECT status, rating FROM library WHERE user_id = ? AND media_id = ?', [$userId, $mediaId]);
    if (!$lib && $progress === 0) return false;

    $remote = anilist_auth($tok['access_token'],
        'query ($u: Int, $m: Int) { MediaList(userId: $u, mediaId: $m) { progress status score(format: POINT_100) } }',
        ['u' => (int) $tok['external_id'], 'm' => $anilistId])['MediaList'] ?? null;

    $vars = ['mediaId' => $anilistId];
    $status = ANILIST_STATUS[$lib['status'] ?? 'watching'];
    if (!$remote || $progress >= (int) $remote['progress']) {
        if ($progress > 0 && (!$remote || $progress !== (int) $remote['progress'])) $vars['progress'] = $progress;
        $keepRepeat = $remote && $remote['status'] === 'REPEATING' && $status === 'CURRENT';
        if (!$keepRepeat && (!$remote || $remote['status'] !== $status)) $vars['status'] = $status;
    }
    if (!empty($lib['rating']) && (!$remote || (int) $remote['score'] !== (int) $lib['rating'] * 10)) {
        $vars['scoreRaw'] = (int) $lib['rating'] * 10;
    }
    if (count($vars) === 1) return false;

    anilist_auth($tok['access_token'],
        'mutation ($mediaId: Int, $progress: Int, $status: MediaListStatus, $scoreRaw: Int) {
           SaveMediaListEntry(mediaId: $mediaId, progress: $progress, status: $status, scoreRaw: $scoreRaw) { id }
         }', $vars);
    return true;
}

// ---- MyAnimeList push ----

function push_mal(int $userId): int
{
    $rows = due_rows($userId, 'mal');
    if (!$rows) return 0;
    provider_token($userId, 'mal'); // refresh ahead of expiry, or throw if not usable

    $groups = [];
    foreach ($rows as $r) $groups[(int) ($r['payload']['anilist_id'] ?? 0)][] = $r;

    $sent = 0;
    foreach (array_slice($groups, 0, MAL_PUSHES_PER_RUN, true) as $anilistId => $group) {
        if (!$anilistId) { sync_done($userId, $group); continue; }
        try {
            mal_push_entry($userId, $anilistId);
            sync_done($userId, $group);
            $sent++;
        } catch (SyncError $e) {
            if ($e->auth) throw $e;
            sync_failed($userId, $group, $e->getMessage(), $e->permanent);
        }
    }
    if ($sent) mark_pushed($userId, 'mal');
    return $sent;
}

/** The MAL id of an AniList anime (AniList's idMal, from the cached details). */
function mal_id_for(int $anilistId): ?int
{
    try {
        $id = get_details(['type' => 'anime', 'id' => $anilistId])['external_ids']['mal_id'] ?? null;
    } catch (HttpError $e) {
        return null; // gone from AniList
    }
    return $id ? (int) $id : null;
}

/** Sends one anime's local state to MAL; never lowers MAL's progress. Returns false when nothing changed. */
function mal_push_entry(int $userId, int $anilistId): bool
{
    $media = q_one('SELECT id FROM media WHERE anilist_id = ?', [$anilistId]);
    if (!$media) return false;
    $mediaId = (int) $media['id'];
    $progress = local_anime_progress($userId, $mediaId);
    $lib = q_one('SELECT status, rating FROM library WHERE user_id = ? AND media_id = ?', [$userId, $mediaId]);
    if (!$lib && $progress === 0) return false;

    $malId = mal_id_for($anilistId) ?? throw new SyncError('This title is not on MyAnimeList', permanent: true);
    $remote = mal_user_call($userId, 'GET', "/anime/$malId?fields=my_list_status")['my_list_status'] ?? null;

    $form = [];
    $status = $lib['status'] ?? 'watching';
    $remoteProgress = (int) ($remote['num_episodes_watched'] ?? 0);
    if (!$remote || $progress >= $remoteProgress) {
        if ($progress > 0 && (!$remote || $progress !== $remoteProgress)) $form['num_watched_episodes'] = $progress;
        // a rewatch on MAL ("completed" + is_rewatching) is not turned back into "watching"
        $keepRewatch = $remote && !empty($remote['is_rewatching']) && $status === 'watching';
        if (!$keepRewatch && (!$remote || ($remote['status'] ?? null) !== $status)) $form['status'] = $status;
    }
    if (!empty($lib['rating']) && (!$remote || (int) ($remote['score'] ?? 0) !== (int) $lib['rating'])) {
        $form['score'] = (int) $lib['rating'];
    }
    if (!$form) return false;

    mal_user_call($userId, 'PATCH', "/anime/$malId/my_list_status", $form);
    return true;
}

// ---- Trakt push ----

function push_trakt(int $userId): int
{
    $rows = due_rows($userId, 'trakt');
    if (!$rows) return 0;
    provider_token($userId, 'trakt'); // refresh ahead of expiry, or throw if not usable

    $history = [];
    $watchlist = []; // "type:tmdb" => [add bool, rows]
    foreach ($rows as $r) {
        $p = $r['payload'];
        if (empty($p['tmdb_id']) || !in_array($p['type'] ?? '', ['movie', 'tv'], true)) { sync_done($userId, [$r]); continue; }
        if (($p['action'] ?? '') === 'watched') {
            $history[] = $r;
        } else {
            $k = $p['type'] . ':' . $p['tmdb_id'];
            $watchlist[$k]['add'] = $p['action'] === 'watchlist_add'; // latest action wins
            $watchlist[$k]['rows'][] = $r;
        }
    }

    $sent = 0;
    if ($history) $sent += trakt_send($userId, '/sync/history', $history, function (array $rows) {
        $movies = [];
        $shows = [];
        foreach ($rows as $r) {
            $p = $r['payload'];
            $at = $p['watched_at'] ?? null;
            if ($p['type'] === 'movie') {
                $movies[] = ['ids' => ['tmdb' => (int) $p['tmdb_id']], 'watched_at' => $at];
            } else {
                // Trakt numbers like TMDB: shows with an episode group go back to TMDB's numbers
                $te = episode_group_to_tmdb((int) $p['tmdb_id'], (int) $p['season'], (int) $p['episode']);
                if (!$te) continue;
                [$season, $episode] = $te;
                $shows[$p['tmdb_id']]['ids'] = ['tmdb' => (int) $p['tmdb_id']];
                $shows[$p['tmdb_id']]['seasons'][$season]['number'] = $season;
                $shows[$p['tmdb_id']]['seasons'][$season]['episodes'][] = ['number' => $episode, 'watched_at' => $at];
            }
        }
        $shows = array_values(array_map(fn ($s) => ['ids' => $s['ids'], 'seasons' => array_values($s['seasons'])], $shows));
        return ['movies' => $movies, 'shows' => $shows];
    });

    foreach ([true, false] as $add) {
        $items = array_filter($watchlist, fn ($w) => $w['add'] === $add);
        if (!$items) continue;
        $rows = array_merge(...array_column($items, 'rows'));
        $sent += trakt_send($userId, $add ? '/sync/watchlist' : '/sync/watchlist/remove', $rows, function (array $rows) {
            $body = ['movies' => [], 'shows' => []];
            $seen = [];
            foreach ($rows as $r) {
                $p = $r['payload'];
                $k = $p['type'] . ':' . $p['tmdb_id'];
                if (isset($seen[$k])) continue;
                $seen[$k] = true;
                $body[$p['type'] === 'movie' ? 'movies' : 'shows'][] = ['ids' => ['tmdb' => (int) $p['tmdb_id']]];
            }
            return $body;
        });
    }
    if ($sent) mark_pushed($userId, 'trakt');
    return $sent;
}

/** Sends one Trakt sync request built from $rows; rows Trakt does not know become stuck. */
function trakt_send(int $userId, string $path, array $rows, callable $build): int
{
    try {
        $res = trakt_user_call($userId, 'POST', $path, $build($rows));
    } catch (SyncError $e) {
        if ($e->auth) throw $e;
        sync_failed($userId, $rows, $e->getMessage(), $e->permanent);
        return 0;
    }
    $missing = [];
    foreach (['movies' => 'movie', 'shows' => 'tv'] as $key => $type) {
        foreach ($res['not_found'][$key] ?? [] as $nf) {
            if (isset($nf['ids']['tmdb'])) $missing[$type . ':' . $nf['ids']['tmdb']] = true;
        }
    }
    $ok = [];
    $bad = [];
    foreach ($rows as $r) {
        if (isset($missing[$r['payload']['type'] . ':' . $r['payload']['tmdb_id']])) $bad[] = $r; else $ok[] = $r;
    }
    sync_done($userId, $ok);
    if ($bad) sync_failed($userId, $bad, 'Trakt does not know this title', true);
    return count($ok);
}

// ---- pulls (first import and daily) ----

/** Marks episodes watched without queueing anything (they came from the provider). */
function import_watched(int $userId, int $mediaId, int $season, array $episodes): void
{
    foreach (array_chunk($episodes, 200) as $chunk) {
        $values = implode(',', array_fill(0, count($chunk), '(?, ?, ?, ?, 1)'));
        $params = [];
        foreach ($chunk as $ep) array_push($params, $userId, $mediaId, $season, (int) $ep);
        q("INSERT INTO progress (user_id, media_id, season, episode, watched) VALUES $values
           ON DUPLICATE KEY UPDATE watched = 1", $params);
    }
}

function fuzzy_date(?array $d): ?string
{
    if (empty($d['year'])) return null;
    return sprintf('%04d-%02d-%02d 00:00:00', $d['year'], $d['month'] ?: 1, $d['day'] ?: 1);
}

const ANILIST_COLLECTION = <<<'GQL'
query ($u: Int, $chunk: Int) {
  MediaListCollection(userId: $u, type: ANIME, chunk: $chunk, perChunk: 500) {
    hasNextChunk
    lists { entries {
      status progress score(format: POINT_10)
      startedAt { year month day } completedAt { year month day }
      media { id episodes seasonYear startDate { year } title { userPreferred english romaji } coverImage { large } bannerImage }
    } }
  }
}
GQL;

/** AniList list into the library: higher remote progress wins, local is never lowered. */
function pull_anilist(int $userId): array
{
    $tok = provider_token($userId, 'anilist');
    $entries = [];
    for ($chunk = 1; $chunk <= 20; $chunk++) {
        $data = anilist_auth($tok['access_token'], ANILIST_COLLECTION, ['u' => (int) $tok['external_id'], 'chunk' => $chunk]);
        foreach ($data['MediaListCollection']['lists'] ?? [] as $list) {
            foreach ($list['entries'] as $e) $entries[$e['media']['id']] = $e; // custom lists repeat entries
        }
        if (empty($data['MediaListCollection']['hasNextChunk'])) break;
    }

    $changed = [];
    foreach ($entries as $e) {
        $rating = (int) $e['score'] > 0 ? min(10, (int) $e['score']) : null;
        if (import_anime_entry($userId, $e['media'], (int) $e['progress'], ANILIST_STATUS_LOCAL[$e['status']] ?? 'watching',
                $rating, fuzzy_date($e['startedAt']), fuzzy_date($e['completedAt']))) {
            $changed[] = (int) $e['media']['id'];
        }
    }
    return ['titles' => count($entries), 'updated' => count($changed), 'to_mal' => queue_cross_sync($userId, 'anilist', $changed)];
}

/**
 * One remote anime list entry (AniList or MAL) into the library: $m is the AniList media
 * (id, title, coverImage, ...). Higher remote progress wins; local is never lowered.
 * Returns true when the library changed.
 */
function import_anime_entry(int $userId, array $m, int $remoteProgress, string $status, ?int $rating, ?string $startedAt, ?string $finishedAt): bool
{
    $mediaId = upsert_media([
        'type' => 'anime',
        'tmdb_id' => null,
        'anilist_id' => $m['id'],
        'title' => anime_title($m['title']),
        'poster_path' => $m['coverImage']['large'] ?? null,
        'backdrop_path' => $m['bannerImage'] ?? null,
        'year' => $m['seasonYear'] ?? $m['startDate']['year'] ?? null,
        'total_episodes' => $m['episodes'] ?? null,
    ]);
    $localProgress = local_anime_progress($userId, $mediaId);
    $lib = q_one('SELECT status, rating FROM library WHERE user_id = ? AND media_id = ?', [$userId, $mediaId]);

    if ($remoteProgress > $localProgress) {
        import_watched($userId, $mediaId, 0, range($localProgress + 1, $remoteProgress));
    }
    if (!$lib) {
        q('INSERT INTO library (user_id, media_id, status, rating, started_at, finished_at) VALUES (?, ?, ?, ?, ?, ?)',
          [$userId, $mediaId, $status, $rating, $startedAt, $finishedAt]);
        return true;
    }
    if ($remoteProgress > $localProgress || ($rating && !$lib['rating'])) {
        q('UPDATE library SET status = IF(? > ?, ?, status), rating = COALESCE(rating, ?),
                  started_at = COALESCE(started_at, ?), finished_at = COALESCE(finished_at, ?)
            WHERE user_id = ? AND media_id = ?',
          [$remoteProgress, $localProgress, $status, $rating, $startedAt, $finishedAt, $userId, $mediaId]);
        return true;
    }
    return false;
}

const ANILIST_BY_MAL = <<<'GQL'
query ($ids: [Int]) {
  Page(page: 1, perPage: 50) {
    media(idMal_in: $ids, type: ANIME) {
      id idMal episodes seasonYear startDate { year } title { userPreferred english romaji } coverImage { large } bannerImage
    }
  }
}
GQL;

/** MAL's "2024-03-05" or "2024-03" or "2024" as a DATETIME, or null. */
function mal_date(?string $d): ?string
{
    if (!$d || !preg_match('/^(\d{4})(?:-(\d{2}))?(?:-(\d{2}))?$/', $d, $m)) return null;
    return sprintf('%04d-%02d-%02d 00:00:00', $m[1], ($m[2] ?? '') ?: 1, ($m[3] ?? '') ?: 1);
}

/**
 * MyAnimeList's anime list into the library, matched to AniList titles by idMal
 * (Watchtower keys anime by AniList id). Entries AniList cannot match are skipped.
 */
function pull_mal(int $userId): array
{
    $entries = [];
    $next = '/users/@me/animelist?fields=list_status&limit=1000&nsfw=true';
    for ($page = 0; $next && $page < 20; $page++) {
        $data = mal_user_call($userId, 'GET', $next);
        foreach ($data['data'] ?? [] as $row) {
            if (!empty($row['node']['id']) && !empty($row['list_status'])) $entries[(int) $row['node']['id']] = $row['list_status'];
        }
        $next = $data['paging']['next'] ?? null;
        if ($next && !str_starts_with($next, MAL_API . '/')) $next = null; // only ever follow MAL's own API
    }

    // MAL id -> AniList media, 50 per AniList request (cached a day: ids rarely move)
    $media = [];
    foreach (array_chunk(array_keys($entries), 50) as $ids) {
        foreach (anilist_query('by_mal', ANILIST_BY_MAL, ['ids' => $ids], 86400)['Page']['media'] ?? [] as $m) {
            if (!empty($m['idMal'])) $media[(int) $m['idMal']] = $m;
        }
    }

    $changed = [];
    foreach ($entries as $malId => $e) {
        $m = $media[$malId] ?? null;
        if (!$m) continue;
        $status = !empty($e['is_rewatching']) ? 'watching'
            : (in_array($e['status'] ?? '', MAL_STATUSES, true) ? $e['status'] : 'watching');
        $rating = (int) ($e['score'] ?? 0) > 0 ? min(10, (int) $e['score']) : null;
        if (import_anime_entry($userId, $m, (int) ($e['num_episodes_watched'] ?? 0), $status, $rating,
                mal_date($e['start_date'] ?? null), mal_date($e['finish_date'] ?? null))) {
            $changed[] = (int) $m['id'];
        }
    }
    return ['titles' => count($entries), 'matched' => count(array_intersect_key($media, $entries)),
            'updated' => count($changed), 'to_anilist' => queue_cross_sync($userId, 'mal', $changed)];
}

/**
 * Trakt's watched seasons ([{number, episodes: [{number, ...}]}], TMDB numbering) in
 * Watchtower's numbering: unchanged, except for shows with an episode group, whose
 * episodes move to the group's parts (episodes the group leaves out are dropped).
 */
function trakt_seasons_in_our_numbering(int $tvId, array $seasons): array
{
    if (!episode_group($tvId)) return $seasons;
    $out = [];
    foreach ($seasons as $s) {
        foreach ($s['episodes'] ?? [] as $ep) {
            $m = episode_group_from_tmdb($tvId, (int) $s['number'], (int) $ep['number']);
            if (!$m) continue;
            $out[$m[0]]['number'] = $m[0];
            $out[$m[0]]['episodes'][] = ['number' => $m[1]] + $ep;
        }
    }
    ksort($out);
    return array_values($out);
}

/** Anime on TMDB (Japanese animation) is left to AniList, which is primary for anime. */
function tmdb_is_anime(int $tvId): bool
{
    $raw = tmdb_tv($tvId);
    $animation = in_array(16, array_column($raw['genres'] ?? [], 'id'), true);
    return $animation && ($raw['original_language'] ?? '') === 'ja';
}

function trakt_time(?string $iso): ?string
{
    return $iso ? date('Y-m-d H:i:s', strtotime($iso)) : null;
}

function history_has(int $userId, int $mediaId, ?int $season, ?int $episode): bool
{
    return $season === null
        ? (bool) q_one('SELECT 1 AS ok FROM history WHERE user_id = ? AND media_id = ? AND season IS NULL LIMIT 1', [$userId, $mediaId])
        : (bool) q_one('SELECT 1 AS ok FROM history WHERE user_id = ? AND media_id = ? AND season = ? AND episode = ? LIMIT 1',
            [$userId, $mediaId, $season, $episode]);
}

/** Trakt watched movies/shows and watchlist into the library (union: nothing is unmarked). */
function pull_trakt(int $userId): array
{
    $stats = ['movies' => 0, 'shows' => 0, 'watchlist' => 0, 'skipped' => 0];
    $catalog = function (string $type, ?int $tmdbId) use (&$stats): ?array {
        if (!$tmdbId) { $stats['skipped']++; return null; }
        try {
            $d = get_details(['type' => $type, 'id' => $tmdbId]);
            if ($type === 'tv' && tmdb_is_anime($tmdbId)) { $stats['skipped']++; return null; }
            return [$d, upsert_media($d)];
        } catch (HttpError $e) {
            $stats['skipped']++; // removed from TMDB
            return null;
        }
    };

    foreach (trakt_user_call($userId, 'GET', '/sync/watched/movies') as $w) {
        $c = $catalog('movie', $w['movie']['ids']['tmdb'] ?? null);
        if (!$c) continue;
        [, $mediaId] = $c;
        $at = trakt_time($w['last_watched_at'] ?? null);
        import_watched($userId, $mediaId, 0, [0]);
        if (!history_has($userId, $mediaId, null, null)) {
            q('INSERT INTO history (user_id, media_id, watched_at) VALUES (?, ?, COALESCE(?, NOW()))', [$userId, $mediaId, $at]);
        }
        q("INSERT INTO library (user_id, media_id, status, started_at, finished_at) VALUES (?, ?, 'completed', ?, ?)
           ON DUPLICATE KEY UPDATE status = IF(status IN ('plan_to_watch', 'watching'), 'completed', status),
                                   finished_at = COALESCE(finished_at, VALUES(finished_at))",
          [$userId, $mediaId, $at, $at]);
        $stats['movies']++;
    }

    foreach (trakt_user_call($userId, 'GET', '/sync/watched/shows') as $w) {
        $c = $catalog('tv', $w['show']['ids']['tmdb'] ?? null);
        if (!$c) continue;
        [$d, $mediaId] = $c;
        $first = null;
        foreach (trakt_seasons_in_our_numbering((int) $d['tmdb_id'], $w['seasons'] ?? []) as $s) {
            $season = (int) $s['number'];
            if ($season < 1) continue; // specials are not tracked
            import_watched($userId, $mediaId, $season, array_column($s['episodes'], 'number'));
            foreach ($s['episodes'] as $ep) {
                $at = trakt_time($ep['last_watched_at'] ?? null);
                if ($at && (!$first || $at < $first)) $first = $at;
                if (!history_has($userId, $mediaId, $season, (int) $ep['number'])) {
                    q('INSERT INTO history (user_id, media_id, season, episode, watched_at) VALUES (?, ?, ?, ?, COALESCE(?, NOW()))',
                      [$userId, $mediaId, $season, (int) $ep['number'], $at]);
                }
            }
        }
        q("INSERT INTO library (user_id, media_id, status, started_at) VALUES (?, ?, 'watching', ?)
           ON DUPLICATE KEY UPDATE status = IF(status = 'plan_to_watch', 'watching', status),
                                   started_at = COALESCE(started_at, VALUES(started_at))",
          [$userId, $mediaId, $first]);
        if (title_is_complete($userId, $d, $mediaId)) {
            q("UPDATE library SET status = 'completed', finished_at = COALESCE(finished_at, NOW())
                WHERE user_id = ? AND media_id = ? AND status = 'watching'", [$userId, $mediaId]);
        }
        $stats['shows']++;
    }

    foreach (trakt_user_call($userId, 'GET', '/sync/watchlist') as $w) {
        $type = ($w['type'] ?? '') === 'movie' ? 'movie' : (($w['type'] ?? '') === 'show' ? 'tv' : null);
        if (!$type) continue;
        $c = $catalog($type, $w[$w['type']]['ids']['tmdb'] ?? null);
        if (!$c) continue;
        q("INSERT IGNORE INTO library (user_id, media_id, status) VALUES (?, ?, 'plan_to_watch')", [$userId, $c[1]]);
        $stats['watchlist']++;
    }
    return $stats;
}

// ---- status for the Sync page ----

function sync_status(int $userId): array
{
    $tokens = [];
    foreach (q_all('SELECT provider, external_user, connected_at, imported_at, pulled_at, pushed_at, last_error, expires_at
                      FROM oauth_tokens WHERE user_id = ?', [$userId]) as $t) {
        $tokens[$t['provider']] = $t;
    }
    $counts = [];
    foreach (q_all('SELECT target, SUM(stuck = 0 AND attempts = 0) AS pending, SUM(stuck = 0 AND attempts > 0) AS retrying,
                           SUM(stuck = 1) AS stuck
                      FROM sync_queue WHERE user_id = ? GROUP BY target', [$userId]) as $c) {
        $counts[$c['target']] = array_map('intval', $c);
    }

    $accounts = [];
    foreach (SYNC_PROVIDERS as $p) {
        $t = $tokens[$p] ?? null;
        $accounts[] = [
            'provider' => $p,
            'name' => provider_label($p),
            'configured' => oauth_client($p) !== null && env('APP_URL') !== null,
            'redirect_uri' => env('APP_URL') ? oauth_redirect_uri($p) : null,
            'connected' => $t !== null,
            'username' => $t['external_user'] ?? null,
            'connected_at' => $t['connected_at'] ?? null,
            'imported_at' => $t['imported_at'] ?? null,
            'pulled_at' => $t['pulled_at'] ?? null,
            'pushed_at' => $t['pushed_at'] ?? null,
            'expires_at' => $t['expires_at'] ?? null,
            'error' => $t['last_error'] ?? null,
            'pending' => ($counts[$p]['pending'] ?? 0),
            'retrying' => ($counts[$p]['retrying'] ?? 0),
            'stuck' => ($counts[$p]['stuck'] ?? 0),
        ];
    }

    $problems = q_all('SELECT id, target, payload, attempts, stuck, last_error, next_try, created_at
                         FROM sync_queue WHERE user_id = ? AND (attempts > 0 OR stuck = 1)
                        ORDER BY stuck DESC, next_try LIMIT 50', [$userId]);
    foreach ($problems as &$r) {
        $p = json_decode($r['payload'], true) ?: [];
        $m = ($p['type'] ?? '') === 'anime'
            ? q_one('SELECT title FROM media WHERE anilist_id = ?', [$p['anilist_id'] ?? 0])
            : q_one('SELECT title FROM media WHERE type = ? AND tmdb_id = ?', [$p['type'] ?? '', $p['tmdb_id'] ?? 0]);
        $r = [
            'id' => (int) $r['id'],
            'target' => $r['target'],
            'title' => $m['title'] ?? 'Unknown title',
            'action' => $p['action'] ?? null,
            'type' => $p['type'] ?? null,
            'season' => $p['season'] ?? null,
            'episode' => $p['episode'] ?? null,
            'attempts' => (int) $r['attempts'],
            'stuck' => (bool) $r['stuck'],
            'error' => $r['last_error'],
            'next_try' => $r['next_try'],
        ];
    }
    return ['accounts' => $accounts, 'problems' => $problems];
}
