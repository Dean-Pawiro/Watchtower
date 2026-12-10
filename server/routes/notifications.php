<?php
declare(strict_types=1);

/** @var Router $router */

// GET /api/notifications — new episodes of shows you're watching
$router->get('/notifications', function (array $params, array $user) {
    json_response(notifications((int) $user['id']));
});

// POST /api/notifications/seen — the bell was opened: everything so far is read
$router->post('/notifications/seen', function (array $params, array $user) {
    set_user_setting((int) $user['id'], 'notifications_seen_at', gmdate('c'));
    json_response(['ok' => true]);
});
