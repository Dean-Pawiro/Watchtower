<?php
declare(strict_types=1);

// Homescreen rows (build plan, "Homescreen and data sources"). Personal rows
// first, discovery rows after. Each row is cached through api_cache with the
// plan's TTLs; one failing row never breaks the page.

/** Poster/backdrop URL for a media row: TMDB paths are built, AniList URLs pass through. */
function media_image(?string $path, string $size): ?string
{
    if (!$path) return null;
    return str_starts_with($path, 'http') ? $path : tmdb_img($path, $size);
}

/** A TMDB list result as a card (from_tmdb_result plus a backdrop). */
function tmdb_card(array $r, ?string $type = null): ?array
{
    $r['media_type'] = $r['media_type'] ?? $type;
    if (!in_array($r['media_type'], ['movie', 'tv'], true)) return null;
    return from_tmdb_result($r) + ['backdrop' => tmdb_img($r['backdrop_path'] ?? null, 'w780')];
}

function anilist_card(array $m): ?array
{
    if (!empty($m['isAdult'])) return null;
    return from_anilist_result($m) + ['backdrop' => $m['bannerImage'] ?? null];
}

function tmdb_cards(array $results, ?string $type = null, int $limit = 20): array
{
    return array_slice(array_values(array_filter(array_map(fn ($r) => tmdb_card($r, $type), $results))), 0, $limit);
}

/**
 * "Playing at TBL Cinemas": films on the TBL schedule that matched a TMDB movie,
 * soonest showing first. Built from the cached schedule (no TMDB call): the poster
 * is TMDB's, by the file name TBL uses. `tbl_next` is the next showing.
 */
function tbl_cards(): array
{
    $cards = [];
    foreach (tbl_now_showing() as $f) {
        if (!$f['tmdb_id']) continue; // no TMDB match: no title page to open
        $file = $f['page']['poster_file'] ?? null;
        $cards[] = [
            'type' => 'movie',
            'id' => $f['tmdb_id'],
            'title' => $f['title'],
            'year' => null,
            'poster' => $file ? tmdb_img('/' . $file, 'w342') : ($f['page']['poster'] ?? null),
            'rating' => null,
            'source' => 'tmdb',
            'backdrop' => null,
            'tbl_next' => $f['showings'][0],
        ];
    }
    return $cards;
}

// ---- personal rows ----

/** Unfinished movies/episodes, newest first, one per title. */
function continue_watching(int $userId, ?string $type = null): array
{
    $rows = q_all(
        'SELECT p.season, p.episode, p.position_sec, p.duration_sec, p.updated_at,
                m.type, m.tmdb_id, m.anilist_id, m.title, m.poster_path, m.backdrop_path, m.year
           FROM progress p
           JOIN media m ON m.id = p.media_id
          WHERE p.user_id = ? AND p.watched = 0 AND p.position_sec >= ?
            AND ' . TYPE_FILTER_SQL . '
            AND p.id = (SELECT p2.id FROM progress p2
                         WHERE p2.user_id = p.user_id AND p2.media_id = p.media_id
                         ORDER BY p2.updated_at DESC, p2.id DESC LIMIT 1)
          ORDER BY p.updated_at DESC
          LIMIT 20',
        [$userId, RESUME_MIN_SEC, ...type_filter_params($type)]
    );
    return array_map(fn ($r) => [
        'type' => $r['type'],
        'id' => $r['type'] === 'anime' ? $r['anilist_id'] : $r['tmdb_id'],
        'title' => $r['title'],
        'year' => $r['year'],
        'poster' => media_image($r['poster_path'], 'w342'),
        'backdrop' => media_image($r['backdrop_path'], 'w780'),
        'season' => $r['season'],
        'episode' => $r['episode'],
        'position_sec' => $r['position_sec'],
        'duration_sec' => $r['duration_sec'],
        'updated_at' => $r['updated_at'],
    ], $rows);
}

const UP_NEXT_DAYS = 90; // shows you haven't touched for longer leave the row

/**
 * Up next: the next aired episode of each show/anime you're watching, when you finished
 * the one before it (a half-watched episode is in Continue watching instead). Newest first.
 * An episode opened for under RESUME_MIN_SEC counts as not started, so it stays here.
 * Uses the same cached airing lookups as new_episodes().
 */
