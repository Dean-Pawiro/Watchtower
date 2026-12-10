<?php
declare(strict_types=1);

/** @var Router $router */

// GET /api/home?type= — all homescreen rows in one response; type = movie | tv | anime for a tab
$router->get('/home', function (array $params, array $user) {
    $type = $_GET['type'] ?? null;
    if ($type !== null && !in_array($type, [...MEDIA_TYPES, 'asian'], true)) throw new HttpError(400, 'Invalid type');
    json_response(build_home($user['id'], $type));
});

// GET /api/home/hero?type= — just the hero slides (the home page's Movies/Series/Anime toggle)
$router->get('/home/hero', function (array $params, array $user) {
    $type = $_GET['type'] ?? null;
    if ($type !== null && !in_array($type, [...MEDIA_TYPES, 'asian'], true)) throw new HttpError(400, 'Invalid type');
    $heroes = home_heroes($type);
    $rows = [];
    annotate_status($user['id'], $heroes, $rows);
    json_response(['heroes' => $heroes]);
});
