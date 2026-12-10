<?php
declare(strict_types=1);

/** @var Router $router */

// POST /api/reminders — "Notify me" when a title that isn't out yet comes out
// body: { type, id }
$router->post('/reminders', function (array $params, array $user) {
    $body = request_body();
    $ref = parse_ref($body['type'] ?? null, $body['id'] ?? null);
    add_reminder($user['id'], get_details($ref));
    json_response(['reminder' => true]);
});

// DELETE /api/reminders/{type}/{id}
$router->delete('/reminders/{type}/{id}', function (array $params, array $user) {
    $mediaId = find_media_id(parse_ref($params['type'], $params['id']));
    if ($mediaId) remove_reminder($user['id'], $mediaId);
    json_response(['reminder' => false]);
});