function up_next(int $userId, ?string $type = null): array
{
    $rows = q_all(
        "SELECT p.season, p.episode, p.watched, p.updated_at, m.id AS media_id, m.type, m.tmdb_id, m.anilist_id,
                m.title, m.poster_path, m.backdrop_path, m.year, m.total_episodes
           FROM progress p
           JOIN media m ON m.id = p.media_id
           JOIN library l ON l.user_id = p.user_id AND l.media_id = p.media_id
          WHERE p.user_id = ? AND l.status = 'watching' AND m.type IN ('tv', 'anime')
            AND " . TYPE_FILTER_SQL . "
            AND p.updated_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
            AND (p.watched = 1 OR (p.position_sec BETWEEN 1 AND ?
                 AND EXISTS (SELECT 1 FROM progress w WHERE w.user_id = p.user_id AND w.media_id = p.media_id AND w.watched = 1)))
            AND p.id = (SELECT p2.id FROM progress p2
                         WHERE p2.user_id = p.user_id AND p2.media_id = p.media_id
                         ORDER BY p2.updated_at DESC, p2.id DESC LIMIT 1)
          ORDER BY p.updated_at DESC
          LIMIT 30",
        [$userId, ...type_filter_params($type), UP_NEXT_DAYS, RESUME_MIN_SEC - 1]
    );

    $items = [];
    foreach ($rows as $r) {
        try {
            $next = ['season' => (int) $r['season'], 'episode' => (int) $r['episode']];
            if ((int) $r['watched'] === 1) {
                $next = next_unwatched($userId, (int) $r['media_id'], airing_details($r), $next['season'], $next['episode']);
            }
        } catch (Throwable $e) {
            error_log('[home] up next for ' . $r['title'] . ': ' . $e->getMessage());
            continue;
        }
        if (!$next) continue; // caught up
        $items[] = [
            'type' => $r['type'],
            'id' => $r['type'] === 'anime' ? $r['anilist_id'] : $r['tmdb_id'],
            'title' => $r['title'],
            'year' => $r['year'],
            'poster' => media_image($r['poster_path'], 'w342'),
            'backdrop' => media_image($r['backdrop_path'], 'w780'),
            'season' => $next['season'],
            'episode' => $next['episode'],
            'up_next' => true,
            'is_new' => false,
            'watched_at' => date('c', strtotime($r['updated_at'])),
        ];
    }
    return $items;
}

/** The part of a title's details next_episode() needs, from the light 3 h airing lookups. */
function airing_details(array $media): array
{
    if ($media['type'] === 'tv') return from_tmdb_details('tv', tmdb_tv_airing((int) $media['tmdb_id']));
    $airing = anilist_airing_info((int) $media['anilist_id'])['Media']['nextAiringEpisode'] ?? null;
    return ['type' => 'anime', 'aired_episodes' => $airing ? (int) $airing['episode'] - 1 : (int) ($media['total_episodes'] ?? 0)];
}

/** The first aired episode after (s, e) that isn't watched yet, or null when caught up. */
function next_unwatched(int $userId, int $mediaId, array $details, int $season, int $episode): ?array
{
    $watched = [];
    foreach (q_all('SELECT season, episode FROM progress WHERE user_id = ? AND media_id = ? AND watched = 1', [$userId, $mediaId]) as $w) {
        $watched[$w['season'] . ':' . $w['episode']] = true;
    }
    $next = next_episode($details, $season, $episode);
    while ($next && isset($watched[$next['season'] . ':' . $next['episode']])) {
        $next = next_episode($details, $next['season'], $next['episode']);
    }
    return $next;
}

function library_cards(int $userId, string $status, ?string $type = null): array
{
    $rows = q_all(
        'SELECT m.type, m.tmdb_id, m.anilist_id, m.title, m.poster_path, m.backdrop_path, m.year,
                (SELECT COUNT(*) FROM progress p WHERE p.user_id = l.user_id AND p.media_id = l.media_id
                    AND p.watched = 1 AND m.type <> ?) AS watched_eps
           FROM library l JOIN media m ON m.id = l.media_id
          WHERE l.user_id = ? AND l.status = ? AND ' . TYPE_FILTER_SQL . '
          ORDER BY l.updated_at DESC
          LIMIT 30',
        ['movie', $userId, $status, ...type_filter_params($type)]
    );
    return array_map(fn ($r) => [
        'type' => $r['type'],
        'id' => $r['type'] === 'anime' ? $r['anilist_id'] : $r['tmdb_id'],
        'title' => $r['title'],
        'year' => $r['year'],
        'poster' => media_image($r['poster_path'], 'w342'),
        'backdrop' => media_image($r['backdrop_path'], 'w780'),
        'watched_eps' => (int) $r['watched_eps'],
    ], $rows);
}

