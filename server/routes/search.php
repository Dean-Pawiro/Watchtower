<?php
declare(strict_types=1);

/** @var Router $router */

function search_title_key(?string $s): string
{
    return $s ? preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($s)) : '';
}

/**
 * A TMDB result that is the same anime as one of the AniList results: animation,
 * and its title or original title equals an AniList title (English, romaji,
 * native or an alternative name). Live-action adaptations aren't animation, so they stay.
 */
function tmdb_is_anilist_duplicate(array $r, array $anime): bool
{
    if (!$anime || !in_array(16, $r['genre_ids'] ?? [], true)) return false;
    $keys = array_filter([
        search_title_key($r['name'] ?? $r['title'] ?? null),
        search_title_key($r['original_name'] ?? $r['original_title'] ?? null),
    ]);
    foreach ($anime as $a) {
        $titles = [$a['title']['english'] ?? null, $a['title']['romaji'] ?? null, $a['title']['native'] ?? null,
            $a['title']['userPreferred'] ?? null, ...($a['synonyms'] ?? [])];
        foreach ($titles as $t) {
            if (($k = search_title_key($t)) !== '' && in_array($k, $keys, true)) return true;
        }
    }
    return false;
}

// GET /api/search?q= — combined TMDB + AniList search
$router->get('/search', function (array $params, array $user) {
    $q = is_string($_GET['q'] ?? null) ? str_cut(trim($_GET['q']), 100) : '';
    if (strlen($q) < 2) json_response(['query' => $q, 'results' => [], 'errors' => []]);

    $errors = [];
    $tmdbRaw = [];
    try {
        foreach (tmdb_search_multi($q)['results'] ?? [] as $r) {
            if (in_array($r['media_type'] ?? '', ['movie', 'tv'], true)) $tmdbRaw[] = $r;
        }
    } catch (Throwable $e) {
        error_log('[search] tmdb: ' . $e->getMessage());
        $errors[] = ['source' => 'tmdb', 'message' => $e instanceof HttpError ? $e->getMessage() : 'TMDB search failed'];
    }

    $animeRaw = [];
    try {
        $animeRaw = anilist_search($q)['Page']['media'] ?? [];
    } catch (Throwable $e) {
        error_log('[search] anilist: ' . $e->getMessage());
        $errors[] = ['source' => 'anilist', 'message' => 'AniList search failed'];
    }

    if (count($errors) === 2) throw new HttpError(502, 'Search is unavailable right now');

    // An anime is often on both TMDB (as a series or film) and AniList: keep only the
    // AniList one (anime players, episode numbering and AniList sync use it).
    $tmdb = array_map('from_tmdb_result', array_values(array_filter($tmdbRaw, fn ($r) => !tmdb_is_anilist_duplicate($r, $animeRaw))));
    $anime = array_map('from_anilist_result', $animeRaw);

    // Alternate the two ranked lists so both sources stay near the top.
    $results = [];
    for ($i = 0, $n = max(count($tmdb), count($anime)); $i < $n; $i++) {
        if (isset($tmdb[$i])) $results[] = $tmdb[$i];
        if (isset($anime[$i])) $results[] = $anime[$i];
    }
    json_response(['query' => $q, 'results' => with_status($user['id'], $results), 'errors' => $errors]);
});
