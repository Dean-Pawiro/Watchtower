<?php
declare(strict_types=1);

// Intro, recap and credits times for TV episodes from TheIntroDB (api.theintrodb.org),
// a free community database keyed by TMDB id; no key needed. Anime uses AniSkip
// (aniskip_times in anilist.php). Limits seen: 30 requests per 10 s, 5000 a day.

/** TheIntroDB's names, as Watchtower's skip kinds. */
const INTRODB_KINDS = ['intro' => 'intro', 'recap' => 'recap', 'credits' => 'outro'];

/** Shorter parts are studio logos or bad entries: a skip reloads the player, so they save nothing. */
const INTRODB_MIN_SEC = 15;

/**
 * Times for one episode, in TMDB's numbering: [{ kind: 'intro'|'recap'|'outro', start, end }]
 * in whole seconds. An outro's `end` is null when the credits run to the end of the episode.
 * [] when there are none or the service can't be reached. Cached a week (a day when empty,
 * ten minutes after a failure so a dead service doesn't slow every episode).
 */
function introdb_times(int $tmdbId, int $season, int $episode): array
{
    if ($season < 1 || $episode < 1) return [];
    $key = "introdb:$tmdbId:$season:$episode";
    $hit = q_one('SELECT body FROM api_cache WHERE cache_key = ? AND expires_at > NOW()', [$key]);
    if ($hit) return json_decode($hit['body'], true) ?: [];

    try {
        [$status, $body] = http_request('introdb', 'GET',
            "https://api.theintrodb.org/v4/media?tmdb_id=$tmdbId&season=$season&episode=$episode", ['Accept: application/json']);
        $data = json_decode($body, true);
        // 404 means "nothing for this episode yet"
        if ($status !== 404 && ($status !== 200 || !is_array($data))) throw new UpstreamError('introdb', $status);
        $out = $status === 200 ? introdb_segments($data) : [];
        $ttl = $out ? TTL['introdb'] : TTL['introdb_none'];
    } catch (Throwable $e) {
        error_log("[introdb] $tmdbId/$season/$episode: " . $e->getMessage());
        $out = [];
        $ttl = TTL['introdb_failed'];
    }
    q('INSERT INTO api_cache (cache_key, body, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))
       ON DUPLICATE KEY UPDATE body = VALUES(body), expires_at = VALUES(expires_at)',
      [$key, json_encode($out), $ttl]);
    return $out;
}

/**
 * TheIntroDB's answer as skip times. A missing start means 0:00. An intro or recap needs an
 * end; credits may run to the end. Some entries file the opening credits under "credits" as
 * well, so only the last credits part counts (the watch page also checks it against the length).
 */
function introdb_segments(array $data): array
{
    $out = [];
    foreach (INTRODB_KINDS as $name => $kind) {
        $parts = [];
        foreach (is_array($data[$name] ?? null) ? $data[$name] : [] as $p) {
            if (!is_array($p)) continue;
            $start = (int) floor((float) ($p['start_ms'] ?? 0) / 1000);
            $end = isset($p['end_ms']) ? (int) floor((float) $p['end_ms'] / 1000) : null;
            if ($start < 0 || ($end === null && $kind !== 'outro')) continue;
            if ($end !== null && $end < $start + INTRODB_MIN_SEC) continue;
            $parts[] = ['kind' => $kind, 'start' => $start, 'end' => $end];
        }
        usort($parts, fn ($a, $b) => $a['start'] <=> $b['start']);
        if ($kind === 'outro') $parts = array_slice($parts, -1);
        array_push($out, ...$parts);
    }
    return $out;
}