/**
 * Shows/anime you're watching with a new episode (aired in the last 14 days,
 * not watched yet) or one airing in the next 7 days. TMDB next/last episode
 * for TV, AniList nextAiringEpisode for anime; both cached 3 h.
 */
function new_episodes(int $userId, int $now, ?string $type = null): array
{
    $watching = q_all(
        "SELECT m.id AS media_id, m.type, m.tmdb_id, m.anilist_id, m.title, m.poster_path, m.backdrop_path, m.year
           FROM library l JOIN media m ON m.id = l.media_id
          WHERE l.user_id = ? AND l.status = 'watching' AND m.type IN ('tv', 'anime')
            AND " . TYPE_FILTER_SQL . "
          ORDER BY l.updated_at DESC
          LIMIT 40",
        [$userId, ...type_filter_params($type)]
    );

    $new = [];
    $upcoming = [];
    foreach ($watching as $m) {
        $watched = function (int $s, int $e) use ($userId, $m): bool {
            return (bool) q_one('SELECT 1 AS ok FROM progress WHERE user_id = ? AND media_id = ? AND season = ? AND episode = ? AND watched = 1',
                [$userId, $m['media_id'], $s, $e]);
        };
        $card = [
            'type' => $m['type'],
            'id' => $m['type'] === 'anime' ? $m['anilist_id'] : $m['tmdb_id'],
            'title' => $m['title'],
            'year' => $m['year'],
            'poster' => media_image($m['poster_path'], 'w342'),
            'backdrop' => media_image($m['backdrop_path'], 'w780'),
        ];

        try {
            if ($m['type'] === 'tv') {
                $d = tmdb_tv_airing((int) $m['tmdb_id']);
                $last = $d['last_episode_to_air'] ?? null;
                $next = $d['next_episode_to_air'] ?? null;
                if ($last && !empty($last['air_date'])) {
                    $airedAt = strtotime($last['air_date'] . ' 12:00 UTC');
                    if ($airedAt >= $now - 14 * 86400 && !$watched((int) $last['season_number'], (int) $last['episode_number'])) {
                        $new[] = $card + ['season' => $last['season_number'], 'episode' => $last['episode_number'],
                            'air_at' => gmdate('c', $airedAt), 'is_new' => true];
                        continue;
                    }
                }
                if ($next && !empty($next['air_date'])) {
                    $airAt = strtotime($next['air_date'] . ' 12:00 UTC');
                    if ($airAt <= $now + 7 * 86400) {
                        $upcoming[] = $card + ['season' => $next['season_number'], 'episode' => $next['episode_number'],
                            'air_at' => gmdate('c', $airAt), 'is_new' => false];
                    }
                }
            } else {
                $next = anilist_airing_info((int) $m['anilist_id'])['Media']['nextAiringEpisode'] ?? null;
                if (!$next) continue;
                $prev = $next['episode'] - 1;
                $prevAiredAt = $prev >= 1 ? anilist_episode_airing_at((int) $m['anilist_id'], $prev) : null;
                if ($prevAiredAt && $prevAiredAt <= $now && $prevAiredAt >= $now - 14 * 86400 && !$watched(0, $prev)) {
                    $new[] = $card + ['season' => 0, 'episode' => $prev,
                        'air_at' => gmdate('c', $prevAiredAt), 'is_new' => true];
                } elseif ($next['airingAt'] <= $now + 7 * 86400) {
                    $upcoming[] = $card + ['season' => 0, 'episode' => $next['episode'],
                        'air_at' => gmdate('c', $next['airingAt']), 'is_new' => false];
                }
            }
        } catch (Throwable $e) {
            error_log('[home] new episodes for ' . $m['title'] . ': ' . $e->getMessage());
        }
    }

    usort($new, fn ($a, $b) => strcmp($b['air_at'], $a['air_at']));
    usort($upcoming, fn ($a, $b) => strcmp($a['air_at'], $b['air_at']));
    return array_merge($new, $upcoming);
}

