<?php
declare(strict_types=1);

/** @var Router $router */

const HISTORY_PAGE = 60;

// GET /api/history?type=&offset= — everything you finished, newest first
// type: movie, tv, anime or asian (the shared row filter); offset: entries already shown
$router->get('/history', function (array $params, array $user) {
    $type = $_GET['type'] ?? null;
    if ($type !== null && !in_array($type, [...MEDIA_TYPES, 'asian'], true)) throw new HttpError(400, 'Invalid type');
    $offset = filter_var($_GET['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000000]]);
    if ($offset === false) throw new HttpError(400, 'Invalid offset');

    // one extra row says whether there's a next page
    $rows = q_all(
        'SELECT h.id, h.season, h.episode, h.watched_at, h.seconds,
                m.type, m.tmdb_id, m.anilist_id, m.title, m.poster_path, m.backdrop_path
           FROM history h JOIN media m ON m.id = h.media_id
          WHERE h.user_id = ? AND ' . TYPE_FILTER_SQL . '
          ORDER BY h.watched_at DESC, h.id DESC
          LIMIT ? OFFSET ?',
        [$user['id'], ...type_filter_params($type), HISTORY_PAGE + 1, $offset]
    );
    $more = count($rows) > HISTORY_PAGE;
    $items = array_map(fn ($r) => [
        'entry' => (int) $r['id'],
        'type' => $r['type'],
        'id' => (int) ($r['type'] === 'anime' ? $r['anilist_id'] : $r['tmdb_id']),
        'title' => $r['title'],
        'poster' => media_image($r['poster_path'], 'w185'),
        'backdrop' => media_image($r['backdrop_path'], 'w300'),
        'season' => $r['season'] === null ? null : (int) $r['season'],
        'episode' => $r['episode'] === null ? null : (int) $r['episode'],
        'watched_at' => date('c', strtotime($r['watched_at'])),
        'seconds' => $r['seconds'] === null ? null : (int) $r['seconds'],
    ], array_slice($rows, 0, HISTORY_PAGE));
    json_response(['items' => $items, 'more' => $more]);
});

// DELETE /api/history/{entry} — removes one entry; the episode stays marked watched
$router->delete('/history/{entry}', function (array $params, array $user) {
    $entry = filter_var($params['entry'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($entry === false) throw new HttpError(400, 'Invalid entry');
    q('DELETE FROM history WHERE id = ? AND user_id = ?', [$entry, $user['id']]);
    json_response(['ok' => true]);
});
