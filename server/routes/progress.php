<?php
declare(strict_types=1);

/** @var Router $router */

/** Validated { ref, season, episode, position, duration } from a progress body. */
function progress_input(array $body): array
{
    $ref = parse_ref($body['type'] ?? null, $body['id'] ?? null);
    $int = function (string $key, int $min, int $max, bool $nullable = false) use ($body) {
        $v = $body[$key] ?? null;
        if ($v === null && $nullable) return null;
        if (is_float($v)) $v = (int) round($v); // players report fractional seconds
        if (!is_int($v) || $v < $min || $v > $max) throw new HttpError(400, "Invalid $key");
        return $v;
    };
    $isMovie = $ref['type'] === 'movie';
    return [
        'ref' => $ref,
        'season' => $isMovie || $ref['type'] === 'anime' ? 0 : $int('season', 0, 1000),
        'episode' => $isMovie ? 0 : $int('episode', 1, 65535),
        'position' => $int('position', 0, 86400 * 2),
        'duration' => $int('duration', 1, 86400 * 2, true),
    ];
}

// POST /api/progress — save the position (throttled, on pause, sendBeacon on close)
$router->post('/progress', function (array $params, array $user) {
    $in = progress_input(request_body());
    $mediaId = ensure_media($in['ref']);
    mark_started($user['id'], $mediaId);
    save_progress($user['id'], $mediaId, $in['season'], $in['episode'], $in['position'], $in['duration']);
    no_content();
});

// POST /api/progress/watched — mark one movie/episode watched (sent once at the threshold or on ended)
$router->post('/progress/watched', function (array $params, array $user) {
    $body = request_body() + ['position' => 0];
    $in = progress_input($body);
    $details = get_details($in['ref']);
    $mediaId = ensure_media($in['ref'], $details);
    $seconds = $in['duration'] ?? ($in['position'] ?: null);
    $new = mark_watched($user['id'], $details, $mediaId, $in['season'], $in['episode'], $seconds);
    json_response([
        'newly_watched' => $new,
        'next' => next_episode($details, $in['season'], $in['episode']),
    ] + user_media_state($user['id'], $mediaId)); // library + progress, so the page can update its marks
});

// POST /api/progress/mark — body { type, id, scope: 'season'|'upto', season, episode }
//   season: every aired episode of that season; upto: everything before and including season/episode
//   (anime: episodes 1..episode). Returns the title's new library + progress.
$router->post('/progress/mark', function (array $params, array $user) {
    $body = request_body();
    $ref = parse_ref($body['type'] ?? null, $body['id'] ?? null);
    if ($ref['type'] === 'movie') throw new HttpError(400, 'Use the watched button for movies');
    $scope = $body['scope'] ?? '';
    if (!in_array($scope, ['season', 'upto'], true)) throw new HttpError(400, 'Invalid scope');
    $season = $ref['type'] === 'anime' ? 0 : $body['season'] ?? null;
    $episode = $body['episode'] ?? null;
    if (!is_int($season) || $season < 0 || $season > 1000) throw new HttpError(400, 'Invalid season');
    if ($scope === 'upto' && (!is_int($episode) || $episode < 1 || $episode > 5000)) throw new HttpError(400, 'Invalid episode');

    $details = get_details($ref);
    $mediaId = ensure_media($ref, $details);
    $list = [];
    if ($ref['type'] === 'anime') {
        $last = $scope === 'upto' ? $episode : (int) ($details['aired_episodes'] ?? $details['total_episodes'] ?? 0);
        for ($e = 1; $e <= $last; $e++) $list[] = [0, $e];
    } else {
        foreach (regular_seasons($details) as $s) {
            $n = (int) $s['season_number'];
            if ($scope === 'season' && $n !== $season) continue;
            if ($scope === 'upto' && $n > $season) continue;
            $count = $scope === 'upto' && $n === $season ? $episode : (int) $s['episode_count'];
            for ($e = 1; $e <= $count; $e++) $list[] = [$n, $e];
        }
    }
    $new = mark_many($user['id'], $details, $mediaId, $list);
    json_response(['marked' => $new] + user_media_state($user['id'], $mediaId));
});

// POST /api/progress/unmark — body { type, id, season, episode }: undo one watched mark
$router->post('/progress/unmark', function (array $params, array $user) {
    $in = progress_input(request_body() + ['position' => 0]);
    $mediaId = find_media_id($in['ref']);
    if ($mediaId) unmark_watched($user['id'], $mediaId, $in['season'], $in['episode']);
    json_response(user_media_state($user['id'], $mediaId));
});

// GET /api/progress/continue — unfinished movies/episodes, newest first, one per title
$router->get('/progress/continue', function (array $params, array $user) {
    json_response(['items' => continue_watching($user['id'])]);
});

// DELETE /api/progress/continue/{type}/{id} — remove a title from Continue watching.
// Clears the saved position of its unfinished episodes; watched flags and history stay.
$router->delete('/progress/continue/{type}/{id}', function (array $params, array $user) {
    $mediaId = find_media_id(parse_ref($params['type'], $params['id']));
    if ($mediaId) {
        q('UPDATE progress SET position_sec = 0 WHERE user_id = ? AND media_id = ? AND watched = 0',
          [$user['id'], $mediaId]);
    }
    no_content();
});

