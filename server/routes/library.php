<?php
declare(strict_types=1);

/** @var Router $router */

const LIBRARY_STATUSES = ['watching', 'completed', 'plan_to_watch', 'dropped', 'on_hold'];

function library_row(int $userId, int $mediaId): ?array
{
    return q_one(
        'SELECT status, rating, rewatch_count, started_at, finished_at, updated_at
           FROM library WHERE user_id = ? AND media_id = ?',
        [$userId, $mediaId]
    );
}

// POST /api/library — add a title, change its status, rate it
// body: { type, id, status?, rating? }  (rating: 1-10, or null to clear)
$router->post('/library', function (array $params, array $user) {
    $body = request_body();
    $ref = parse_ref($body['type'] ?? null, $body['id'] ?? null);
    $status = $body['status'] ?? 'plan_to_watch';
    if (!in_array($status, LIBRARY_STATUSES, true)) throw new HttpError(400, 'Invalid status');

    $hasRating = array_key_exists('rating', $body);
    $rating = $body['rating'] ?? null;
    if ($hasRating && $rating !== null && !(is_int($rating) && $rating >= 1 && $rating <= 10)) {
        throw new HttpError(400, 'Rating must be 1-10 or null');
    }

    // Catalog data always comes from the source, never from the client.
    $details = get_details($ref);
    $mediaId = upsert_media($details);
    $old = library_row($user['id'], $mediaId);

    if ($hasRating) {
        q('INSERT INTO library (user_id, media_id, status, rating) VALUES (?, ?, ?, ?)
           ON DUPLICATE KEY UPDATE status = VALUES(status), rating = VALUES(rating)',
          [$user['id'], $mediaId, $status, $rating]);
    } else {
        q('INSERT INTO library (user_id, media_id, status) VALUES (?, ?, ?)
           ON DUPLICATE KEY UPDATE status = VALUES(status)',
          [$user['id'], $mediaId, $status]);
    }

    $ratingChanged = $hasRating && (int) ($old['rating'] ?? 0) !== (int) ($rating ?? 0);
    queue_library_change($user['id'], $details, $old['status'] ?? null, $status, $ratingChanged);

    json_response(['library' => library_row($user['id'], $mediaId)]);
});

// DELETE /api/library/{type}/{id} — remove from your library (progress and history are kept)
$router->delete('/library/{type}/{id}', function (array $params, array $user) {
    $ref = parse_ref($params['type'], $params['id']);
    $mediaId = find_media_id($ref);
    if ($mediaId && ($old = library_row($user['id'], $mediaId))) {
        $ids = $ref['type'] === 'anime' ? ['type' => 'anime', 'anilist_id' => $ref['id']] : ['type' => $ref['type'], 'tmdb_id' => $ref['id']];
        queue_library_change($user['id'], $ids, $old['status'], null);
        q('DELETE FROM library WHERE user_id = ? AND media_id = ?', [$user['id'], $mediaId]);
    }
    no_content();
});

// GET /api/library?status=&type= — your list for the My list page, newest change first
$router->get('/library', function (array $params, array $user) {
    $status = $_GET['status'] ?? null;
    $type = $_GET['type'] ?? null;
    if ($status !== null && !in_array($status, LIBRARY_STATUSES, true)) throw new HttpError(400, 'Invalid status');
    if ($type !== null && !in_array($type, MEDIA_TYPES, true)) throw new HttpError(400, 'Invalid type');

    $rows = q_all(
        "SELECT m.type, m.tmdb_id, m.anilist_id, m.title, m.poster_path, m.year, m.total_episodes,
                l.status, l.rating, l.updated_at,
                (SELECT COUNT(*) FROM progress p
                  WHERE p.user_id = l.user_id AND p.media_id = l.media_id AND p.watched = 1
                    AND (m.type = 'movie' OR p.episode > 0)) AS watched
           FROM library l JOIN media m ON m.id = l.media_id
          WHERE l.user_id = ? AND (? IS NULL OR l.status = ?) AND (? IS NULL OR m.type = ?)
          ORDER BY l.updated_at DESC
          LIMIT 1000",
        [$user['id'], $status, $status, $type, $type]
    );
    $items = array_map(fn ($r) => [
        'type' => $r['type'],
        'id' => (int) ($r['type'] === 'anime' ? $r['anilist_id'] : $r['tmdb_id']),
        'title' => $r['title'],
        'year' => $r['year'],
        'poster' => media_image($r['poster_path'], 'w154'),
        'status' => $r['status'],
        'rating' => $r['rating'] === null ? null : (int) $r['rating'],
        'watched' => (int) $r['watched'],
        'total_episodes' => $r['total_episodes'] === null ? null : (int) $r['total_episodes'],
        'updated_at' => $r['updated_at'],
    ], $rows);

    $counts = [];
    foreach (q_all('SELECT l.status, COUNT(*) AS n FROM library l JOIN media m ON m.id = l.media_id
                     WHERE l.user_id = ? AND (? IS NULL OR m.type = ?) GROUP BY l.status',
                   [$user['id'], $type, $type]) as $c) {
        $counts[$c['status']] = (int) $c['n'];
    }
    json_response(['items' => $items, 'counts' => $counts]);
});
