<?php
declare(strict_types=1);

/** @var Router $router */

// GET /api/search?q= — combined TMDB + AniList search
$router->get('/search', function (array $params, array $user) {
    $q = is_string($_GET['q'] ?? null) ? str_cut(trim($_GET['q']), 100) : '';
    if (strlen($q) < 2) json_response(['query' => $q, 'results' => [], 'errors' => []]);

    $errors = [];
    $tmdb = [];
    try {
        foreach (tmdb_search_multi($q)['results'] ?? [] as $r) {
            if (in_array($r['media_type'] ?? '', ['movie', 'tv'], true)) $tmdb[] = from_tmdb_result($r);
        }
    } catch (Throwable $e) {
        error_log('[search] tmdb: ' . $e->getMessage());
        $errors[] = ['source' => 'tmdb', 'message' => $e instanceof HttpError ? $e->getMessage() : 'TMDB search failed'];
    }

    $anime = [];
    try {
        $anime = array_map('from_anilist_result', anilist_search($q)['Page']['media'] ?? []);
    } catch (Throwable $e) {
        error_log('[search] anilist: ' . $e->getMessage());
        $errors[] = ['source' => 'anilist', 'message' => 'AniList search failed'];
    }

    if (count($errors) === 2) throw new HttpError(502, 'Search is unavailable right now');

    // Alternate the two ranked lists so both sources stay near the top.
    $results = [];
    for ($i = 0, $n = max(count($tmdb), count($anime)); $i < $n; $i++) {
        if (isset($tmdb[$i])) $results[] = $tmdb[$i];
        if (isset($anime[$i])) $results[] = $anime[$i];
    }
    json_response(['query' => $q, 'results' => with_status($user['id'], $results), 'errors' => $errors]);
});
