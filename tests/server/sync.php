<?php
declare(strict_types=1);

// AniList, MyAnimeList and Trakt sync (server/src/sync.php). The rule that matters most:
// nothing is ever lowered or unmarked, on either side.

/** Sends the queue, without pulling. */
function push(int $u): void
{
    run_sync($u, pull: false);
}

test('AniList: several episodes go out as one update', function () {
    $u = new_user();
    link_account($u, 'anilist');
    watch($u, anime(1, 12), 0, 1, 2, 3);
    push($u);
    same([['mediaId' => 1, 'progress' => 3, 'status' => 'CURRENT']], Fake::sent('anilist'));
    same(0, queued($u));
});

test('AniList: never lowers progress there', function () {
    $u = new_user();
    link_account($u, 'anilist');
    Fake::$anilist[1] = ['progress' => 8, 'status' => 'COMPLETED', 'score' => 0];
    watch($u, anime(1, 12), 0, 1, 2);
    push($u);
    same(['progress' => 8, 'status' => 'COMPLETED', 'score' => 0], Fake::$anilist[1]);
    same(0, queued($u));
});

test('AniList: a rewatch there is not turned back into watching', function () {
    $u = new_user();
    link_account($u, 'anilist');
    Fake::$anilist[1] = ['progress' => 1, 'status' => 'REPEATING', 'score' => 0];
    watch($u, anime(1, 12), 0, 1, 2);
    push($u);
    same(['progress' => 2, 'status' => 'REPEATING', 'score' => 0], Fake::$anilist[1]);
});

test('AniList pull: takes higher progress, never lowers or unmarks yours', function () {
    $u = new_user();
    link_account($u, 'anilist');
    [$ahead, $behind] = [anime(1, 12), anime(2, 12)];
    Fake::$anilist = [
        1 => ['progress' => 4, 'status' => 'CURRENT', 'score' => 80],
        2 => ['progress' => 1, 'status' => 'DROPPED', 'score' => 30],
    ];
    watch($u, $ahead, 0, 1);
    watch($u, $behind, 0, 1, 2, 3);
    q('UPDATE library SET rating = 9 WHERE media_id = ?', [$ahead[1]]);
    pull_anilist($u);
    same(['0x1', '0x2', '0x3', '0x4'], watched($u, $ahead));
    same(['0x1', '0x2', '0x3'], watched($u, $behind));
    same('watching', status($u, $behind));
    same([9, 3], array_column(q_all('SELECT rating FROM library WHERE user_id = ? ORDER BY media_id', [$u]), 'rating'), 'yours stays, a missing one is filled in');
    same(0, pull_anilist($u)['updated'], 'a second pull changes nothing');
});

test('MyAnimeList: sends progress and rating, never lowers it', function () {
    $u = new_user();
    link_account($u, 'mal');
    [$a, $b] = [anime(1, 12), anime(2, 12)];
    Fake::$mal[1002] = mal_entry(9, 'completed');
    watch($u, $a, 0, 1, 2);
    watch($u, $b, 0, 1);
    q('UPDATE library SET rating = 7 WHERE media_id = ?', [$a[1]]);
    push($u);
    same([mal_entry(2, 'watching', 7), mal_entry(9, 'completed')], [Fake::$mal[1001], Fake::$mal[1002]]);
    same(0, queued($u, 'mal'));
});

test('AniList and MyAnimeList linked: both end up the same, then it stops', function () {
    $u = new_user();
    link_account($u, 'anilist');
    link_account($u, 'mal');
    anime(1, 12);
    anime(2, 12);
    Fake::$anilist[1] = ['progress' => 5, 'status' => 'CURRENT', 'score' => 80];
    Fake::$mal[1002] = mal_entry(3, 'on_hold', 6);
    for ($day = 1; $day <= 3; $day++) {
        q('UPDATE oauth_tokens SET pulled_at = NULL');
        foreach (run_sync($u) as $account => $r) same(null, $r['error'] ?? null, $account);
        push($u);
    }
    same(['progress' => 3, 'status' => 'PAUSED', 'score' => 60], Fake::$anilist[2]);
    same(mal_entry(5, 'watching', 8), Fake::$mal[1001]);
    same([1, 1], [count(Fake::sent('anilist')), count(Fake::sent('mal'))], 'updates sent in three days');
    same(0, queued($u));
});

test('failed sync: waits longer each time and keeps the change', function () {
    $u = new_user();
    link_account($u, 'anilist');
    watch($u, anime(1, 12), 0, 1);
    Fake::$fail['anilist'] = 429; // AniList's rate limit
    $row = fn () => q_one('SELECT attempts, stuck, TIMESTAMPDIFF(SECOND, NOW(), next_try) AS wait_sec FROM sync_queue WHERE user_id = ?', [$u]);
    foreach ([60, 300, 1800, 21600, 21600] as $i => $wait) {
        push($u);
        $r = $row();
        same([$i + 1, 0], [$r['attempts'], $r['stuck']]);
        same(true, abs($r['wait_sec'] - $wait) <= 5, 'wait after try ' . ($i + 1) . ": {$r['wait_sec']} s");
        push($u);
        same($i + 1, $row()['attempts'], 'tried again before its time');
        q('UPDATE sync_queue SET next_try = NOW()');
    }
    Fake::$fail = [];
    push($u);
    same([1, 0], [Fake::$anilist[1]['progress'] ?? null, queued($u)], 'sent once AniList is back');
});

