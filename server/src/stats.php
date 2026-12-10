<?php
declare(strict_types=1);

// Stats page: hours per month, totals, top genres, streaks and a this-year recap.
// History rows without a length (manual marks, Trakt imports) and AniList imports
// (progress only) count with a typical length per type, so hours are estimates.

const TYPICAL_SECONDS = ['movie' => 110 * 60, 'tv' => 45 * 60, 'anime' => 24 * 60];

const ANILIST_GENRES = <<<'GQL'
query ($ids: [Int]) { Page(perPage: 50) { media(id_in: $ids) { id genres } } }
GQL;

function seconds_sql(string $durationCol): string
{
    // Only constants go into this SQL fragment.
    return "COALESCE($durationCol, CASE m.type WHEN 'movie' THEN " . TYPICAL_SECONDS['movie']
        . " WHEN 'tv' THEN " . TYPICAL_SECONDS['tv'] . ' ELSE ' . TYPICAL_SECONDS['anime'] . ' END)';
}

function build_stats(int $userId): array
{
    $sec = seconds_sql('h.seconds');
    $months = q_all(
        "SELECT DATE_FORMAT(h.watched_at, '%Y-%m') AS month, COUNT(*) AS plays, SUM($sec) AS seconds
           FROM history h JOIN media m ON m.id = h.media_id
          WHERE h.user_id = ? AND h.watched_at >= DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 11 MONTH)
          GROUP BY month ORDER BY month",
        [$userId]
    );
    $byMonth = array_column($months, null, 'month');
    $series = [];
    for ($i = 11; $i >= 0; $i--) {
        $m = date('Y-m', strtotime(date('Y-m-01') . " -$i month"));
        $series[] = ['month' => $m, 'hours' => round(((int) ($byMonth[$m]['seconds'] ?? 0)) / 3600, 1), 'plays' => (int) ($byMonth[$m]['plays'] ?? 0)];
    }

    // Totals from progress, so AniList imports count too.
    $psec = seconds_sql('p.duration_sec');
    $totals = q_one(
        "SELECT SUM(m.type = 'movie') AS movies, SUM(m.type <> 'movie') AS episodes, SUM($psec) AS seconds
           FROM progress p JOIN media m ON m.id = p.media_id
          WHERE p.user_id = ? AND p.watched = 1",
        [$userId]
    );
    $completed = (int) q_one("SELECT COUNT(*) AS n FROM library WHERE user_id = ? AND status = 'completed'", [$userId])['n'];

    // Streaks: consecutive days with at least one history entry.
    $days = array_column(q_all('SELECT DISTINCT DATE(watched_at) AS d FROM history WHERE user_id = ? ORDER BY d', [$userId]), 'd');
    $longest = 0;
    $run = 0;
    $prev = null;
    foreach ($days as $d) {
        $run = $prev && strtotime($d) - strtotime($prev) === 86400 ? $run + 1 : 1;
        $longest = max($longest, $run);
        $prev = $d;
    }
    $current = 0;
    if ($prev && in_array($prev, [date('Y-m-d'), date('Y-m-d', strtotime('-1 day'))], true)) $current = $run;

    // This year
    $year = date('Y');
    $yearRow = q_one(
        "SELECT COUNT(*) AS plays, SUM($sec) AS seconds FROM history h JOIN media m ON m.id = h.media_id
          WHERE h.user_id = ? AND YEAR(h.watched_at) = ?", [$userId, $year]);
    $topTitle = q_one(
        "SELECT m.type, m.tmdb_id, m.anilist_id, m.title, m.poster_path, COUNT(*) AS plays
           FROM history h JOIN media m ON m.id = h.media_id
          WHERE h.user_id = ? AND YEAR(h.watched_at) = ?
          GROUP BY m.id ORDER BY plays DESC LIMIT 1", [$userId, $year]);
    $finished = (int) q_one('SELECT COUNT(*) AS n FROM library WHERE user_id = ? AND status = ? AND YEAR(finished_at) = ?',
        [$userId, 'completed', $year])['n'];
    $busiest = null;
    foreach ($series as $s) if (str_starts_with($s['month'], $year) && $s['hours'] > ($busiest['hours'] ?? 0)) $busiest = $s;

    return [
        'months' => $series,
        'totals' => [
            'hours' => round(((int) ($totals['seconds'] ?? 0)) / 3600),
            'episodes' => (int) ($totals['episodes'] ?? 0),
            'movies' => (int) ($totals['movies'] ?? 0),
            'completed' => $completed,
        ],
        'streak' => ['current' => $current, 'longest' => $longest],
        'genres' => top_genres($userId),
        'year' => [
            'year' => (int) $year,
            'hours' => round(((int) ($yearRow['seconds'] ?? 0)) / 3600),
            'plays' => (int) ($yearRow['plays'] ?? 0),
            'finished' => $finished,
            'busiest_month' => $busiest['month'] ?? null,
            'top_title' => $topTitle ? [
                'type' => $topTitle['type'],
                'id' => (int) ($topTitle['type'] === 'anime' ? $topTitle['anilist_id'] : $topTitle['tmdb_id']),
                'title' => $topTitle['title'],
                'poster' => media_image($topTitle['poster_path'], 'w185'),
                'plays' => (int) $topTitle['plays'],
            ] : null,
        ],
    ];
}

/** Genres of titles you watched or finished, counted per title (top 8). */
function top_genres(int $userId): array
{
    $titles = q_all(
        "SELECT m.type, m.tmdb_id, m.anilist_id FROM library l JOIN media m ON m.id = l.media_id
          WHERE l.user_id = ? AND l.status IN ('watching', 'completed')", [$userId]);
    $counts = [];
    $anime = [];
    foreach ($titles as $t) {
        if ($t['type'] === 'anime') { $anime[] = (int) $t['anilist_id']; continue; }
        try {
            foreach (get_details(['type' => $t['type'], 'id' => (int) $t['tmdb_id']])['genres'] ?? [] as $g) $counts[$g] = ($counts[$g] ?? 0) + 1;
        } catch (Throwable) {
            // skip titles TMDB no longer has
        }
    }
    sort($anime);
    foreach (array_chunk($anime, 50) as $chunk) {
        try {
            foreach (anilist_query('genres', ANILIST_GENRES, ['ids' => $chunk], 24 * 3600)['Page']['media'] ?? [] as $m) {
                foreach ($m['genres'] ?? [] as $g) $counts[$g] = ($counts[$g] ?? 0) + 1;
            }
        } catch (Throwable $e) {
            error_log('[stats] anime genres: ' . $e->getMessage());
        }
    }
    arsort($counts);
    $out = [];
    foreach (array_slice($counts, 0, 8, true) as $g => $n) $out[] = ['genre' => $g, 'titles' => $n];
    return $out;
}