// GET /api/watch/{type}/{id}?season=&episode= — everything the watch page needs
$router->get('/watch/{type}/{id}', function (array $params, array $user) {
    $ref = parse_ref($params['type'], $params['id']);
    $season = isset($_GET['season']) ? filter_var($_GET['season'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000]]) : null;
    $episode = isset($_GET['episode']) ? filter_var($_GET['episode'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 65535]]) : null;
    if ($season === false || $episode === false || (($season === null) !== ($episode === null))) {
        throw new HttpError(400, 'Invalid season or episode');
    }
    if ($ref['type'] === 'movie') { $season = $season === null ? null : 0; $episode = $episode === null ? null : 0; }
    if ($ref['type'] === 'anime' && $season !== null) $season = 0;

    $details = details_with_status($user['id'], with_episode_info(get_details($ref)));
    $target = playback_target($user['id'], $details, find_media_id($ref), $season, $episode);

    $episodeInfo = null;
    if ($ref['type'] === 'tv') {
        try {
            foreach (get_season($ref['id'], $target['season'])['episodes'] as $e) {
                if ($e['episode_number'] === $target['episode']) { $episodeInfo = $e; break; }
            }
        } catch (HttpError) {
            // unknown season: play anyway, without the episode title
        }
    }

    $mediaId = find_media_id($ref);
    $remembered = $mediaId ? q_one('SELECT source_id FROM player_memory WHERE user_id = ? AND media_id = ?', [$user['id'], $mediaId]) : null;
    json_response([
        // the player source that last played this title for you (Auto tries it first)
        'source_id' => $remembered['source_id'] ?? null,
        'media' => $details,
        'target' => $target,
        'state' => user_media_state($user['id'], $mediaId),
        'episode' => $episodeInfo,
        'threshold' => watched_threshold($user['id']),
        'skip' => skip_times($user['id'], find_media_id($ref)),
        // the players number like TMDB: shows with an episode group convert back
        'play' => $ref['type'] === 'tv' && $target['season'] > 0
            ? (($p = episode_group_to_tmdb($ref['id'], (int) $target['season'], (int) $target['episode']))
                ? ['season' => $p[0], 'episode' => $p[1]] : null)
            : null,
        // anime: AniSkip's times for this episode; your own times win per kind
        'skip_auto' => $ref['type'] === 'anime' && $target['episode'] > 0
            ? aniskip_times(($details['external_ids']['mal_id'] ?? null) ?: null, (int) $target['episode']) : [],
    ]);
});

/** Your intro/recap times for a show: [{ kind, start, end }]. */
function skip_times(int $userId, ?int $mediaId): array
{
    if (!$mediaId) return [];
    return array_map(fn ($r) => ['kind' => $r['kind'], 'start' => (int) $r['start_sec'], 'end' => (int) $r['end_sec']],
        q_all('SELECT kind, start_sec, end_sec FROM skip_times WHERE user_id = ? AND media_id = ?', [$userId, $mediaId]));
}

// POST /api/skip — body { type, id, kind: 'intro'|'recap', start, end } (seconds); saved once per show
$router->post('/skip', function (array $params, array $user) {
    $body = request_body();
    $ref = parse_ref($body['type'] ?? null, $body['id'] ?? null);
    if ($ref['type'] === 'movie') throw new HttpError(400, 'Skip times are for shows');
    $kind = $body['kind'] ?? '';
    if (!in_array($kind, ['intro', 'recap'], true)) throw new HttpError(400, 'Invalid kind');
    $start = $body['start'] ?? null;
    $end = $body['end'] ?? null;
    if (!is_int($start) || !is_int($end) || $start < 0 || $end <= $start || $end > 3 * 3600) {
        throw new HttpError(400, 'The end must come after the start');
    }
    $mediaId = ensure_media($ref);
    q('INSERT INTO skip_times (user_id, media_id, kind, start_sec, end_sec) VALUES (?, ?, ?, ?, ?)
       ON DUPLICATE KEY UPDATE start_sec = VALUES(start_sec), end_sec = VALUES(end_sec)',
      [$user['id'], $mediaId, $kind, $start, $end]);
    json_response(['skip' => skip_times($user['id'], $mediaId)]);
});

// POST /api/player-source — body { type, id, source }: the player source that played
// this title (or that you picked). An opaque id from the client; Auto tries it first.
$router->post('/player-source', function (array $params, array $user) {
    $body = request_body();
    $ref = parse_ref($body['type'] ?? null, $body['id'] ?? null);
    $source = $body['source'] ?? null;
    if (!is_string($source) || !preg_match('/^[a-z0-9_-]{1,32}$/', $source)) throw new HttpError(400, 'Invalid source');
    q('INSERT INTO player_memory (user_id, media_id, source_id) VALUES (?, ?, ?)
       ON DUPLICATE KEY UPDATE source_id = VALUES(source_id)',
      [$user['id'], ensure_media($ref), $source]);
    no_content();
});

// DELETE /api/skip/{type}/{id}/{kind}
$router->delete('/skip/{type}/{id}/{kind}', function (array $params, array $user) {
    $mediaId = find_media_id(parse_ref($params['type'], $params['id']));
    if ($mediaId) q('DELETE FROM skip_times WHERE user_id = ? AND media_id = ? AND kind = ?', [$user['id'], $mediaId, $params['kind']]);
    json_response(['skip' => skip_times($user['id'], $mediaId)]);
});
