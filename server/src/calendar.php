<?php
declare(strict_types=1);

// Upcoming calendar: episode air dates and movie releases for titles on your list.
// Everything underneath is cached (TMDB 3-24 h, AniList schedule 3 h).

const CALENDAR_MAX_DAYS = 62;
const CALENDAR_STATUSES = ['watching', 'plan_to_watch', 'on_hold', 'completed']; // not dropped

const ANILIST_SCHEDULE = <<<'GQL'
query ($ids: [Int], $from: Int, $to: Int, $page: Int) {
  Page(page: $page, perPage: 50) {
    pageInfo { hasNextPage }
    airingSchedules(mediaId_in: $ids, airingAt_greater: $from, airingAt_lesser: $to, sort: TIME) {
      episode airingAt mediaId
    }
  }
}
GQL;

/** Items between $from and $to (Y-m-d, inclusive), sorted by date/time. */
function build_calendar(int $userId, string $from, string $to): array
{
    $marks = implode(',', array_fill(0, count(CALENDAR_STATUSES), '?'));
    $titles = q_all(
        "SELECT m.type, m.tmdb_id, m.anilist_id, m.title, m.poster_path, l.status
           FROM library l JOIN media m ON m.id = l.media_id
          WHERE l.user_id = ? AND l.status IN ($marks)",
        [$userId, ...CALENDAR_STATUSES]
    );

    $items = [];
    $errors = 0;
    $add = function (array $m, string $date, array $extra = []) use (&$items, $from, $to) {
        if ($date < $from || $date > $to) return;
        $items[] = [
            'date' => $date,
            'type' => $m['type'],
            'id' => (int) ($m['type'] === 'anime' ? $m['anilist_id'] : $m['tmdb_id']),
            'title' => $m['title'],
            'poster' => media_image($m['poster_path'], 'w92'),
            'status' => $m['status'],
        ] + $extra;
    };

    $anime = [];
    foreach ($titles as $m) {
        try {
            if ($m['type'] === 'movie') {
                // A finished movie has nothing left to release.
                if ($m['status'] === 'completed') continue;
                $date = tmdb_movie((int) $m['tmdb_id'])['release_date'] ?? '';
                if ($date) $add($m, $date, ['kind' => 'release']);
            } elseif ($m['type'] === 'tv') {
                $raw = tmdb_tv_airing((int) $m['tmdb_id']);
                $seasons = array_unique(array_filter([
                    $raw['last_episode_to_air']['season_number'] ?? null,
                    $raw['next_episode_to_air']['season_number'] ?? null,
                ], fn ($s) => $s !== null && $s > 0));
                foreach ($seasons as $s) {
                    foreach (get_season((int) $m['tmdb_id'], (int) $s)['episodes'] as $ep) {
                        if (!empty($ep['air_date'])) {
                            $add($m, $ep['air_date'], ['kind' => 'episode', 'season' => (int) $s,
                                'episode' => $ep['episode_number'], 'name' => $ep['name']]);
                        }
                    }
                }
            } else {
                $anime[(int) $m['anilist_id']] = $m;
            }
        } catch (Throwable $e) {
            $errors++;
            error_log("[calendar] {$m['type']} {$m['title']}: " . $e->getMessage());
        }
    }

    if ($anime) {
        $fromTs = strtotime("$from 00:00:00") - 1;
        $toTs = strtotime("$to 23:59:59") + 1;
        try {
            for ($page = 1; $page <= 10; $page++) {
                $data = anilist_query('schedule', ANILIST_SCHEDULE,
                    ['ids' => array_keys($anime), 'from' => $fromTs, 'to' => $toTs, 'page' => $page], TTL['new_episodes']);
                foreach ($data['Page']['airingSchedules'] ?? [] as $s) {
                    $m = $anime[$s['mediaId']] ?? null;
                    if (!$m) continue;
                    $add($m, date('Y-m-d', $s['airingAt']), ['kind' => 'episode', 'season' => 0,
                        'episode' => $s['episode'], 'time' => date('H:i', $s['airingAt'])]);
                }
                if (empty($data['Page']['pageInfo']['hasNextPage'])) break;
            }
        } catch (Throwable $e) {
            $errors++;
            error_log('[calendar] anime: ' . $e->getMessage());
        }
    }

    usort($items, fn ($a, $b) => [$a['date'], $a['time'] ?? '99'] <=> [$b['date'], $b['time'] ?? '99']);
    return ['from' => $from, 'to' => $to, 'items' => $items, 'errors' => $errors];
}
