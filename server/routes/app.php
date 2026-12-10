<?php
declare(strict_types=1);

// GET /api/app/{file} — the signed-in part of the web app (every page and the
// player sources), signed-in users only. The build puts these chunks in
// client/dist/api/app/; uploaded with the rest of api/, they are only reachable
// through this route (api/.htaccess sends every request to index.php), so a
// visitor without an account only ever gets the login screen's code.

$router->get('/app/{file}', function (array $params) {
    $file = $params['file'];
    if (!preg_match('/^[A-Za-z0-9_-]+\.js$/', $file)) throw new HttpError(404, 'Not found');
    $path = null;
    // live: api/app/ (next to this server code); development: the local build
    foreach ([SERVER_DIR . '/app', dirname(SERVER_DIR) . '/client/dist/api/app'] as $dir) {
        if (is_file("$dir/$file")) {
            $path = "$dir/$file";
            break;
        }
    }
    if (!$path) throw new HttpError(404, 'Not found');
    header('Content-Type: text/javascript; charset=utf-8');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, max-age=31536000, immutable'); // hashed names: a new build gets new names
    readfile($path);
    exit;
});
