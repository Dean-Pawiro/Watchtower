<?php
declare(strict_types=1);

// Cache lifetimes for api_cache, in seconds.
// Homescreen rows follow the table in the build plan. The plan gives no TTL
// for search, detail and season calls; those (*) are phase 1 defaults.
const TTL = [
    // Homescreen (build plan)
    'hero' => 6 * 3600,
    'trending' => 3 * 3600,
    'now_playing' => 12 * 3600,
    'upcoming' => 12 * 3600,
    'on_the_air' => 6 * 3600,
    'new_episodes' => 3 * 3600,
    'anime_season' => 12 * 3600,
    'airing_schedule' => 1 * 3600,
    'recommendations' => 24 * 3600,
    'top_rated' => 24 * 3600,
    'popular' => 12 * 3600,      // (*) tab rows; not in the plan's table
    // Phase 1 (*)
    'search' => 1 * 3600,
    'movie_details' => 24 * 3600,
    'tv_details' => 6 * 3600,   // aired episode counts change weekly
    'tv_season' => 6 * 3600,
    'anime_details' => 6 * 3600, // nextAiringEpisode moves weekly
    'episode_group' => 24 * 3600, // TMDB episode groups (episode_groups.php)
    'aniskip' => 7 * 24 * 3600,   // AniSkip intro/outro times per episode
    'aniskip_none' => 24 * 3600,  // no AniSkip times yet: ask again tomorrow
    'introdb' => 7 * 24 * 3600,   // TheIntroDB intro/recap/credits times per TV episode
    'introdb_none' => 24 * 3600,
    'introdb_failed' => 10 * 60,  // unreachable: don't ask on every episode
];

/** cache_key is VARCHAR(255): long keys keep a readable prefix plus a hash. */
function cache_key(string $key): string
{
    if (strlen($key) <= 255) return $key;
    return substr($key, 0, 200) . '#' . sha1($key);
}

/**
 * Returns the cached value for $key while fresh, otherwise calls $fetch,
 * stores the result for $ttl seconds and returns it. If the upstream call
 * fails with a network error, 429 or 5xx, an expired copy is served instead.
 */
function cached(string $key, int $ttl, callable $fetch): mixed
{
    $k = cache_key($key);
    $hit = q_one('SELECT body, expires_at > NOW() AS fresh FROM api_cache WHERE cache_key = ?', [$k]);
    if ($hit && (int) $hit['fresh'] === 1) return json_decode($hit['body'], true);

    try {
        $data = $fetch();
    } catch (Throwable $e) {
        $transient = !($e instanceof UpstreamError) || $e->upstreamStatus === 0
            || $e->upstreamStatus === 429 || $e->upstreamStatus >= 500;
        if ($hit && $transient && !($e instanceof HttpError)) {
            error_log("[cache] serving stale $k: " . $e->getMessage());
            return json_decode($hit['body'], true);
        }
        throw $e;
    }

    q('INSERT INTO api_cache (cache_key, body, expires_at)
       VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))
       ON DUPLICATE KEY UPDATE body = VALUES(body), expires_at = VALUES(expires_at)',
      [$k, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $ttl]);
    return $data;
}

/** How long an expired copy is kept as the fallback for when the source is unreachable. */
const CACHE_STALE_KEEP_DAYS = 14;

/** Drops rows expired for over CACHE_STALE_KEEP_DAYS (kept until then as the stale fallback). */
function purge_expired_cache(): void
{
    q('DELETE FROM api_cache WHERE expires_at < DATE_SUB(NOW(), INTERVAL ? DAY)', [CACHE_STALE_KEEP_DAYS]);
}
