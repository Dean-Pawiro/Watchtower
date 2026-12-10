<?php
declare(strict_types=1);

// TBL Cinemas (Paramaribo) schedule (Dean, 9 Dec 2026): the films playing there
// and their showtimes, read from the public "Dagschema" page
// (https://www.tblcinemas.com/films/dagschema: one table, a header row per day,
// then "05:00 PM" + a link to /movie/{code}/{slug} per showing; it covers
// Thursday to Wednesday and is updated on Wednesdays).
// Each film page gives the TMDB poster's file name (/storage/posters/{file}),
// which identifies the TMDB movie exactly; the title (and year) is the fallback.
//
// The schedule is cached TBL_SCHEDULE_TTL; film pages and matches longer. Pages
// only use what's cached plus a few new films per request (TBL_FETCH_PER_REQUEST);
// the sync worker fills in the rest (tbl_warm()).

const TBL_BASE = 'https://www.tblcinemas.com';
const TBL_SCHEDULE_TTL = 3 * 3600;
const TBL_FILM_TTL = 7 * 24 * 3600;
const TBL_MATCH_TTL = 30 * 24 * 3600;
const TBL_FETCH_PER_REQUEST = 3;
const TBL_MONTHS = ['jan' => 1, 'feb' => 2, 'mrt' => 3, 'apr' => 4, 'mei' => 5, 'jun' => 6,
    'jul' => 7, 'aug' => 8, 'sep' => 9, 'okt' => 10, 'nov' => 11, 'dec' => 12];

function tbl_get(string $path): string
{
    [$status, $body] = http_request('tbl', 'GET', TBL_BASE . $path, [
        'Accept: text/html',
        'User-Agent: Mozilla/5.0 (compatible; Watchtower/1.0; personal schedule reader)',
    ]);
    if ($status !== 200) throw new UpstreamError('tbl', $status);
    return $body;
}

function tbl_text(string $html): string
{
    return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
}

/** "do. 10 dec. 2026" -> "2026-12-10" */
function tbl_date(string $s): ?string
{
    if (!preg_match('/(\d{1,2})\s+([a-z]{3})\.?\s+(\d{4})/u', mb_strtolower($s), $m) || !isset(TBL_MONTHS[$m[2]])) return null;
    return sprintf('%04d-%02d-%02d', $m[3], TBL_MONTHS[$m[2]], $m[1]);
}

/** "05:00 PM" -> "17:00" */
function tbl_time(string $s): ?string
{
    if (!preg_match('/(\d{1,2}):(\d{2})\s*([AP]M)?/i', $s, $m)) return null;
    $h = (int) $m[1] % 12;
    if (strtoupper($m[3] ?? '') === 'PM') $h += 12;
    elseif (($m[3] ?? '') === '') $h = (int) $m[1];
    return sprintf('%02d:%s', $h, $m[2]);
}

/**
 * The week's schedule: ['films' => [code => {code, title, path}], 'showings' => [{date, time, code}]].
 */
function tbl_schedule(): array
{
    return cached('tbl:schedule.v1', TBL_SCHEDULE_TTL, function () {
        $html = tbl_get('/films/dagschema');
        // day headers and showings, in page order
        preg_match_all(
            '~colspan="2">\s*([^<]+?)\s*</td>|<td[^>]*>\s*(\d{1,2}:\d{2}\s*[AP]M)\s*</td>\s*<td[^>]*>\s*<a\s+href="https?://www\.tblcinemas\.com(/movie/([A-Za-z0-9]+)/[^"]*)"[^>]*>(.*?)</a>~s',
            $html, $all, PREG_SET_ORDER
        );
        $day = null;
        $films = [];
        $showings = [];
        foreach ($all as $m) {
            if (($m[1] ?? '') !== '') {
                $day = tbl_date($m[1]);
                continue;
            }
            $time = tbl_time($m[2]);
            if (!$day || !$time) continue;
            $code = $m[4];
            $films[$code] ??= ['code' => $code, 'title' => tbl_text($m[5]), 'path' => $m[3]];
            $showings[] = ['date' => $day, 'time' => $time, 'code' => $code];
        }
        if (!$showings) throw new UpstreamError('tbl', 502, 'No showings found on the TBL schedule page');
        return ['films' => $films, 'showings' => $showings];
    });
}

/** Details from a film's own page: title, poster file, runtime, rating, trailer. */
function tbl_film_page(array $film): array
{
    return cached('tbl:film.v1:' . $film['code'], TBL_FILM_TTL, function () use ($film) {
        $html = tbl_get($film['path']);
        $poster = preg_match('~/storage/posters/([A-Za-z0-9_-]+\.(?:jpe?g|png|webp))~i', $html, $m) ? $m[1] : null;
        return [
            'title' => preg_match('~<h1>(.*?)</h1>~s', $html, $t) ? tbl_text($t[1]) : $film['title'],
            'poster_file' => $poster,
            'poster' => $poster ? TBL_BASE . '/storage/posters/' . $poster : null,
            'runtime' => preg_match('~(\d{2,3})\s*min~', $html, $r) ? (int) $r[1] : null,
            'rating' => preg_match('~class="rating">\s*([^<]+?)\s*<~', $html, $c) ? tbl_text($c[1]) : null,
            'trailer' => preg_match('~youtubeid="?([\w-]{6,})~', $html, $y) ? $y[1] : null,
        ];
    });
}

