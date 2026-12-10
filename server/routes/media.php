<?php
declare(strict_types=1);

/** @var Router $router */

function user_media_state(int $userId, ?int $mediaId): array
{
    if (!$mediaId) return ['library' => null, 'progress' => []];
    $library = q_one(
        'SELECT status, rating, rewatch_count, started_at, finished_at, updated_at
           FROM library WHERE user_id = ? AND media_id = ?',
        [$userId, $mediaId]
    );
    $progress = q_all(
        'SELECT season, episode, position_sec, duration_sec, watched, updated_at
           FROM progress WHERE user_id = ? AND media_id = ?
          ORDER BY season, episode',
        [$userId, $mediaId]
    );
    foreach ($progress as &$p) $p['watched'] = (bool) $p['watched'];
    return ['library' => $library, 'progress' => $progress];
}

// GET /api/media/{type}/{id} — details + your status + episode progress
$router->get('/media/{type}/{id}', function (array $params, array $user) {
    $ref = parse_ref($params['type'], $params['id']);
    $media = details_with_status($user['id'], with_episode_info(get_details($ref)));
    $mediaId = find_media_id($ref);
    // showtimes at TBL Cinemas (src/tbl.php), from the cached schedule
    $tbl = $ref['type'] === 'movie' ? tbl_showings_for($ref['id']) : null;
    json_response(['media' => $media, 'reminder' => has_reminder($user['id'], $mediaId), 'tbl' => $tbl] + user_media_state($user['id'], $mediaId));
});

// GET /api/media/tv/{id}/season/{season} — episode list for one TV season
$router->get('/media/tv/{id}/season/{season}', function (array $params) {
    $ref = parse_ref('tv', $params['id']);
    $season = filter_var($params['season'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000]]);
    if ($season === false) throw new HttpError(400, 'Invalid season');
    json_response(get_season($ref['id'], $season));
});

// GET /api/media/anime/{id}/seasons — the franchise's TV seasons in order (prequels and sequels)
$router->get('/media/anime/{id}/seasons', function (array $params) {
    $ref = parse_ref('anime', $params['id']);
    json_response(['seasons' => anime_seasons($ref['id'])]);
});