test('failed login: shown on the Sync page, nothing is lost', function () {
    $u = new_user();
    link_account($u, 'anilist');
    watch($u, anime(1, 12), 0, 1);
    Fake::$fail['anilist'] = 401;
    push($u);
    $anilist = sync_status($u)['accounts'][0];
    same(['AniList rejected the login: reconnect AniList', 1], [$anilist['error'], $anilist['pending']]);
});

test('Trakt: an expired login is renewed and the change still goes out', function () {
    $u = new_user();
    link_account($u, 'trakt');
    watch($u, show(1, [1 => 10]), 1, 1);
    Fake::$validToken = 'another one';
    push($u);
    same(['access_token' => 'renewed', 'refresh_token' => 'r2'], q_one('SELECT access_token, refresh_token FROM oauth_tokens WHERE user_id = ?', [$u]));
    same(0, queued($u));
});

test('Trakt: one unknown title does not hold up the rest', function () {
    $u = new_user();
    link_account($u, 'trakt');
    Fake::$trakt['/sync/history'] = ['not_found' => ['movies' => [['ids' => ['tmdb' => 2]]], 'shows' => []]];
    watch($u, movie(1), 0, 0);
    watch($u, movie(2), 0, 0);
    watch($u, show(3, [1 => 10, 2 => 5]), 2, 4);
    push($u);
    $sent = Fake::sent('trakt')[0];
    same([1, 2], array_map(fn ($m) => $m['ids']['tmdb'], $sent['movies']));
    $season = $sent['shows'][0]['seasons'][0];
    same([3, 2, 4], [$sent['shows'][0]['ids']['tmdb'], $season['number'], $season['episodes'][0]['number']]);
    $left = q_all('SELECT payload, stuck FROM sync_queue WHERE user_id = ?', [$u]);
    same([[2, 1]], array_map(fn ($r) => [json_decode($r['payload'], true)['tmdb_id'], $r['stuck']], $left), 'left in the queue, as stuck');
});

test('Trakt pull: adds what is missing, keeps yours, no double history', function () {
    $u = new_user();
    link_account($u, 'trakt');
    $s = show(1, [1 => 10]);
    $m = movie(2);
    watch($u, $s, 1, 5, 6);
    $at = '2026-01-02T10:00:00Z';
    Fake::$trakt = [
        '/sync/watched/shows' => [['show' => ['ids' => ['tmdb' => 1]], 'seasons' => [['number' => 1, 'episodes' => [
            ['number' => 1, 'last_watched_at' => $at], ['number' => 5, 'last_watched_at' => $at]]]]]],
        '/sync/watched/movies' => [['movie' => ['ids' => ['tmdb' => 2]], 'last_watched_at' => $at]],
        '/sync/watchlist' => [['type' => 'show', 'show' => ['ids' => ['tmdb' => 1]]]],
    ];
    $before = queued($u);
    pull_trakt($u);
    pull_trakt($u);
    same(['1x1', '1x5', '1x6'], watched($u, $s));
    same(['watching', 'completed'], [status($u, $s), status($u, $m)], 'the watchlist does not reset a show you watch');
    same(4, history_count($u));
    same($before, queued($u), 'what came from Trakt is not sent back');
});

test('Trakt: a show with its own parts uses TMDB\'s numbers there', function () {
    $u = new_user();
    link_account($u, 'trakt');
    $ep = fn (int $e, int $order) => ['season_number' => 1, 'episode_number' => $e, 'order' => $order];
    Fake::$tmdb['tv/episode_group/' . EPISODE_GROUPS[71446]] = ['groups' => [
        ['name' => 'Part 1', 'order' => 1, 'episodes' => [$ep(1, 0), $ep(2, 1)]],
        ['name' => 'Part 2', 'order' => 2, 'episodes' => [$ep(3, 0), $ep(4, 1)]],
    ]];
    $s = show(71446, [1 => 4]);
    same(['season' => 2, 'episode' => 1], next_episode($s[0], 1, 2));
    watch($u, $s, 2, 2);
    push($u);
    $season = Fake::sent('trakt')[0]['shows'][0]['seasons'][0];
    same([1, 4], [$season['number'], $season['episodes'][0]['number']], 'part 2 episode 2');
    Fake::$trakt['/sync/watched/shows'] = [['show' => ['ids' => ['tmdb' => 71446]], 'seasons' => [['number' => 1, 'episodes' => [['number' => 3]]]]]];
    pull_trakt($u);
    same(['2x1', '2x2'], watched($u, $s));
});

test('users: a sync only sends that person\'s changes', function () {
    [$ann, $bob] = [new_user('ann'), new_user('bob')];
    foreach ([$ann, $bob] as $u) {
        link_account($u, 'anilist');
        link_account($u, 'trakt');
    }
    watch($ann, anime(1, 12), 0, 1);
    watch($bob, anime(2, 12), 0, 1);
    watch($ann, movie(1), 0, 0);
    watch($bob, movie(2), 0, 0);
    push($ann);
    same([1], array_keys(Fake::$anilist), 'AniList');
    same([1], array_map(fn ($m) => $m['ids']['tmdb'], Fake::sent('trakt')[0]['movies']), 'Trakt');
    same([0, 2], [queued($ann), queued($bob)]);
});
