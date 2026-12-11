<?php
declare(strict_types=1);

// AniList GraphQL (public queries need no key).

const ANILIST_ENDPOINT = 'https://graphql.anilist.co';

function anilist_query(string $name, string $query, array $variables, int $ttl): array
{
    return cached('anilist:' . $name . ':' . json_encode($variables, JSON_UNESCAPED_UNICODE), $ttl,
        function () use ($query, $variables) {
            [$status, $body] = http_request('anilist', 'POST', ANILIST_ENDPOINT, [
                'Content-Type: application/json',
                'Accept: application/json',
            ], json_encode(['query' => $query, 'variables' => $variables]));
            $data = json_decode($body, true);
            if ($status !== 200 || !is_array($data) || !empty($data['errors'])) {
                $err = $data['errors'][0] ?? [];
                throw new UpstreamError('anilist', (int) ($err['status'] ?? $status), $err['message'] ?? '');
            }
            return $data['data'];
        });
}

const ANILIST_SEARCH = <<<'GQL'
query ($search: String, $page: Int) {
  Page(page: $page, perPage: 20) {
    pageInfo { hasNextPage }
    media(search: $search, type: ANIME, isAdult: false, sort: SEARCH_MATCH) {
      id
      title { userPreferred english romaji native }
      synonyms
      format
      seasonYear
      startDate { year }
      episodes
      averageScore
      coverImage { large }
    }
  }
}
GQL;

const ANILIST_DETAILS = <<<'GQL'
query ($id: Int) {
  Media(id: $id, type: ANIME) {
    id
    idMal
    isAdult
    title { userPreferred english romaji native }
    description(asHtml: false)
    format
    status
    episodes
    duration
    season
    seasonYear
    startDate { year month day }
    coverImage { extraLarge large }
    bannerImage
    genres
    averageScore
    studios(isMain: true) { nodes { name } }
    trailer { id site }
    nextAiringEpisode { episode airingAt }
    externalLinks { site url type }
    characters(perPage: 12, sort: [ROLE, RELEVANCE]) {
      edges { role node { name { full } image { medium } } }
    }
    streamingEpisodes { title thumbnail }
    relations {
      edges {
        relationType
        node {
          id type format status seasonYear
          title { userPreferred english romaji }
          coverImage { large }
        }
      }
    }
    recommendations(perPage: 12, sort: RATING_DESC) {
      nodes {
        mediaRecommendation {
          id type format seasonYear
          title { userPreferred english romaji }
          coverImage { large }
        }
      }
    }
  }
}
GQL;

function anilist_search(string $q, int $page = 1): array
{
    return anilist_query('search.v3', ANILIST_SEARCH, ['search' => $q, 'page' => $page], TTL['search']);
}

function anilist_anime(int $id): array
{
    return anilist_query('media.v3', ANILIST_DETAILS, ['id' => $id], TTL['anime_details']);
}

// ---- Homescreen queries ----

const ANILIST_MEDIA_CARD = 'id type format seasonYear startDate { year } averageScore popularity isAdult episodes
      title { userPreferred english romaji } coverImage { large } bannerImage';

const ANILIST_SEASON = <<<GQL
query (\$season: MediaSeason, \$seasonYear: Int) {
  Page(page: 1, perPage: 24) {
    media(season: \$season, seasonYear: \$seasonYear, type: ANIME, isAdult: false, sort: POPULARITY_DESC) {
      ANILIST_MEDIA_CARD_PLACEHOLDER
    }
  }
}
GQL;

const ANILIST_AIRING = <<<GQL
query (\$from: Int, \$to: Int) {
  Page(page: 1, perPage: 50) {
    airingSchedules(airingAt_greater: \$from, airingAt_lesser: \$to, sort: TIME) {
      episode
      airingAt
      media { ANILIST_MEDIA_CARD_PLACEHOLDER }
    }
  }
}
GQL;

const ANILIST_AIRING_INFO = <<<'GQL'
query ($id: Int) {
  Media(id: $id, type: ANIME) {
    id status episodes
    nextAiringEpisode { episode airingAt timeUntilAiring }
  }
}
GQL;

function anilist_gql(string $template): string
{
    return str_replace('ANILIST_MEDIA_CARD_PLACEHOLDER', ANILIST_MEDIA_CARD, $template);
}

