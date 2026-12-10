<?php
declare(strict_types=1);

// Filtered, paged browsing: the Asian tab's Browse/Vivamax pages and Search's
// "Advanced filters". Movies and series come from TMDB discover, anime from AniList.

/**
 * Language choices -> TMDB original languages. 'all' means every Asian language
 * on the Asian pages and no language filter at all on the advanced search.
 */
const BROWSE_LANGS = [
    'all' => ASIAN_LANGUAGES,
    'ko' => ['ko'],
    'zh' => ['zh', 'cn'],
    'ja' => ['ja'],
    'th' => ['th'],
    'tl' => ['tl'],
    'sea' => ['id', 'vi', 'ms'],
    'en' => ['en'],
    'es' => ['es'],
    'fr' => ['fr'],
    'de' => ['de'],
    'it' => ['it'],
    'pt' => ['pt'],
    'hi' => ['hi', 'ta', 'te', 'ml'],
    'tr' => ['tr'],
    'nl' => ['nl'],
];

/** TMDB companies for the Vivamax page (Vivamax; Vivamax Original Series). */
const VIVAMAX_COMPANIES = ['movie' => '149142', 'tv' => '149142|173083'];

const BROWSE_SORTS = ['popular', 'new', 'rating'];
const ANIME_FORMATS = ['TV', 'TV_SHORT', 'MOVIE', 'SPECIAL', 'OVA', 'ONA'];
const ANIME_SEASONS = ['WINTER', 'SPRING', 'SUMMER', 'FALL'];