/** Recommendations for your most recently completed title. Returns [title, cards]. */
function because_you_watched(int $userId, ?string $type = null): ?array
{
    $last = q_one(
        "SELECT m.type, m.tmdb_id, m.anilist_id, m.title
           FROM library l JOIN media m ON m.id = l.media_id
          WHERE l.user_id = ? AND l.status = 'completed' AND " . TYPE_FILTER_SQL . "
          ORDER BY l.finished_at DESC, l.updated_at DESC
          LIMIT 1",
        [$userId, ...type_filter_params($type)]
    );
    if (!$last) return null;

    if ($last['type'] === 'anime') {
        $cards = get_details(['type' => 'anime', 'id' => (int) $last['anilist_id']])['recommendations'];
    } else {
        $data = tmdb_get("/{$last['type']}/{$last['tmdb_id']}/recommendations", ['page' => 1], TTL['recommendations']);
        $cards = tmdb_cards($data['results'] ?? [], $last['type']);
    }
    return [$last['title'], $cards];
}

// ---- discovery rows ----

/** Hero for a details array (TMDB or AniList). */
function hero_from_details(array $d): array
{
    return [
        'type' => $d['type'],
        'id' => $d['type'] === 'anime' ? $d['anilist_id'] : $d['tmdb_id'],
        'title' => $d['title'],
        'overview' => $d['overview'],
        'year' => $d['year'],
        'rating' => $d['rating'],
        'genres' => $d['genres'],
        'runtime' => $d['runtime'],
        'backdrop' => $d['type'] === 'anime' ? $d['backdrop'] : tmdb_img($d['backdrop_path'], 'w1280'),
        'poster' => $d['poster'],
        'trailer_youtube' => $d['trailer_youtube'],
    ];
}

const HERO_SLIDES = 6;

/**
 * TMDB discover for the Asian tab: live action only (no animation, documentaries,
 * news, reality, soaps or talk shows). $langs defaults to every ASIAN_LANGUAGES code (OR-ed with |).
 */
function asian_discover(string $kind, array $params = [], ?array $langs = null, int $ttl = TTL['popular']): array
{
    // Series: scripted (4) and miniseries (2) only, so no talk, reality, news or sports
    if ($kind === 'tv') $params += ['with_type' => '2|4', 'with_genres' => STORY_TV_GENRES];
    $params += [
        'with_original_language' => implode('|', $langs ?? ASIAN_LANGUAGES),
        'without_genres' => $kind === 'tv' ? '16|99|10763|10764|10766|10767' : '16|99',
        'vote_count.gte' => 15, // drops obscure entries that crowd the popularity sort
        'sort_by' => 'popularity.desc',
        'include_adult' => 'false',
        'page' => 1,
    ];
    return drop_obscure(tmdb_get("/discover/$kind", $params, $ttl)['results'] ?? []);
}

/**
 * Without a vote minimum, discover fills up with untranslated micro-dramas and
 * placeholders. Keep a result only if it has a poster and either an English
 * overview or at least one vote.
 */
function drop_obscure(array $results): array
{
    return array_values(array_filter($results, fn ($r) => !empty($r['poster_path'])
        && (trim((string) ($r['overview'] ?? '')) !== '' || ($r['vote_count'] ?? 0) > 0)));
}

/**
 * The hero slider: the first trending titles with a backdrop, with trailer keys.
 * Home ('all'): TMDB trending of all types; Movies/TV: that type; Anime: AniList
 * trending. Cached 6 h, so the detail lookups only happen a few times a day.
 */
