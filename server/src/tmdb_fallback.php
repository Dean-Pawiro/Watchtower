<?php
declare(strict_types=1);

// Trakt as a stand-in for TMDB (Dean, 9 Dec 2026). When TMDB can't be reached and
// there is no cached copy (src/cache.php serves expired ones for 14 days), movie
// and series details, seasons, the airing check and search come from Trakt's
// public API instead, reshaped like TMDB's answer so the rest of the code doesn't
// change. Trakt only needs TRAKT_CLIENT_ID (no user login). What Trakt has no
// match for stays empty: cast, recommendations, where to watch.
//
// After a failed TMDB call TMDB is skipped for TMDB_DOWN_SEC, so pages don't wait
// on a dead host for every title.

const TMDB_DOWN_SEC = 60;
const TRAKT_FALLBACK_TTL = 6 * 3600;
const TRAKT_ID_TTL = 30 * 24 * 3600; // TMDB id -> Trakt slug never changes
const TRAKT_IMG = 'https://';         // Trakt image paths come without the scheme

/** TMDB genre (id, name) for a Trakt genre slug; movies and series name some differently. */
const TRAKT_GENRES = [
    'movie' => [
        'action' => [28, 'Action'], 'adventure' => [12, 'Adventure'], 'animation' => [16, 'Animation'], 'anime' => [16, 'Animation'],
        'comedy' => [35, 'Comedy'], 'crime' => [80, 'Crime'], 'documentary' => [99, 'Documentary'], 'drama' => [18, 'Drama'],
        'family' => [10751, 'Family'], 'fantasy' => [14, 'Fantasy'], 'history' => [36, 'History'], 'horror' => [27, 'Horror'],
        'music' => [10402, 'Music'], 'musical' => [10402, 'Music'], 'mystery' => [9648, 'Mystery'], 'romance' => [10749, 'Romance'],
        'science-fiction' => [878, 'Science Fiction'], 'thriller' => [53, 'Thriller'], 'suspense' => [53, 'Thriller'],
        'war' => [10752, 'War'], 'western' => [37, 'Western'],
    ],
    'tv' => [
        'action' => [10759, 'Action & Adventure'], 'adventure' => [10759, 'Action & Adventure'], 'animation' => [16, 'Animation'],
        'anime' => [16, 'Animation'], 'comedy' => [35, 'Comedy'], 'crime' => [80, 'Crime'], 'documentary' => [99, 'Documentary'],
        'drama' => [18, 'Drama'], 'family' => [10751, 'Family'], 'children' => [10762, 'Kids'], 'mystery' => [9648, 'Mystery'],
        'news' => [10763, 'News'], 'reality' => [10764, 'Reality'], 'science-fiction' => [10765, 'Sci-Fi & Fantasy'],
        'fantasy' => [10765, 'Sci-Fi & Fantasy'], 'soap' => [10766, 'Soap'], 'talk-show' => [10767, 'Talk'],
        'war' => [10768, 'War & Politics'], 'western' => [37, 'Western'],
    ],
];

// ---- TMDB up/down ----

function tmdb_marked_down(): bool
{
    return (bool) q_one("SELECT 1 AS ok FROM api_cache WHERE cache_key = 'tmdb:down' AND expires_at > NOW()");
}

