<?php
declare(strict_types=1);

/** @var Router $router */

// GET /api/browse?source=asian|vivamax|all&kind=tv|movie|anime&lang=&genre=&year=&year_from=&year_to=&min_rating=&status=&format=&season=&sort=&page=
$router->get('/browse', function (array $params, array $user) {
    $page = browse(browse_filters($_GET));
    if (isset($page['items'])) $page['items'] = with_status($user['id'], $page['items']);
    json_response($page);
});

// GET /api/browse/genres — genre lists for the filters
$router->get('/browse/genres', function () {
    json_response(browse_genres());
});