function home_heroes(?string $type = null): array
{
    return cached('home:heroes:' . ($type ?? 'all'), TTL['hero'], function () use ($type) {
        $out = [];
        $take = function (string $t, int $id) use (&$out) {
            try {
                $out[] = hero_from_details(get_details(['type' => $t, 'id' => $id]));
            } catch (Throwable $e) {
                error_log("[home] hero $t/$id: " . $e->getMessage()); // skip that slide
            }
        };
        if ($type === 'asian') {
            // Popular now: shows with an episode in the last month, then movies to fill up
            $recent = ['air_date.gte' => gmdate('Y-m-d', time() - 30 * 86400), 'air_date.lte' => gmdate('Y-m-d'), 'vote_count.gte' => 20];
            $pool = [];
            foreach (asian_discover('tv', $recent, null, TTL['trending']) as $r) $pool[] = ['tv', $r];
            foreach (asian_discover('movie', ['vote_count.gte' => 50], null, TTL['trending']) as $r) $pool[] = ['movie', $r];
            foreach ($pool as [$t, $r]) {
                if (count($out) >= HERO_SLIDES) break;
                if (!empty($r['backdrop_path'])) $take($t, (int) $r['id']);
            }
            return $out;
        }
        if ($type === 'anime') {
            foreach (anilist_list('TRENDING_DESC', TTL['trending'])['Page']['media'] ?? [] as $m) {
                if (count($out) >= HERO_SLIDES) break;
                if (empty($m['bannerImage']) || !empty($m['isAdult'])) continue;
                $take('anime', (int) $m['id']);
            }
            return $out;
        }
        foreach (tmdb_get('/trending/' . ($type ?? 'all') . '/day', [], TTL['trending'])['results'] ?? [] as $r) {
            if (count($out) >= HERO_SLIDES) break;
            $rType = $r['media_type'] ?? $type;
            if (!in_array($rType, ['movie', 'tv'], true) || empty($r['backdrop_path'])) continue;
            $take($rType, (int) $r['id']);
        }
        return $out;
    });
}

function anime_season_cards(int $now): array
{
    $media = anilist_season_popular($now)['Page']['media'] ?? [];
    return array_values(array_filter(array_map('anilist_card', $media)));
}

/** Next 7 days of anime episodes: the 20 most popular, in airing order, one per show. */
function airing_schedule_cards(int $now): array
{
    $seen = [];
    $items = [];
    foreach (anilist_airing_week($now)['Page']['airingSchedules'] ?? [] as $s) {
        $m = $s['media'] ?? null;
        if (!$m || isset($seen[$m['id']])) continue;
        $card = anilist_card($m);
        if (!$card) continue;
        $seen[$m['id']] = true;
        $items[] = $card + ['season' => 0, 'episode' => $s['episode'], 'air_at' => gmdate('c', $s['airingAt']),
            'is_new' => false, 'popularity' => $m['popularity'] ?? 0];
    }
    usort($items, fn ($a, $b) => $b['popularity'] <=> $a['popularity']);
    $items = array_slice($items, 0, 20);
    usort($items, fn ($a, $b) => strcmp($a['air_at'], $b['air_at']));
    return array_map(function ($i) { unset($i['popularity']); return $i; }, $items);
}

// ---- assembly ----