function tmdb_mark_down(): void
{
    q("INSERT INTO api_cache (cache_key, body, expires_at) VALUES ('tmdb:down', '1', DATE_ADD(NOW(), INTERVAL ? SECOND))
       ON DUPLICATE KEY UPDATE expires_at = VALUES(expires_at)", [TMDB_DOWN_SEC]);
}

/** TMDB failed in a way another source could cover (network, 429, 5xx), not a 404 or a missing token. */
function tmdb_unreachable(Throwable $e): bool
{
    return $e instanceof UpstreamError && $e->source === 'tmdb'
        && ($e->upstreamStatus === 0 || $e->upstreamStatus === 429 || $e->upstreamStatus >= 500);
}

/**
 * Runs the TMDB call; when TMDB is unreachable, runs the Trakt stand-in instead.
 * If Trakt fails too (or isn't set up), the TMDB error is the one thrown.
 */
function with_trakt_fallback(callable $tmdb, callable $trakt): array
{
    try {
        return $tmdb();
    } catch (Throwable $e) {
        if (!tmdb_unreachable($e) || !oauth_client('trakt')) throw $e;
        try {
            $data = $trakt();
        } catch (Throwable $t) {
            error_log('[trakt-fallback] ' . $t->getMessage());
            throw $e;
        }
        error_log('[trakt-fallback] used: ' . $e->getMessage());
        return $data + ['_fallback' => 'trakt'];
    }
}

// ---- Trakt public API ----

function trakt_public(string $path, int $ttl = TRAKT_FALLBACK_TTL): mixed
{
    return cached("trakt:$path", $ttl, function () use ($path) {
        $client = oauth_client('trakt') ?? throw new HttpError(503, 'TRAKT_CLIENT_ID is not set in .env');
        [$status, $body] = http_request('trakt', 'GET', TRAKT_API . $path, [
            'Accept: application/json',
            'User-Agent: ' . SYNC_USER_AGENT,
            'trakt-api-version: 2',
            'trakt-api-key: ' . $client['id'],
        ]);
        if ($status === 204) return [];
        if ($status !== 200) throw new UpstreamError('trakt', $status);
        $data = json_decode($body, true);
        if (!is_array($data)) throw new UpstreamError('trakt', 502, 'Trakt sent invalid JSON');
        return $data;
    });
}

/** Trakt's slug for a TMDB id ('movie' or 'show'). */
function trakt_slug(string $kind, int $tmdbId): string
{
    foreach (trakt_public("/search/tmdb/$tmdbId?type=$kind", TRAKT_ID_TTL) as $hit) {
        if (($hit['type'] ?? '') === $kind && (int) ($hit[$kind]['ids']['tmdb'] ?? 0) === $tmdbId) {
            return (string) $hit[$kind]['ids']['slug'];
        }
    }
    throw new UpstreamError('trakt', 404, "Trakt has no $kind for TMDB id $tmdbId");
}

function trakt_img(?array $images, string $kind): ?string
{
    $p = $images[$kind][0] ?? null;
    return $p ? (str_starts_with($p, 'http') ? $p : TRAKT_IMG . $p) : null;
}

function trakt_genres(string $type, array $slugs): array
{
    $out = [];
    foreach ($slugs as $g) {
        [$id, $name] = TRAKT_GENRES[$type][$g] ?? [0, ucwords(str_replace('-', ' ', $g))];
        $out[$name] = ['id' => $id, 'name' => $name];
    }
    return array_values($out);
}

/** A Trakt UTC time as a calendar date here (what TMDB's air_date roughly is). */
function trakt_date(?string $iso): ?string
{
    return $iso ? date('Y-m-d', strtotime($iso)) : null;
}

function trakt_trailer(?string $url): array
{
    if ($url && preg_match('~[?&]v=([\w-]{6,})~', $url, $m)) {
        return ['results' => [['site' => 'YouTube', 'type' => 'Trailer', 'key' => $m[1], 'official' => true]]];
    }
    return ['results' => []];
}

/** TMDB's poster/backdrop paths we stored before, if any (TMDB's image host often works while its API doesn't). */
function known_images(string $type, int $tmdbId): array
{
    return q_one('SELECT poster_path, backdrop_path FROM media WHERE type = ? AND tmdb_id = ?', [$type, $tmdbId]) ?? [];
}

function trakt_episode(array $e): array
{
    return [
        'season_number' => (int) ($e['season'] ?? 0),
        'episode_number' => (int) ($e['number'] ?? 0),
        'name' => $e['title'] ?? null,
        'overview' => $e['overview'] ?? '',
        'air_date' => $e['released'] ?? trakt_date($e['first_aired'] ?? null),
        'runtime' => $e['runtime'] ?? null,
        'still_path' => trakt_img($e['images'] ?? null, 'screenshot'),
    ];
}

// ---- stand-ins, shaped like the TMDB call they replace ----

/** Like tmdb_movie(). */
function trakt_movie_as_tmdb(int $tmdbId): array
{
    $slug = trakt_slug('movie', $tmdbId);
    $m = trakt_public("/movies/$slug?extended=full,images");
    $known = known_images('movie', $tmdbId);

    // US releases: digital (4) and theatrical (3) dates, with the rating
    $dates = [];
    $types = ['premiere' => 1, 'limited' => 2, 'theatrical' => 3, 'digital' => 4, 'physical' => 5, 'tv' => 6];
    try {
        foreach (trakt_public("/movies/$slug/releases/us") as $r) {
            $dates[] = ['type' => $types[$r['release_type'] ?? ''] ?? 3, 'release_date' => $r['release_date'] ?? null, 'certification' => $r['certification'] ?? ''];
        }
    } catch (Throwable) {
        // the main details are enough
    }
    if (!$dates && !empty($m['certification'])) $dates[] = ['type' => 3, 'release_date' => $m['released'] ?? null, 'certification' => $m['certification']];

    return [
        'id' => $tmdbId,
        'title' => $m['title'] ?? 'Untitled',
        'original_title' => $m['original_title'] ?? null,
        'original_language' => $m['language'] ?? null,
        'release_date' => $m['released'] ?? '',
        'overview' => $m['overview'] ?? '',
        'tagline' => $m['tagline'] ?? '',
        'genres' => trakt_genres('movie', $m['genres'] ?? []),
        'runtime' => $m['runtime'] ?? null,
        'vote_average' => $m['rating'] ?? null,
        'status' => ucwords((string) ($m['status'] ?? 'released')),
        'poster_path' => $known['poster_path'] ?? trakt_img($m['images'] ?? null, 'poster'),
        'backdrop_path' => $known['backdrop_path'] ?? trakt_img($m['images'] ?? null, 'fanart'),
        'videos' => trakt_trailer($m['trailer'] ?? null),
        'release_dates' => ['results' => $dates ? [['iso_3166_1' => 'US', 'release_dates' => $dates]] : []],
        'credits' => ['cast' => []],
        'recommendations' => ['results' => []],
        'watch/providers' => null,
        'external_ids' => array_filter(['imdb_id' => $m['ids']['imdb'] ?? null]),
    ];
}

/** Like tmdb_tv() (and tmdb_tv_airing(), which needs a subset). */
function trakt_show_as_tmdb(int $tmdbId): array
{
    $slug = trakt_slug('show', $tmdbId);
    $s = trakt_public("/shows/$slug?extended=full,images");
    $known = known_images('tv', $tmdbId);
    $seasons = trakt_public("/shows/$slug/seasons?extended=full,images");
    $next = trakt_public("/shows/$slug/next_episode?extended=full");
    $last = trakt_public("/shows/$slug/last_episode?extended=full");
    $edge = fn (array $e) => $e ? array_intersect_key(trakt_episode($e), array_flip(['season_number', 'episode_number', 'name', 'air_date'])) : null;

    return [
        'id' => $tmdbId,
        'name' => $s['title'] ?? 'Untitled',
        'original_name' => $s['original_title'] ?? null,
        'original_language' => $s['language'] ?? null,
        'first_air_date' => trakt_date($s['first_aired'] ?? null) ?? '',
        'overview' => $s['overview'] ?? '',
        'tagline' => $s['tagline'] ?? '',
        'genres' => trakt_genres('tv', $s['genres'] ?? []),
        'episode_run_time' => !empty($s['runtime']) ? [$s['runtime']] : [],
        'vote_average' => $s['rating'] ?? null,
        'status' => ucwords((string) ($s['status'] ?? '')),
        'poster_path' => $known['poster_path'] ?? trakt_img($s['images'] ?? null, 'poster'),
        'backdrop_path' => $known['backdrop_path'] ?? trakt_img($s['images'] ?? null, 'fanart'),
        'videos' => trakt_trailer($s['trailer'] ?? null),
        'number_of_episodes' => array_sum(array_map(fn ($x) => ($x['number'] ?? 0) > 0 ? (int) ($x['episode_count'] ?? 0) : 0, $seasons)),
        'seasons' => array_map(fn ($x) => [
            'season_number' => (int) $x['number'],
            'name' => $x['title'] ?? ('Season ' . $x['number']),
            'episode_count' => $x['episode_count'] ?? null,
            'air_date' => trakt_date($x['first_aired'] ?? null),
            'poster_path' => trakt_img($x['images'] ?? null, 'poster'),
        ], $seasons),
        'next_episode_to_air' => $edge($next),
        'last_episode_to_air' => $edge($last),
        'content_ratings' => ['results' => !empty($s['certification']) ? [['iso_3166_1' => 'US', 'rating' => $s['certification']]] : []],
        'credits' => ['cast' => []],
        'recommendations' => ['results' => []],
        'watch/providers' => null,
        'external_ids' => array_filter(['imdb_id' => $s['ids']['imdb'] ?? null, 'tvdb_id' => $s['ids']['tvdb'] ?? null]),
    ];
}

/** Like tmdb_tv_season(). */
function trakt_season_as_tmdb(int $tmdbId, int $season): array
{
    $slug = trakt_slug('show', $tmdbId);
    $eps = trakt_public("/shows/$slug/seasons/$season?extended=full,images");
    if (!$eps) throw new UpstreamError('trakt', 404, "Trakt has no season $season");
    return [
        'season_number' => $season,
        'name' => $season === 0 ? 'Specials' : "Season $season",
        'episodes' => array_map('trakt_episode', $eps),
    ];
}

/** Like tmdb_search_multi(): movies and series that Trakt can tie to a TMDB id. */
function trakt_search_as_tmdb(string $q): array
{
    $hits = trakt_public('/search/movie,show?query=' . rawurlencode($q) . '&extended=full,images&limit=20', TTL['search']);
    $results = [];
    foreach ($hits as $h) {
        $kind = $h['type'] ?? '';
        $x = $h[$kind] ?? null;
        $tmdb = (int) ($x['ids']['tmdb'] ?? 0);
        if (!$x || !$tmdb || !in_array($kind, ['movie', 'show'], true)) continue;
        $date = $kind === 'movie' ? ($x['released'] ?? null) : trakt_date($x['first_aired'] ?? null);
        $date ??= !empty($x['year']) ? $x['year'] . '-01-01' : null;
        $results[] = [
            'media_type' => $kind === 'movie' ? 'movie' : 'tv',
            'id' => $tmdb,
            $kind === 'movie' ? 'title' : 'name' => $x['title'] ?? 'Untitled',
            $kind === 'movie' ? 'release_date' : 'first_air_date' => $date,
            'poster_path' => trakt_img($x['images'] ?? null, 'poster'),
            'vote_average' => $x['rating'] ?? null,
        ];
    }
    return ['results' => $results];
}
