<?php

declare(strict_types=1);

// TMDB episode groups: shows that Watchtower numbers differently from TMDB's own
// seasons (e.g. a streaming service's "parts"). For a show listed here, details,
// seasons, progress and the episode list all use the group's numbering: group
// number = season, the episode's place in the group = episode. Trakt and the
// players number like TMDB, so the to/from helpers convert at those edges.
// When TMDB can't be reached the group is unknown and the normal numbering is used.

/** TMDB show id => TMDB episode group id. */
const EPISODE_GROUPS = [
    71446 => '5eb730dfca7ec6001f7beb51', // Money Heist: the 5 Netflix parts
];

/**
 * The group for a show, or null when it has none (or TMDB can't be reached):
 * [ season => ['name', 'episodes' => [episode => raw TMDB episode]] ], 1-based, in order.
 */
function episode_group(int $tvId): ?array
{
    static $memo = [];
    $groupId = EPISODE_GROUPS[$tvId] ?? null;
    if (!$groupId) return null;
    if (array_key_exists($tvId, $memo)) return $memo[$tvId];
    try {
        $g = tmdb_get("/tv/episode_group/$groupId", [], TTL['episode_group']);
        $parts = $g['groups'] ?? [];
        usort($parts, fn ($a, $b) => ($a['order'] ?? 0) <=> ($b['order'] ?? 0));
        $out = [];
        foreach ($parts as $p) {
            $eps = $p['episodes'] ?? [];
            if (!$eps) continue;
            usort($eps, fn ($a, $b) => ($a['order'] ?? 0) <=> ($b['order'] ?? 0));
            $out[count($out) + 1] = ['name' => $p['name'] ?? '', 'episodes' => array_combine(range(1, count($eps)), $eps)];
        }
        $memo[$tvId] = $out ?: null;
    } catch (Throwable $e) {
        error_log("[episode-group] $tvId: " . $e->getMessage());
        $memo[$tvId] = null;
    }
    return $memo[$tvId];
}

/** Our [season, episode] in TMDB's numbering; null when the group doesn't have it. */
function episode_group_to_tmdb(int $tvId, int $season, int $episode): ?array
{
    $g = episode_group($tvId);
    if (!$g) return [$season, $episode];
    $e = $g[$season]['episodes'][$episode] ?? null;
    return $e ? [(int) $e['season_number'], (int) $e['episode_number']] : null;
}

/** TMDB's [season, episode] in our numbering; null when the group leaves it out. */
function episode_group_from_tmdb(int $tvId, int $season, int $episode): ?array
{
    $g = episode_group($tvId);
    if (!$g) return [$season, $episode];
    foreach ($g as $n => $part) {
        foreach ($part['episodes'] as $i => $e) {
            if ((int) $e['season_number'] === $season && (int) $e['episode_number'] === $episode) return [$n, $i];
        }
    }
    return null;
}

/** One group season, shaped like TMDB's /tv/{id}/season/{n}; null when the show has no group. */
function episode_group_season(int $tvId, int $season): ?array
{
    $g = episode_group($tvId);
    if (!$g) return null;
    $part = $g[$season] ?? null;
    if (!$part) throw new HttpError(404, 'Season not found');
    $episodes = [];
    foreach ($part['episodes'] as $i => $e) {
        $episodes[] = ['episode_number' => $i, 'season_number' => $season] + $e;
    }
    return [
        'season_number' => $season,
        'name' => $part['name'],
        'air_date' => $episodes[0]['air_date'] ?? null,
        'episodes' => $episodes,
    ];
}

/** TMDB show details with seasons and episode pointers in the group's numbering. */
function episode_group_show(array $d): array
{
    $tvId = (int) ($d['id'] ?? 0);
    $g = $tvId ? episode_group($tvId) : null;
    if (!$g) return $d;
    // a part borrows the poster of the TMDB season its first episode comes from
    $posters = [];
    foreach ($d['seasons'] ?? [] as $s) $posters[(int) $s['season_number']] = $s['poster_path'] ?? null;
    $seasons = [];
    foreach ($g as $n => $part) {
        $first = $part['episodes'][1];
        $seasons[] = [
            'id' => null,
            'season_number' => $n,
            'name' => $part['name'],
            'episode_count' => count($part['episodes']),
            'air_date' => $first['air_date'] ?? null,
            'overview' => '',
            'poster_path' => $posters[(int) $first['season_number']] ?? ($d['poster_path'] ?? null),
        ];
    }
    $d['seasons'] = $seasons;
    $d['number_of_seasons'] = count($seasons);
    $d['number_of_episodes'] = array_sum(array_column($seasons, 'episode_count'));
    foreach (['last_episode_to_air', 'next_episode_to_air'] as $k) {
        $e = $d[$k] ?? null;
        if (!$e) continue;
        $m = episode_group_from_tmdb($tvId, (int) ($e['season_number'] ?? -1), (int) ($e['episode_number'] ?? -1));
        $d[$k] = $m ? ['season_number' => $m[0], 'episode_number' => $m[1]] + $e : null;
    }
    return $d;
}