/** AniList season for a date: WINTER Jan-Mar, SPRING Apr-Jun, SUMMER Jul-Sep, FALL Oct-Dec. */
function anilist_current_season(int $time): array
{
    $month = (int) gmdate('n', $time);
    $season = ['WINTER', 'SPRING', 'SUMMER', 'FALL'][intdiv($month - 1, 3)];
    return ['season' => $season, 'seasonYear' => (int) gmdate('Y', $time)];
}

function anilist_season_popular(int $time): array
{
    return anilist_query('season', anilist_gql(ANILIST_SEASON), anilist_current_season($time), TTL['anime_season']);
}

/** Episodes airing in the next 7 days; the window starts on the hour so the cache key holds for an hour. */
function anilist_airing_week(int $time): array
{
    $from = intdiv($time, 3600) * 3600;
    return anilist_query('airing', anilist_gql(ANILIST_AIRING), ['from' => $from, 'to' => $from + 7 * 86400], TTL['airing_schedule']);
}

function anilist_airing_info(int $id): array
{
    return anilist_query('airinginfo', ANILIST_AIRING_INFO, ['id' => $id], TTL['new_episodes']);
}

const ANILIST_EPISODE_AIRED = <<<'GQL'
query ($id: Int, $episode: Int) {
  AiringSchedule(mediaId: $id, episode: $episode) { episode airingAt }
}
GQL;

/** Unix time an anime episode aired (or airs), or null if AniList has no schedule for it. */
function anilist_episode_airing_at(int $id, int $episode): ?int
{
    try {
        $data = anilist_query('episodeaired', ANILIST_EPISODE_AIRED, ['id' => $id, 'episode' => $episode], TTL['new_episodes']);
    } catch (UpstreamError $e) {
        if ($e->upstreamStatus === 404) return null; // no schedule entry
        throw $e;
    }
    return isset($data['AiringSchedule']['airingAt']) ? (int) $data['AiringSchedule']['airingAt'] : null;
}

const ANILIST_LIST = <<<GQL
query (\$sort: [MediaSort]) {
  Page(page: 1, perPage: 24) {
    media(type: ANIME, isAdult: false, sort: \$sort) {
      ANILIST_MEDIA_CARD_PLACEHOLDER
    }
  }
}
GQL;

/** A ranked anime list: TRENDING_DESC, POPULARITY_DESC, SCORE_DESC… */
function anilist_list(string $sort, int $ttl): array
{
    return anilist_query('list', anilist_gql(ANILIST_LIST), ['sort' => [$sort]], $ttl);
}

const ANILIST_RELATIONS = <<<'GQL'
query ($id: Int) {
  Media(id: $id, type: ANIME) {
    id format seasonYear episodes
    title { userPreferred english romaji }
    coverImage { large }
    relations { edges { relationType node { id type format } } }
  }
}
GQL;

/** TV-style formats that count as a "season" in a franchise. */
const SEASON_FORMATS = ['TV', 'TV_SHORT', 'ONA'];

/**
 * The seasons of a franchise in order: follows PREQUEL links back and SEQUEL
 * links forward from one entry, keeping TV/ONA entries. Movies, OVAs and
 * specials are hopped over so the chain doesn't break at them. Bounded so a
 * huge franchise can't run away with AniList's rate limit; cached for a day.
 */
function anime_seasons(int $id): array
{
    return cached('anime:seasons:' . $id, 24 * 3600, function () use ($id) {
        $budget = 14;
        $fetch = function (int $mid) use (&$budget): ?array {
            if ($budget-- <= 0) return null;
            return anilist_query('relations', ANILIST_RELATIONS, ['id' => $mid], 24 * 3600)['Media'] ?? null;
        };
        $link = function (array $m, string $rel): ?int {
            foreach ($m['relations']['edges'] ?? [] as $e) {
                if ($e['relationType'] === $rel && ($e['node']['type'] ?? '') === 'ANIME') return (int) $e['node']['id'];
            }
            return null;
        };

        $start = $fetch($id);
        if (!$start) return [];
        $seen = [$id => $start];
        $before = [];
        for ($m = $start; ($p = $link($m, 'PREQUEL')) && !isset($seen[$p]) && ($m = $fetch($p)); ) {
            $seen[$p] = $m;
            array_unshift($before, $m);
        }
        $after = [];
        for ($m = $start; ($n = $link($m, 'SEQUEL')) && !isset($seen[$n]) && ($m = $fetch($n)); ) {
            $seen[$n] = $m;
            $after[] = $m;
        }

        $out = [];
        foreach ([...$before, $start, ...$after] as $m) {
            if ((int) $m['id'] !== $id && !in_array($m['format'] ?? '', SEASON_FORMATS, true)) continue;
            $out[] = [
                'id' => (int) $m['id'],
                'title' => anime_title($m['title'] ?? null),
                'year' => $m['seasonYear'] ?? null,
                'format' => $m['format'] ?? null,
                'episodes' => $m['episodes'] ?? null,
                'poster' => $m['coverImage']['large'] ?? null,
            ];
        }
        return $out;
    });
}