/** Your library status per title, keyed "type:id" (the id the cards use). */
function library_statuses(int $userId): array
{
    $map = [];
    foreach (q_all('SELECT m.type, m.tmdb_id, m.anilist_id, l.status
                      FROM library l JOIN media m ON m.id = l.media_id WHERE l.user_id = ?', [$userId]) as $r) {
        $map[$r['type'] . ':' . ($r['type'] === 'anime' ? $r['anilist_id'] : $r['tmdb_id'])] = $r['status'];
    }
    return $map;
}

/** The same cards with `status` added; posters show a check for completed titles. */
function with_status(int $userId, array $items, ?array $map = null): array
{
    $map ??= library_statuses($userId);
    return array_map(fn ($i) => is_array($i) && isset($i['type'], $i['id']) ? $i + ['status' => $map[$i['type'] . ':' . $i['id']] ?? null] : $i, $items);
}

/** Adds `status` to a title's recommendation and relation cards. */
function details_with_status(int $userId, array $d): array
{
    $map = library_statuses($userId);
    foreach (['recommendations', 'relations'] as $k) {
        if (!empty($d[$k]) && is_array($d[$k])) $d[$k] = with_status($userId, $d[$k], $map);
    }
    return $d;
}

/** Adds `status` (your library status) to every card. */
function annotate_status(int $userId, array &$heroes, array &$rows): void
{
    $map = library_statuses($userId);
    $status = fn (array $i) => $map[$i['type'] . ':' . $i['id']] ?? null;
    foreach ($heroes as &$h) $h['status'] = $status($h);
    unset($h);
    foreach ($rows as &$row) {
        foreach ($row['items'] as &$item) $item['status'] = $status($item);
    }
}

function anilist_cards(array $data): array
{
    return array_values(array_filter(array_map('anilist_card', $data['Page']['media'] ?? [])));
}

/**
 * Every homescreen row for one user, in display order. $type limits the page
 * to one tab: 'movie', 'tv' or 'anime' (null is the mixed home page).
 */
function build_home(int $userId, ?string $type = null): array
{
    $now = time();
    $rows = [];
    $errors = [];

    $add = function (string $id, string $title, callable $items, string $kind = 'poster') use (&$rows, &$errors) {
        try {
            $list = $items();
            if ($list) $rows[] = ['id' => $id, 'title' => $title, 'kind' => $kind, 'items' => array_values($list)];
        } catch (Throwable $e) {
            error_log("[home] row $id: " . $e->getMessage());
            $errors[] = $id;
        }
    };
    $addBecause = function () use ($userId, $type, $add, &$errors) {
        try {
            $because = because_you_watched($userId, $type);
        } catch (Throwable $e) {
            error_log('[home] because: ' . $e->getMessage());
            $errors[] = 'because';
            return;
        }
        if ($because && $because[1]) $add('because', "Because you watched {$because[0]}", fn () => $because[1]);
    };

    $heroes = [];
    try {
        $heroes = home_heroes($type);
    } catch (Throwable $e) {
        error_log('[home] hero: ' . $e->getMessage());
        $errors[] = 'hero';
    }

    // Personal rows (filtered to the tab's type)
    $add('continue', 'Continue watching', fn () => continue_watching($userId, $type), 'continue');
    if ($type !== 'movie') {
        $add('up_next', 'Up next', fn () => up_next($userId, $type), 'episode');
        // An episode that is both new and your next one shows once: in Up next, marked New.
        $add('new_episodes', 'New episodes for you', function () use ($userId, $now, $type, &$rows) {
            $new = new_episodes($userId, $now, $type);
            foreach ($rows as &$row) {
                if ($row['id'] !== 'up_next') continue;
                foreach ($row['items'] as &$i) {
                    foreach ($new as $n => $e) {
                        if ($e['is_new'] && [$e['type'], (int) $e['id'], (int) $e['season'], (int) $e['episode']]
                            === [$i['type'], (int) $i['id'], $i['season'], $i['episode']]) {
                            $i['is_new'] = true;
                            unset($new[$n]);
                        }
                    }
                }
                unset($i);
            }
            unset($row);
            return $new;
        }, 'episode');
    }
    // "Watching" and "Your watchlist" share one spot on the page, as tabs (same group).
    // Watching leaves out what Continue watching already shows.
    $add('watching', 'Watching', function () use ($userId, $type, &$rows) {
        $inContinue = [];
        foreach ($rows as $row) {
            if ($row['id'] === 'continue') foreach ($row['items'] as $i) $inContinue[$i['type'] . ':' . $i['id']] = true;
        }
        return array_filter(library_cards($userId, 'watching', $type), fn ($i) => !isset($inContinue[$i['type'] . ':' . $i['id']]));
    });
    $add('watchlist', 'Your watchlist', fn () => library_cards($userId, 'plan_to_watch', $type));
    foreach ($rows as &$row) if (in_array($row['id'], ['watching', 'watchlist'], true)) $row['group'] = 'library';
    unset($row);

    $trending = fn (string $t) => tmdb_cards(tmdb_get("/trending/$t/day", [], TTL['trending'])['results'] ?? [], $t);
    $popular = fn (string $t) => tmdb_cards(tmdb_get("/$t/popular", ['page' => 1], TTL['popular'])['results'] ?? [], $t);
    $topRated = fn (string $t) => tmdb_cards(tmdb_get("/$t/top_rated", ['page' => 1], TTL['top_rated'])['results'] ?? [], $t);
    $nowPlaying = fn () => tmdb_cards(tmdb_regional_list('now_playing', TTL['now_playing'])['results'] ?? [], 'movie');
    $upcoming = fn () => tmdb_cards(tmdb_regional_list('upcoming', TTL['upcoming'])['results'] ?? [], 'movie');
    $onTheAir = fn () => tmdb_cards(tmdb_get('/tv/on_the_air', ['page' => 1], TTL['on_the_air'])['results'] ?? [], 'tv');

    switch ($type) {
        case 'movie':
            $add('trending', 'Trending movies today', fn () => $trending('movie'));
            $add('tbl', 'Playing at TBL Cinemas', fn () => tbl_cards());
            $add('now_playing', 'In cinemas now', $nowPlaying);
            $add('upcoming', 'Coming soon', $upcoming);
            $add('popular', 'Popular movies', fn () => $popular('movie'));
            $addBecause();
            $add('top_rated', 'Top rated movies', fn () => $topRated('movie'));
            break;

        case 'tv':
            $add('trending', 'Trending series today', fn () => $trending('tv'));
            $add('on_the_air', 'Airing this week', $onTheAir);
            $add('popular', 'Popular series', fn () => $popular('tv'));
            $addBecause();
            $add('top_rated', 'Top rated series', fn () => $topRated('tv'));
            break;

        case 'anime':
            $add('anime_season', 'This season', fn () => anime_season_cards($now));
            $add('anime_airing', 'Airing this week', fn () => airing_schedule_cards($now), 'episode');
            $add('trending', 'Trending anime', fn () => anilist_cards(anilist_list('TRENDING_DESC', TTL['trending'])));
            $addBecause();
            $add('popular', 'Most popular anime', fn () => anilist_cards(anilist_list('POPULARITY_DESC', TTL['popular'])));
            $add('top_rated', 'Top rated anime', fn () => anilist_cards(anilist_list('SCORE_DESC', TTL['top_rated'])));
            break;

        case 'asian':
            $today = gmdate('Y-m-d');
            // New titles have few or no TMDB votes yet, so these rows drop the vote minimum
            $add('asian_latest', 'Latest episodes', fn () => tmdb_cards(asian_discover('tv',
                ['air_date.gte' => gmdate('Y-m-d', $now - 7 * 86400), 'air_date.lte' => $today, 'vote_count.gte' => 0],
                null, TTL['on_the_air']), 'tv'));
            $add('asian_new', 'New dramas', fn () => tmdb_cards(asian_discover('tv',
                ['first_air_date.gte' => gmdate('Y-m-d', $now - 60 * 86400), 'first_air_date.lte' => $today, 'vote_count.gte' => 0],
                null, TTL['trending']), 'tv'));
            $add('kdrama', 'Popular K-dramas', fn () => tmdb_cards(asian_discover('tv', [], ['ko']), 'tv'));
            $add('cdrama', 'Popular C-dramas', fn () => tmdb_cards(asian_discover('tv', [], ['zh', 'cn']), 'tv'));
            $addBecause();
            $add('asian_new_movies', 'New Asian movies', fn () => tmdb_cards(asian_discover('movie',
                ['primary_release_date.gte' => gmdate('Y-m-d', $now - 90 * 86400), 'primary_release_date.lte' => $today, 'vote_count.gte' => 0],
                null, TTL['trending']), 'movie'));
            $add('jdrama', 'Japanese dramas', fn () => tmdb_cards(asian_discover('tv', [], ['ja']), 'tv'));
            $add('thai', 'Thai dramas', fn () => tmdb_cards(asian_discover('tv', [], ['th']), 'tv'));
            $add('asian_movies', 'Popular Asian movies', fn () => tmdb_cards(asian_discover('movie', ['primary_release_date.lte' => $today, 'vote_count.gte' => 50]), 'movie'));
            $add('asian_top', 'Top rated Asian dramas', fn () => tmdb_cards(asian_discover('tv',
                ['sort_by' => 'vote_average.desc', 'vote_count.gte' => 300], null, TTL['top_rated']), 'tv'));
            $add('asian_top_movies', 'Top rated Asian movies', fn () => tmdb_cards(asian_discover('movie',
                ['sort_by' => 'vote_average.desc', 'vote_count.gte' => 500], null, TTL['top_rated']), 'movie'));
            break;

        default:
            $add('trending', 'Trending today', fn () => $trending('all'));
            $add('tbl', 'Playing at TBL Cinemas', fn () => tbl_cards());
            $add('now_playing', 'In cinemas now', $nowPlaying);
            $add('upcoming', 'Coming soon', $upcoming);
            $add('on_the_air', 'Airing this week', $onTheAir);
            $add('anime_season', 'Anime this season', fn () => anime_season_cards($now));
            $add('anime_airing', 'Anime airing this week', fn () => airing_schedule_cards($now), 'episode');
            $addBecause();
            $add('top_movies', 'Top rated movies', fn () => $topRated('movie'));
            $add('top_tv', 'Top rated TV', fn () => $topRated('tv'));
    }

    annotate_status($userId, $heroes, $rows);
    return ['heroes' => $heroes, 'rows' => $rows, 'errors' => $errors];
}