function tbl_norm(string $s): string
{
    return trim(preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($s)));
}

/** The TMDB movie id for a TBL film, or 0 when TMDB has no match. */
function tbl_match(array $film, array $page): int
{
    return (int) cached('tbl:match.v1:' . $film['code'], TBL_MATCH_TTL, function () use ($page) {
        $title = preg_replace('/\s+/', ' ', $page['title']);
        $results = tmdb_get('/search/movie', ['query' => $title, 'include_adult' => 'false', 'page' => 1], TTL['search'])['results'] ?? [];
        // 1. the same poster: exact
        if ($page['poster_file']) {
            foreach ($results as $r) if (($r['poster_path'] ?? '') === '/' . $page['poster_file']) return (int) $r['id'];
        }
        // 2. the same title, released in the last two years or coming soon
        $recent = fn ($r) => ($y = (int) substr($r['release_date'] ?? '', 0, 4)) && $y >= (int) date('Y') - 2;
        foreach ($results as $r) {
            if (tbl_norm($r['title'] ?? '') === tbl_norm($title) && $recent($r)) return (int) $r['id'];
        }
        // 3. the top result if it's recent
        if (isset($results[0]) && $recent($results[0])) return (int) $results[0]['id'];
        return 0;
    });
}

/** Whether a cache row exists for $key (fresh or not), without fetching anything. */
function tbl_is_cached(string $key): bool
{
    return (bool) q_one('SELECT 1 AS ok FROM api_cache WHERE cache_key = ?', [cache_key($key)]);
}

/**
 * Films showing from today on, in order of their next showing:
 * [{code, title, url, tmdb_id (0 when unmatched), page, showings: [{date, time}]}].
 * Films not looked up yet are fetched up to $fetchBudget; the others wait for the next call.
 */
function tbl_now_showing(int $fetchBudget = TBL_FETCH_PER_REQUEST): array
{
    $schedule = tbl_schedule();
    $today = date('Y-m-d');
    $byFilm = [];
    foreach ($schedule['showings'] as $s) {
        if ($s['date'] < $today) continue;
        $byFilm[$s['code']][] = ['date' => $s['date'], 'time' => $s['time']];
    }
    $out = [];
    foreach ($byFilm as $code => $showings) {
        $film = $schedule['films'][$code];
        if (!tbl_is_cached('tbl:match.v1:' . $code)) {
            if ($fetchBudget <= 0) continue;
            $fetchBudget--;
        }
        try {
            $page = tbl_film_page($film);
            $tmdbId = tbl_match($film, $page);
        } catch (Throwable $e) {
            error_log('[tbl] ' . $film['title'] . ': ' . $e->getMessage());
            continue;
        }
        usort($showings, fn ($a, $b) => [$a['date'], $a['time']] <=> [$b['date'], $b['time']]);
        $out[] = [
            'code' => $code,
            'title' => $page['title'],
            'url' => TBL_BASE . $film['path'],
            'tmdb_id' => $tmdbId,
            'page' => $page,
            'showings' => $showings,
        ];
    }
    // one film can be listed under several codes (e.g. language versions): merge by TMDB id
    $merged = [];
    foreach ($out as $f) {
        $key = $f['tmdb_id'] ? 'tmdb:' . $f['tmdb_id'] : 'tbl:' . $f['code'];
        if (!isset($merged[$key])) {
            $merged[$key] = $f;
            continue;
        }
        $all = array_merge($merged[$key]['showings'], $f['showings']);
        usort($all, fn ($a, $b) => [$a['date'], $a['time']] <=> [$b['date'], $b['time']]);
        $merged[$key]['showings'] = array_values(array_unique($all, SORT_REGULAR));
    }
    $out = array_values($merged);
    usort($out, fn ($a, $b) => [$a['showings'][0]['date'], $a['showings'][0]['time']] <=> [$b['showings'][0]['date'], $b['showings'][0]['time']]);
    return $out;
}

/** Showtimes at TBL for one TMDB movie (today on), or null when it isn't playing there. */
function tbl_showings_for(int $tmdbId): ?array
{
    try {
        foreach (tbl_now_showing(0) as $f) {
            if ($f['tmdb_id'] === $tmdbId) return ['url' => $f['url'], 'showings' => $f['showings']];
        }
    } catch (Throwable $e) {
        error_log('[tbl] ' . $e->getMessage());
    }
    return null;
}

/** For the sync worker: looks up every film on the schedule, so pages find them cached. */
function tbl_warm(): int
{
    return count(tbl_now_showing(100));
}