/**
 * Per-episode titles, overviews and stills from ani.zip (TheTVDB data mapped to
 * AniList ids; no key needed). AniList itself only has these when its streaming
 * list happens to fit. Returns [episodeNumber => [title, overview, thumb,
 * air_date, runtime]]; specials (S1, S2…) are left out. Cached for a day.
 */
function anizip_episodes(int $anilistId): array
{
    return cached('anizip:' . $anilistId, 24 * 3600, function () use ($anilistId) {
        [$status, $body] = http_request('anizip', 'GET',
            'https://api.ani.zip/mappings?anilist_id=' . $anilistId, ['Accept: application/json']);
        if ($status === 404) return [];
        $data = json_decode($body, true);
        if ($status !== 200 || !is_array($data)) throw new UpstreamError('anizip', $status, 'bad response');
        $out = [];
        foreach ($data['episodes'] ?? [] as $key => $e) {
            if (!ctype_digit((string) $key) || !is_array($e)) continue;
            $t = $e['title'] ?? [];
            $title = is_array($t) ? ($t['en'] ?? $t['x-jat'] ?? null) : null;
            $out[(int) $key] = [
                'title' => $title ? str_cut(trim($title), 200) : null,
                'overview' => str_cut(trim((string) ($e['overview'] ?? $e['summary'] ?? '')), 1000) ?: null,
                'thumb' => (isset($e['image']) && str_starts_with((string) $e['image'], 'https://')) ? $e['image'] : null,
                'air_date' => $e['airDate'] ?? $e['airdate'] ?? null,
                'runtime' => isset($e['runtime']) ? (int) $e['runtime'] : null,
            ];
        }
        return $out;
    });
}

/** AniSkip's skip types, as Watchtower's skip kinds. */
const ANISKIP_KINDS = ['op' => 'intro', 'mixed-op' => 'intro', 'recap' => 'recap', 'ed' => 'outro', 'mixed-ed' => 'outro'];

/**
 * Community intro/recap/outro times for one anime episode from AniSkip
 * (api.aniskip.com, keyed by MyAnimeList id; no key needed). Returns
 * [{ kind: 'intro'|'recap'|'outro', start, end }] in whole seconds, one per kind;
 * [] when AniSkip has none or can't be reached. Cached a week (a day when empty).
 */
function aniskip_times(?int $malId, int $episode): array
{
    if (!$malId || $episode < 1) return [];
    $key = "aniskip:$malId:$episode";
    try {
        $hit = q_one('SELECT body FROM api_cache WHERE cache_key = ? AND expires_at > NOW()', [$key]);
        if ($hit) return json_decode($hit['body'], true) ?: [];
        $types = implode('&', array_map(fn ($t) => 'types[]=' . $t, array_keys(ANISKIP_KINDS)));
        [$status, $body] = http_request('aniskip', 'GET',
            "https://api.aniskip.com/v2/skip-times/$malId/$episode?$types&episodeLength=0", ['Accept: application/json']);
        $data = json_decode($body, true);
        // 404 means "no times for this episode yet"
        if ($status !== 200 && $status !== 404) throw new UpstreamError('aniskip', $status);
        $out = [];
        foreach (($status === 200 && is_array($data)) ? ($data['results'] ?? []) : [] as $r) {
            $kind = ANISKIP_KINDS[$r['skipType'] ?? ''] ?? null;
            $start = (int) floor((float) ($r['interval']['startTime'] ?? -1));
            $end = (int) floor((float) ($r['interval']['endTime'] ?? -1));
            if (!$kind || isset($out[$kind]) || $start < 0 || $end <= $start + 5) continue;
            $out[$kind] = ['kind' => $kind, 'start' => $start, 'end' => $end];
        }
        $out = array_values($out);
        q('INSERT INTO api_cache (cache_key, body, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))
           ON DUPLICATE KEY UPDATE body = VALUES(body), expires_at = VALUES(expires_at)',
          [$key, json_encode($out), $out ? TTL['aniskip'] : TTL['aniskip_none']]);
        return $out;
    } catch (Throwable $e) {
        error_log("[aniskip] $malId/$episode: " . $e->getMessage());
        return [];
    }
}
