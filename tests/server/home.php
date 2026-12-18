<?php
declare(strict_types=1);

// Continue watching and Up next (server/src/home.php).

/** Row items as ["Show 1 2x1"]. */
function names(array $items): array
{
    return array_map(fn ($i) => "{$i['title']} {$i['season']}x{$i['episode']}", $items);
}

test('up next: the episode after the one you finished, newest show first', function () {
    $u = new_user();
    $s = show(1, [1 => 10, 2 => 8]);
    $a = anime(1, 12, nextAiring: 6);
    watch($u, $s, 1, 10);
    watch($u, $a, 0, 1);
    age($u, $s, 1, 10, 60);
    same(['Anime 1 0x2', 'Show 1 2x1'], names(up_next($u)));
    same(['Show 1 2x1'], names(up_next($u, 'tv')), 'TV tab');
});

test('up next: skips episodes you already watched', function () {
    $u = new_user();
    $s = show(1, [1 => 10]);
    watch($u, $s, 1, 3, 4, 2);
    age($u, $s, 1, 3, 20);
    age($u, $s, 1, 4, 10);
    same(['Show 1 1x5'], names(up_next($u)));
});

test('up next: a half-watched episode is in Continue watching instead', function () {
    $u = new_user();
    $s = show(1, [1 => 10]);
    watch($u, $s, 1, 1);
    age($u, $s, 1, 1, 10);
    save_progress($u, $s[1], 1, 2, 10, 1500);
    same([['Show 1 1x2'], []], [names(up_next($u)), names(continue_watching($u))], 'opened for 10 seconds');
    save_progress($u, $s[1], 1, 2, 600, 1500);
    same([[], ['Show 1 1x2']], [names(up_next($u)), names(continue_watching($u))], 'half-way');
});

test('up next: not when caught up, dropped or untouched for 90 days', function () {
    $u = new_user();
    $caughtUp = anime(1, 12, nextAiring: 4);
    $dropped = show(2, [1 => 10]);
    $old = show(3, [1 => 10]);
    watch($u, $caughtUp, 0, 1, 2, 3);
    watch($u, $dropped, 1, 1);
    watch($u, $old, 1, 1);
    same(2, count(up_next($u)));
    q("UPDATE library SET status = 'dropped' WHERE media_id = ?", [$dropped[1]]);
    age($u, $old, 1, 1, 91 * 24 * 60);
    same([], up_next($u));
});

test('up next: only your own shows', function () {
    [$ann, $bob] = [new_user('ann'), new_user('bob')];
    $s = show(1, [1 => 10]);
    watch($ann, $s, 1, 1);
    same([1, 0], [count(up_next($ann)), count(up_next($bob))]);
});

test('home: an episode that is new and next shows once, marked New', function () {
    $u = new_user();
    $s = show(1, [1 => 5], ['last_episode_to_air' => ['season_number' => 1, 'episode_number' => 5, 'air_date' => gmdate('Y-m-d', time() - 86400)]]);
    watch($u, $s, 1, 4);
    $rows = array_column(build_home($u)['rows'], 'items', 'id');
    same(['Show 1 1x5'], names($rows['up_next'] ?? []));
    same(true, $rows['up_next'][0]['is_new']);
    same(false, isset($rows['new_episodes']), 'in New episodes too');
});
