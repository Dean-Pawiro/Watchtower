<?php
declare(strict_types=1);

/** @var Router $router */

// GET /api/stats — hours per month, totals, top genres, streaks, this year
$router->get('/stats', function (array $params, array $user) {
    json_response(build_stats($user['id']));
});
