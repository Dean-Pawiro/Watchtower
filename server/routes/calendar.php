<?php
declare(strict_types=1);

/** @var Router $router */

// GET /api/calendar?from=YYYY-MM-DD&to=YYYY-MM-DD — air dates and releases for your list (max 62 days)
$router->get('/calendar', function (array $params, array $user) {
    $valid = fn ($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
    $from = $_GET['from'] ?? date('Y-m-d');
    $to = $_GET['to'] ?? date('Y-m-d', strtotime('+6 days'));
    if (!$valid($from) || !$valid($to) || $to < $from) throw new HttpError(400, 'Invalid date range');
    if ((strtotime($to) - strtotime($from)) / 86400 > CALENDAR_MAX_DAYS) throw new HttpError(400, 'Range is too long');
    json_response(build_calendar($user['id'], $from, $to));
});
