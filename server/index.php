<?php
declare(strict_types=1);

// Front controller for every /api/* request.
// Apache/LiteSpeed: .htaccess rewrites to this file.
// Development: `php -S 127.0.0.1:4000 server/index.php` (see npm run dev).

ini_set('display_errors', '0');
ini_set('log_errors', '1');

require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/src/router.php';
require __DIR__ . '/src/session.php';
require __DIR__ . '/src/auth.php';
require __DIR__ . '/src/cache.php';
require __DIR__ . '/src/tmdb.php';
require __DIR__ . '/src/anilist.php';
require __DIR__ . '/src/introdb.php';
require __DIR__ . '/src/catalog.php';
require __DIR__ . '/src/settings.php';
require __DIR__ . '/src/tracking.php';
require __DIR__ . '/src/home.php';
require __DIR__ . '/src/oauth.php';
require __DIR__ . '/src/sync.php';
require __DIR__ . '/src/calendar.php';
require __DIR__ . '/src/stats.php';
require __DIR__ . '/src/backup.php';
require __DIR__ . '/src/browse.php';
require __DIR__ . '/src/notifications.php';
require __DIR__ . '/src/reminders.php';
require __DIR__ . '/src/tbl.php';
require __DIR__ . '/src/profiles.php';
require __DIR__ . '/src/recaptcha.php';
require __DIR__ . '/src/activity.php';
require __DIR__ . '/src/subtitles.php';

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet, noimageindex'); // also where mod_headers is missing

// Path after /api, whether the app sits at the domain root or in a subfolder.
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$pos = strpos($uri, '/api/');
$path = $pos === false ? ($uri === '/api' || str_ends_with($uri, '/api') ? '/' : null) : substr($uri, $pos + 4);

try {
    if ($path === null) throw new HttpError(404, 'Not found');

    $router = new Router();
    require __DIR__ . '/routes/auth.php';
    require __DIR__ . '/routes/profiles.php';
    require __DIR__ . '/routes/admin.php';
    require __DIR__ . '/routes/search.php';
    require __DIR__ . '/routes/media.php';
    require __DIR__ . '/routes/browse.php';
    require __DIR__ . '/routes/notifications.php';
    require __DIR__ . '/routes/reminders.php';
    require __DIR__ . '/routes/history.php';
    require __DIR__ . '/routes/library.php';
    require __DIR__ . '/routes/progress.php';
    require __DIR__ . '/routes/subtitles.php';
    require __DIR__ . '/routes/home.php';
    require __DIR__ . '/routes/sync.php';
    require __DIR__ . '/routes/settings.php';
    require __DIR__ . '/routes/calendar.php';
    require __DIR__ . '/routes/stats.php';
    require __DIR__ . '/routes/data.php';
    require __DIR__ . '/routes/app.php';

    // Every route runs require_auth() first, except /auth/login, /auth/profiles
    // and /avatars/{file} (the "Who's watching?" screen shows before login).
    $router->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', rtrim($path, '/') ?: '/', 'require_auth');
} catch (HttpError $e) {
    json_response(['error' => $e->getMessage()], $e->status);
} catch (UpstreamError $e) {
    error_log("[{$e->source}] " . $e->getMessage());
    json_response(['error' => 'Could not reach ' . (['tmdb' => 'TMDB', 'anilist' => 'AniList', 'trakt' => 'Trakt', 'mal' => 'MyAnimeList', 'anizip' => 'ani.zip', 'recaptcha' => 'the reCAPTCHA check'][$e->source] ?? $e->source)], 502);
} catch (PDOException $e) {
    error_log('[db] ' . $e->getMessage());
    json_response(['error' => 'Database error'], 500);
} catch (Throwable $e) {
    error_log((string) $e);
    json_response(['error' => 'Server error'], 500);
}