/** Validated filters from the query string; throws 400 on anything unexpected. */
function browse_filters(array $q): array
{
    $pick = function (string $key, array $allowed, string $default) use ($q): string {
        $v = (string) ($q[$key] ?? $default);
        if ($v === '') $v = $default;
        if (!in_array($v, $allowed, true)) throw new HttpError(400, "Invalid $key");
        return $v;
    };
    $int = function (string $key, int $min, int $max) use ($q): ?int {
        if (!isset($q[$key]) || $q[$key] === '') return null;
        $v = filter_var($q[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($v === false) throw new HttpError(400, "Invalid $key");
        return $v;
    };

    $kind = $pick('kind', ['tv', 'movie', 'anime'], 'tv');
    // TMDB genres are numeric ids; AniList genres are names ("Slice of Life")
    $genre = null;
    if (isset($q['genre']) && $q['genre'] !== '') {
        $genre = (string) $q['genre'];
        $ok = $kind === 'anime' ? preg_match('/^[A-Za-z][A-Za-z \-]{0,29}$/', $genre) : ctype_digit($genre) && strlen($genre) <= 7;
        if (!$ok) throw new HttpError(400, 'Invalid genre');
    }
    $f = [
        'source' => $pick('source', ['asian', 'vivamax', 'all'], 'asian'),
        'kind' => $kind,
        'lang' => $pick('lang', array_keys(BROWSE_LANGS), 'all'),
        'status' => $pick('status', ['', 'airing', 'ended', 'upcoming'], ''),
        'sort' => $pick('sort', BROWSE_SORTS, 'popular'),
        'format' => $pick('format', ['', ...ANIME_FORMATS], ''),
        'season' => $pick('season', ['', ...ANIME_SEASONS], ''),
        'genre' => $genre,
        'year' => $int('year', 1900, 2100),
        'year_from' => $int('year_from', 1900, 2100),
        'year_to' => $int('year_to', 1900, 2100),
        'min_rating' => $int('min_rating', 1, 9), // out of 10
        'page' => $int('page', 1, 100) ?? 1,
    ];
    if ($f['year']) $f['year_from'] = $f['year_to'] = $f['year'];
    if ($f['year_from'] && $f['year_to'] && $f['year_from'] > $f['year_to']) {
        [$f['year_from'], $f['year_to']] = [$f['year_to'], $f['year_from']];
    }
    return $f;
}

/** One page of results: { items, page, total_pages, total_results }. */
function browse(array $f): array
{
    return $f['kind'] === 'anime' ? browse_anime($f) : browse_tmdb($f);
}

function browse_tmdb(array $f): array
{
    $tv = $f['kind'] === 'tv';
    $today = gmdate('Y-m-d');
    $date = $tv ? 'first_air_date' : 'primary_release_date';
    $p = ['include_adult' => 'false', 'page' => $f['page']];

    if ($f['source'] === 'vivamax') {
        $p['with_companies'] = VIVAMAX_COMPANIES[$f['kind']];
    } elseif ($f['source'] === 'asian') {
        $p['with_original_language'] = implode('|', BROWSE_LANGS[$f['lang']]);
        $p['without_genres'] = $tv ? '16|99|10763|10764|10766|10767' : '16|99';
        if ($tv) {
            $p['with_type'] = '2|4'; // scripted + miniseries
            $p['with_genres'] = STORY_TV_GENRES; // drops variety shows TMDB calls "Scripted"
        }
    } elseif ($f['lang'] !== 'all') {
        $p['with_original_language'] = implode('|', BROWSE_LANGS[$f['lang']]);
    }
    if ($f['genre']) $p['with_genres'] = $f['genre'];
    if ($f['year_from']) $p["$date.gte"] = $f['year_from'] . '-01-01';
    if ($f['year_to']) $p["$date.lte"] = $f['year_to'] . '-12-31';
    if ($f['min_rating']) {
        $p['vote_average.gte'] = $f['min_rating'];
        $p['vote_count.gte'] = 20; // a 10/10 from two votes means nothing
    }
    if ($tv && $f['status'] === 'airing') $p['with_status'] = '0';
    if ($tv && $f['status'] === 'ended') $p['with_status'] = '3|4';
    // TMDB's "Planned" status is full of stale entries; a future first date is reliable
    if ($f['status'] === 'upcoming') $p["$date.gte"] = max($p["$date.gte"] ?? $today, $today);
    if (!$tv && $f['status'] === 'ended') $p["$date.lte"] = min($p["$date.lte"] ?? $today, $today);

    switch ($f['sort']) {
        case 'new':
            $p['sort_by'] = "$date.desc";
            if ($f['status'] !== 'upcoming') $p["$date.lte"] = min($p["$date.lte"] ?? $today, $today);
            break;
        case 'rating':
            $p['sort_by'] = 'vote_average.desc';
            $p['vote_count.gte'] = max($p['vote_count.gte'] ?? 0, $f['source'] === 'vivamax' ? 3 : 50);
            break;
        default:
            $p['sort_by'] = 'popularity.desc';
    }

    $ttl = $f['sort'] === 'new' ? TTL['trending'] : TTL['popular'];
    $data = tmdb_get('/discover/' . $f['kind'], $p, $ttl);
    return [
        'items' => tmdb_cards(drop_obscure($data['results'] ?? []), $f['kind'], 40),
        'page' => (int) ($data['page'] ?? 1),
        'total_pages' => min(100, (int) ($data['total_pages'] ?? 1)),
        'total_results' => (int) ($data['total_results'] ?? 0),
    ];
}

const ANILIST_BROWSE = <<<'GQL'
query ($page: Int, $genre: String, $season: MediaSeason, $format: MediaFormat, $status: MediaStatus,
       $sort: [MediaSort], $minScore: Int, $from: FuzzyDateInt, $to: FuzzyDateInt) {
  Page(page: $page, perPage: 40) {
    pageInfo { total currentPage lastPage }
    media(type: ANIME, isAdult: false, genre: $genre, season: $season, format: $format, status: $status,
          sort: $sort, averageScore_greater: $minScore, startDate_greater: $from, startDate_lesser: $to) {
      id
      title { userPreferred english romaji }
      format
      seasonYear
      startDate { year }
      averageScore
      coverImage { large }
    }
  }
}
GQL;

function browse_anime(array $f): array
{
    $vars = [
        'page' => $f['page'],
        'genre' => $f['genre'],
        'season' => $f['season'] ?: null,
        'format' => $f['format'] ?: null,
        'status' => ['airing' => 'RELEASING', 'ended' => 'FINISHED', 'upcoming' => 'NOT_YET_RELEASED'][$f['status']] ?? null,
        'sort' => [['popular' => 'POPULARITY_DESC', 'new' => 'START_DATE_DESC', 'rating' => 'SCORE_DESC'][$f['sort']]],
        'minScore' => $f['min_rating'] ? $f['min_rating'] * 10 - 1 : null, // "greater than", on a 100 scale
        // FuzzyDateInt is YYYYMMDD; "greater/lesser than", so step one day outside the range
        'from' => $f['year_from'] ? ($f['year_from'] - 1) * 10000 + 1231 : null,
        'to' => $f['year_to'] ? ($f['year_to'] + 1) * 10000 + 101 : null,
    ];
    if ($f['sort'] === 'new' && $f['status'] !== 'upcoming') {
        $tomorrow = (int) gmdate('Ymd', time() + 86400);
        $vars['to'] = $vars['to'] ? min($vars['to'], $tomorrow) : $tomorrow;
    }
    $vars = array_filter($vars, fn ($v) => $v !== null);

    $ttl = $f['sort'] === 'new' ? TTL['trending'] : TTL['popular'];
    $page = anilist_query('browse', ANILIST_BROWSE, $vars, $ttl)['Page'] ?? [];
    return [
        'items' => array_map('from_anilist_result', $page['media'] ?? []),
        'page' => (int) ($page['pageInfo']['currentPage'] ?? 1),
        'total_pages' => min(100, (int) ($page['pageInfo']['lastPage'] ?? 1)),
        'total_results' => (int) ($page['pageInfo']['total'] ?? 0),
        'total_capped' => (int) ($page['pageInfo']['total'] ?? 0) >= 5000, // AniList stops counting at 5000
    ];
}

/** Genre lists for the filters: { tv: [{id,name}], movie: [...], anime: [{id,name}] }. Cached a week. */
function browse_genres(): array
{
    $week = 7 * 86400;
    $anime = anilist_query('genres', 'query { GenreCollection }', [], $week)['GenreCollection'] ?? [];
    return [
        'tv' => tmdb_get('/genre/tv/list', [], $week)['genres'] ?? [],
        'movie' => tmdb_get('/genre/movie/list', [], $week)['genres'] ?? [],
        // Hentai is adult-only; isAdult: false already hides it
        'anime' => array_values(array_map(fn ($g) => ['id' => $g, 'name' => $g], array_filter($anime, fn ($g) => $g !== 'Hentai'))),
    ];
}
