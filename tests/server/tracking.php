<?php
declare(strict_types=1);

// Progress, the watched rule, next episode and completion (server/src/tracking.php).

test('next episode: rolls over to the next season, specials left out', function () {
    [$d] = show(1, [0 => 5, 1 => 10, 2 => 8]);
    same(['season' => 1, 'episode' => 5], next_episode($d, 1, 4));
    same(['season' => 2, 'episode' => 1], next_episode($d, 1, 10), 'after the last episode of season 1');
    same(null, next_episode($d, 2, 8), 'after the last episode of all');
});

test('next episode: never one that has not aired', function () {
    [$d] = show(1, [1 => 10, 2 => 8], ['next_episode_to_air' => ['season_number' => 2, 'episode_number' => 3, 'air_date' => '2099-01-01']]);
    same(['season' => 2, 'episode' => 2], next_episode($d, 2, 1));
    same(null, next_episode($d, 2, 2));
    [$a] = anime(1, 12, nextAiring: 5);
    same(['season' => 0, 'episode' => 4], next_episode($a, 0, 3));
    same(null, next_episode($a, 0, 4));
    [$m] = movie(1);
    same(null, next_episode($m, 0, 0));
});

test('progress: saving again keeps one row, and a 0 never wipes the position', function () {
    $u = new_user();
    [, $id] = show(1, [1 => 10]);
    $get = fn () => q_all('SELECT position_sec, duration_sec, watched FROM progress WHERE user_id = ?', [$u]);
    save_progress($u, $id, 1, 1, 600, 1500);
    save_progress($u, $id, 1, 1, 900, null);
    same([['position_sec' => 900, 'duration_sec' => 1500, 'watched' => 0]], $get());
    save_progress($u, $id, 1, 1, 0, null);
    same(900, $get()[0]['position_sec']);
});

test('progress: a watched episode stays watched when you open it again', function () {
    $u = new_user();
    $s = show(1, [1 => 10]);
    watch($u, $s, 1, 1);
    save_progress($u, $s[1], 1, 1, 60, 1500);
    same(['1x1'], watched($u, $s));
});

test('watched: marking twice counts once', function () {
    $u = new_user();
    $s = show(1, [1 => 10]);
    same(true, mark_watched($u, $s[0], $s[1], 1, 1, 1500));
    same(false, mark_watched($u, $s[0], $s[1], 1, 1, 1500));
    same(1, history_count($u), 'history');
    same(1, queued($u, 'trakt'), 'Trakt queue');
    same('watching', status($u, $s));
});

test('completed: an ended show after its last episode, without the specials', function () {
    $u = new_user();
    $s = show(1, [0 => 3, 1 => 2, 2 => 1], ['status' => 'Ended']);
    watch($u, $s, 1, 1, 2);
    watch($u, $s, 0, 1);
    same('watching', status($u, $s), 'a special does not count as the missing episode');
    watch($u, $s, 2, 1);
    same('completed', status($u, $s));
});

test('completed: not while the show still runs', function () {
    $u = new_user();
    $s = show(1, [1 => 2]);
    watch($u, $s, 1, 1, 2);
    same('watching', status($u, $s));
});

test('completed: finished anime and movies', function () {
    $u = new_user();
    $a = anime(1, 2);
    $m = movie(1);
    watch($u, $a, 0, 1);
    same('watching', status($u, $a));
    watch($u, $a, 0, 2);
    watch($u, $m, 0, 0);
    same(['completed', 'completed'], [status($u, $a), status($u, $m)]);
});

test('completed: starting a rewatch keeps the title completed', function () {
    $u = new_user();
    $m = movie(1);
    watch($u, $m, 0, 0);
    mark_started($u, $m[1]);
    same('completed', status($u, $m));
});

test('resume: not in the first 30 seconds, past 95 % or once watched', function () {
    $at = fn (int $pos, int $watched = 0) => resume_position(['position_sec' => $pos, 'duration_sec' => 1000, 'watched' => $watched]);
    same([0, 30, 950, 0, 0], [$at(29), $at(30), $at(950), $at(951), $at(500, 1)]);
});

test('opening a show: the half-watched episode, or the one after your last', function () {
    $u = new_user();
    $s = show(1, [1 => 10, 2 => 8]);
    $open = fn () => array_slice(playback_target($u, $s[0], $s[1], null, null), 0, 3);
    same(['season' => 1, 'episode' => 1, 'start_at' => 0], $open(), 'never watched');
    watch($u, $s, 1, 10);
    age($u, $s, 1, 10, 5);
    same(['season' => 2, 'episode' => 1, 'start_at' => 0], $open(), 'finished season 1');
    save_progress($u, $s[1], 2, 1, 700, 1500);
    same(['season' => 2, 'episode' => 1, 'start_at' => 700], $open(), 'half-way');
});

test('marking a season: aired episodes only, one sync update for anime', function () {
    $u = new_user();
    $s = show(1, [1 => 4], ['next_episode_to_air' => ['season_number' => 1, 'episode_number' => 3, 'air_date' => '2099-01-01']]);
    same(2, mark_many($u, $s[0], $s[1], [[1, 1], [1, 2], [1, 3], [1, 4]]));
    same(['1x1', '1x2'], watched($u, $s));
    $a = anime(1, 3);
    same(3, mark_many($u, $a[0], $a[1], [[0, 1], [0, 2], [0, 3]]));
    same('completed', status($u, $a));
    same(1, queued($u, 'anilist'));
});

test('unmarking: goes back to watching and leaves the other episodes alone', function () {
    $u = new_user();
    $a = anime(1, 2);
    watch($u, $a, 0, 1, 2);
    $before = queued($u);
    unmark_watched($u, $a[1], 0, 2);
    same(['0x1'], watched($u, $a));
    same('watching', status($u, $a));
    same(1, history_count($u));
    same($before, queued($u), 'an undo is not sent to AniList');
});

test('users: one person\'s marks never touch another\'s', function () {
    [$ann, $bob] = [new_user('ann'), new_user('bob')];
    $s = show(1, [1 => 10]);
    watch($ann, $s, 1, 1, 2);
    watch($bob, $s, 1, 1);
    unmark_watched($bob, $s[1], 1, 1);
    same(['1x1', '1x2'], watched($ann, $s));
    same([], watched($bob, $s));
    same([2, 0], [history_count($ann), history_count($bob)]);
});

test('database: strict on every server, so a value that does not fit fails instead of being cut off', function () {
    same(true, str_contains(q_one('SELECT @@SESSION.sql_mode AS m')['m'], 'STRICT_ALL_TABLES'));
});
