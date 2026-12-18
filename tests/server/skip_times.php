<?php
declare(strict_types=1);

// Skip times from TheIntroDB (server/src/introdb.php).

test('skip times: wrong and useless entries are dropped', function () {
    Fake::$introdb = [
        'intro' => [['start_ms' => 90500, 'end_ms' => 120900], ['start_ms' => 0, 'end_ms' => 8000], ['start_ms' => 200000, 'end_ms' => null]],
        'recap' => [['start_ms' => 0, 'end_ms' => 0]],
        'credits' => [['start_ms' => 2500000, 'end_ms' => null], ['start_ms' => 60000, 'end_ms' => 100000]], // opening credits filed as credits
    ];
    same([
        ['kind' => 'intro', 'start' => 90, 'end' => 120],
        ['kind' => 'outro', 'start' => 2500, 'end' => null],
    ], introdb_times(1, 1, 1));
});

test('skip times: asked once, then kept', function () {
    Fake::$introdb = ['recap' => [['start_ms' => null, 'end_ms' => 60000]]];
    $first = introdb_times(1, 1, 1);
    same([['kind' => 'recap', 'start' => 0, 'end' => 60]], $first);
    same($first, introdb_times(1, 1, 1));
    same(1, count(Fake::$calls));
});

test('skip times: the watch page still works when the service is down', function () {
    Fake::$fail['introdb'] = 500;
    same([], introdb_times(1, 1, 1));
    same([], introdb_times(1, 1, 1));
    same(1, count(Fake::$calls), 'not asked again right away');
});
