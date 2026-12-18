<?php
declare(strict_types=1);

// Test helpers: the test database, the checks, and fake online services.

const HTTP_FAKE = 'Fake::request'; // http_request() in server/src/http.php hands every call to this

$src = dirname(__DIR__) . '/server/src';
require_once "$src/bootstrap.php";
foreach (['cache', 'tmdb', 'anilist', 'introdb', 'catalog', 'settings', 'tracking', 'home', 'oauth', 'sync', 'tbl'] as $f) {
    require_once "$src/$f.php";
}

// Before the first config()/db() call: the test database, and no real keys.
$_ENV['DB_NAME'] = env('DB_NAME', 'watch_library') . '_test';
foreach (['TMDB_READ_TOKEN', 'ANILIST_CLIENT_ID', 'ANILIST_CLIENT_SECRET', 'TRAKT_CLIENT_ID', 'TRAKT_CLIENT_SECRET', 'MAL_CLIENT_ID', 'MAL_CLIENT_SECRET'] as $k) {
    $_ENV[$k] = 'test';
}
$_ENV['APP_URL'] = 'http://localhost';

define('TEST_LOG', tempnam(sys_get_temp_dir(), 'wt-test'));
ini_set('error_log', TEST_LOG);
$GLOBALS['tests'] = [];

