<?php
declare(strict_types=1);

// TMDB API v3, authenticated with the Read Access Token. Server-side only.
// Details, seasons and search fall back to Trakt when TMDB is unreachable
// (src/tmdb_fallback.php).

require_once __DIR__ . '/tmdb_fallback.php';
require_once __DIR__ . '/episode_groups.php';

const TMDB_BASE = 'https://api.themoviedb.org/3';
const TMDB_IMG = 'https://image.tmdb.org/t/p';
const TMDB_DETAIL_APPEND = 'videos,credits,recommendations,watch/providers,external_ids';

function tmdb_img(?string $path, string $size = 'w342'): ?string
{
    if (!$path) return null;
    // full URLs are Trakt images from the fallback
    return str_starts_with($path, 'http') ? $path : TMDB_IMG . "/$size$path";
}

/** GET a TMDB path through api_cache. */
function tmdb_get(string $path, array $params, int $ttl): array
{
    $params = array_filter($params, fn ($v) => $v !== null && $v !== '');
    ksort($params);
    $qs = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    $url = $path . ($qs ? "?$qs" : '');

    return cached("tmdb:$url", $ttl, function () use ($url) {
        $token = config()['tmdb_token'];
        if (!$token) throw new HttpError(503, 'TMDB_READ_TOKEN is not set in .env');
        if (tmdb_marked_down()) throw new UpstreamError('tmdb', 0, 'TMDB failed less than a minute ago');
        try {
            [$status, $body] = http_request('tmdb', 'GET', TMDB_BASE . $url, [
                "Authorization: Bearer $token",
                'Accept: application/json',
            ]);
        } catch (UpstreamError $e) {
            tmdb_mark_down();
            throw $e;
        }
        if ($status >= 500) tmdb_mark_down();
        if ($status !== 200) throw new UpstreamError('tmdb', $status);
        $data = json_decode($body, true);
        if (!is_array($data)) throw new UpstreamError('tmdb', 502, 'TMDB sent invalid JSON');
        return $data;
    });
}

function tmdb_search_multi(string $q): array
{
    return tmdb_search('all', $q, 1);
}

/**
 * One TMDB search page: $type 'all' (movies, series and people mixed), 'movie' or 'tv'.
 * Every result gets media_type. While TMDB is down, Trakt stands in for page 1.
 */
function tmdb_search(string $type, string $q, int $page): array
{
    $path = ['all' => '/search/multi', 'movie' => '/search/movie', 'tv' => '/search/tv'][$type] ?? '/search/multi';
    return with_trakt_fallback(
        function () use ($path, $type, $q, $page) {
            $data = tmdb_get($path, ['query' => $q, 'include_adult' => 'false', 'page' => $page], TTL['search']);
            if ($type !== 'all') foreach ($data['results'] as &$r) $r['media_type'] = $type;
            return $data;
        },
        function () use ($type, $q, $page) {
            $results = $page === 1 ? trakt_search_as_tmdb($q)['results'] : [];
            if ($type !== 'all') $results = array_values(array_filter($results, fn ($r) => $r['media_type'] === $type));
            return ['results' => $results, 'total_pages' => 1];
        },
    );
}

function tmdb_movie(int $id): array
{
    return with_trakt_fallback(
        fn () => tmdb_get("/movie/$id", ['append_to_response' => TMDB_DETAIL_APPEND . ',release_dates'], TTL['movie_details']),
        fn () => trakt_movie_as_tmdb($id),
    );
}

/** Shows with an episode group (episode_groups.php) come back in the group's numbering. */
function tmdb_tv(int $id): array
{
    return episode_group_show(with_trakt_fallback(
        fn () => tmdb_get("/tv/$id", ['append_to_response' => TMDB_DETAIL_APPEND . ',content_ratings'], TTL['tv_details']),
        fn () => trakt_show_as_tmdb($id),
    ));
}

function tmdb_tv_season(int $id, int $season): array
{
    $part = episode_group_season($id, $season);
    if ($part) return $part;
    return with_trakt_fallback(
        fn () => tmdb_get("/tv/$id/season/$season", [], TTL['tv_season']),
        fn () => trakt_season_as_tmdb($id, $season),
    );
}

// ---- Homescreen lists ----

const TMDB_REGIONS = ['SR', 'US']; // TMDB release data for SR is thin; fall back to US

/** A regional movie list (now_playing / upcoming): SR first, then NL, then US. */
function tmdb_regional_list(string $list, int $ttl): array
{
    $last = ['results' => []];
    foreach (TMDB_REGIONS as $region) {
        $data = tmdb_get("/movie/$list", ['region' => $region, 'page' => 1], $ttl);
        $last = $data + ['region' => $region];
        if (count($data['results'] ?? []) >= 6) return $last;
    }
    return $last;
}

/** TV details without appends, for the 3 h "new episodes" check. */
function tmdb_tv_airing(int $id): array
{
    return episode_group_show(with_trakt_fallback(
        fn () => tmdb_get("/tv/$id", [], TTL['new_episodes']),
        fn () => trakt_show_as_tmdb($id),
    ));
}