function create_test_database(): void
{
    $c = config()['db'];
    if (!preg_match('/^\w+_test$/', $c['name'])) throw new LogicException("Refusing to rebuild {$c['name']}");
    $pdo = new PDO("mysql:host={$c['host']};port={$c['port']};charset=utf8mb4", $c['user'], $c['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("DROP DATABASE IF EXISTS `{$c['name']}`");
    $pdo->exec("CREATE DATABASE `{$c['name']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    ob_start();
    (function () { require dirname(__DIR__) . '/server/bin/migrate.php'; })();
    ob_end_clean();
}

// ---- checks ----

function test(string $name, callable $run): void
{
    $GLOBALS['tests'][] = [$name, $run];
}

function same(mixed $expected, mixed $actual, string $what = ''): void
{
    if ($expected === $actual) return;
    $show = fn ($v) => json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    throw new Exception(($what ? "$what\n" : '') . 'expected ' . $show($expected) . "\ngot      " . $show($actual));
}

// ---- data ----

function new_user(string $name = 'ann'): int
{
    q("INSERT INTO users (username, display_name, password_hash) VALUES (?, ?, 'x')", [$name, $name]);
    return (int) db()->lastInsertId();
}

function link_account(int $user, string $provider): void
{
    store_tokens($user, $provider, ['access_token' => 'good', 'refresh_token' => 'r1', 'expires_in' => 30 * 86400], 'ann', '7');
}

/** A show on the fake TMDB: $seasons = [season number => episodes]. Returns [details, media id]. */
function show(int $id, array $seasons, array $extra = []): array
{
    Fake::$tmdb["tv/$id"] = $extra + [
        'id' => $id,
        'name' => "Show $id",
        'status' => 'Returning Series',
        'original_language' => 'en',
        'genres' => [],
        'seasons' => array_map(fn ($n, $eps) => ['season_number' => $n, 'name' => "Season $n", 'episode_count' => $eps],
            array_keys($seasons), $seasons),
    ];
    return title('tv', $id);
}

function movie(int $id): array
{
    Fake::$tmdb["movie/$id"] = ['id' => $id, 'title' => "Movie $id", 'status' => 'Released'];
    return title('movie', $id);
}

/** An anime on the fake AniList, with MyAnimeList id = AniList id + 1000. Returns [details, media id]. */
function anime(int $id, int $episodes, ?int $nextAiring = null): array
{
    Fake::$anime[$id] = [
        'id' => $id,
        'idMal' => $id + 1000,
        'title' => ['userPreferred' => "Anime $id", 'english' => "Anime $id", 'romaji' => "Anime $id"],
        'status' => $nextAiring ? 'RELEASING' : 'FINISHED',
        'episodes' => $episodes,
        'nextAiringEpisode' => $nextAiring ? ['episode' => $nextAiring, 'airingAt' => time() + 86400] : null,
    ];
    return title('anime', $id);
}

function title(string $type, int $id): array
{
    $d = get_details(['type' => $type, 'id' => $id]);
    return [$d, upsert_media($d)];
}

function watch(int $user, array $title, int $season, int ...$episodes): void
{
    foreach ($episodes as $e) mark_watched($user, $title[0], $title[1], $season, $e, 1500);
}

/** Moves one saved episode back in time. */
function age(int $user, array $title, int $season, int $episode, int $minutes): void
{
    q('UPDATE progress SET updated_at = DATE_SUB(NOW(), INTERVAL ? MINUTE) WHERE user_id = ? AND media_id = ? AND season = ? AND episode = ?',
        [$minutes, $user, $title[1], $season, $episode]);
}

/** Watched episodes as ["1x1", "1x2"]. */
function watched(int $user, array $title): array
{
    return array_map(fn ($r) => "{$r['season']}x{$r['episode']}",
        q_all('SELECT season, episode FROM progress WHERE user_id = ? AND media_id = ? AND watched = 1 ORDER BY season, episode', [$user, $title[1]]));
}

function status(int $user, array $title): ?string
{
    return q_one('SELECT status FROM library WHERE user_id = ? AND media_id = ?', [$user, $title[1]])['status'] ?? null;
}

function queued(int $user, ?string $target = null): int
{
    return (int) q_one('SELECT COUNT(*) AS n FROM sync_queue WHERE user_id = ? AND (? IS NULL OR target = ?)', [$user, $target, $target])['n'];
}

function history_count(int $user): int
{
    return (int) q_one('SELECT COUNT(*) AS n FROM history WHERE user_id = ?', [$user])['n'];
}

// ---- fake services ----

/**
 * TMDB, AniList, MyAnimeList, Trakt and TheIntroDB, in memory. The AniList and MAL lists
 * behave like real accounts: what sync sends is stored and read back. A call to anything
 * that isn't set up throws, so no test can go online by accident.
 */
final class Fake
{
    public static array $tmdb = [];        // "tv/1" => TMDB answer
    public static array $anime = [];       // AniList id => media
    public static array $anilist = [];     // AniList id => [progress, status, score (0-100)]
    public static array $mal = [];         // MAL id => my_list_status
    public static array $trakt = [];       // path => answer
    public static array $introdb = [];     // TheIntroDB's answer
    public static array $fail = [];        // service => HTTP status to answer with
    public static string $validToken = 'good'; // the Trakt token that is still accepted
    public static array $calls = [];       // [service, method, url, decoded body]

    public static function reset(): void
    {
        self::$tmdb = self::$anime = self::$anilist = self::$mal = self::$trakt = self::$introdb = self::$fail = self::$calls = [];
        self::$validToken = 'good';
    }

    /** The bodies of the calls that changed something at a service. */
    public static function sent(string $service): array
    {
        $out = [];
        foreach (self::$calls as [$s, $method, $url, $body]) {
            if ($s !== $service || $method === 'GET' || str_contains($url, '/oauth')) continue;
            if ($s === 'anilist') {
                if (!str_contains($body['query'], 'SaveMediaListEntry')) continue;
                $body = $body['variables'];
            }
            $out[] = $body;
        }
        return $out;
    }

    public static function request(string $service, string $method, string $url, ?string $body): array
    {
        $data = json_decode((string) $body, true);
        if ($service === 'mal' && $body !== null) parse_str($body, $data);
        self::$calls[] = [$service, $method, $url, $data];
        if (isset(self::$fail[$service])) return [self::$fail[$service], '{}'];

        $answer = match ($service) {
            'tmdb' => self::$tmdb[substr((string) parse_url($url, PHP_URL_PATH), strlen('/3/'))] ?? null,
            'anilist' => self::anilist($data['query'], $data['variables']),
            'mal' => self::mal($method, $url, $data),
            'trakt' => self::trakt($method, $url),
            'introdb' => self::$introdb,
            default => null,
        };
        if ($answer === null) throw new LogicException("No fake answer for $service $method $url");
        return isset($answer['http']) ? [$answer['http'], '{}'] : [200, json_encode($answer)];
    }

    private static function anilist(string $query, array $v): ?array
    {
        $data = match (true) {
            str_contains($query, 'SaveMediaListEntry') => self::saveAnilist($v),
            str_contains($query, 'MediaListCollection') => ['MediaListCollection' => ['hasNextChunk' => false, 'lists' => [['entries' => array_map(
                fn ($id, $e) => ['status' => $e['status'], 'progress' => $e['progress'], 'score' => intdiv($e['score'], 10),
                    'startedAt' => null, 'completedAt' => null, 'media' => self::$anime[$id]],
                array_keys(self::$anilist), self::$anilist)]]]],
            str_contains($query, 'MediaList(') => ['MediaList' => self::$anilist[$v['m']] ?? null],
            str_contains($query, 'idMal_in') => ['Page' => ['media' => array_values(array_filter(self::$anime, fn ($m) => in_array($m['idMal'], $v['ids'], true)))]],
            str_contains($query, 'Media(id: $id') => ['Media' => self::$anime[$v['id']] ?? null],
            default => null,
        };
        return $data === null ? null : ['data' => $data];
    }

    private static function saveAnilist(array $v): array
    {
        $e = self::$anilist[$v['mediaId']] ?? ['progress' => 0, 'status' => 'CURRENT', 'score' => 0];
        self::$anilist[$v['mediaId']] = [
            'progress' => $v['progress'] ?? $e['progress'],
            'status' => $v['status'] ?? $e['status'],
            'score' => $v['scoreRaw'] ?? $e['score'],
        ];
        return ['SaveMediaListEntry' => ['id' => 1]];
    }

    private static function mal(string $method, string $url, ?array $form): ?array
    {
        if (str_contains($url, '/users/@me/animelist')) {
            return ['data' => array_map(fn ($id, $s) => ['node' => ['id' => $id], 'list_status' => $s], array_keys(self::$mal), self::$mal)];
        }
        if (!preg_match('#/anime/(\d+)#', $url, $m)) return null;
        $id = (int) $m[1];
        if ($method === 'GET') return isset(self::$mal[$id]) ? ['id' => $id, 'my_list_status' => self::$mal[$id]] : ['id' => $id];
        $s = self::$mal[$id] ?? mal_entry(0, 'watching');
        return self::$mal[$id] = mal_entry((int) ($form['num_watched_episodes'] ?? $s['num_episodes_watched']),
            $form['status'] ?? $s['status'], (int) ($form['score'] ?? $s['score']));
    }

    private static function trakt(string $method, string $url): array
    {
        if (str_ends_with($url, '/oauth/token')) {
            self::$validToken = 'renewed';
            return ['access_token' => 'renewed', 'refresh_token' => 'r2', 'expires_in' => 7 * 86400];
        }
        // fakes don't see the headers: the stored token stands in for the one sent
        if (!q_one("SELECT 1 AS ok FROM oauth_tokens WHERE provider = 'trakt' AND access_token = ?", [self::$validToken])) return ['http' => 401];
        return self::$trakt[parse_url($url, PHP_URL_PATH)] ?? ($method === 'POST' ? ['not_found' => []] : []);
    }
}

/** An entry on the fake MyAnimeList. */
function mal_entry(int $episodes, string $status, int $score = 0): array
{
    return ['num_episodes_watched' => $episodes, 'status' => $status, 'score' => $score, 'is_rewatching' => false];
}
