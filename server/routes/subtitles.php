<?php

declare(strict_types=1);

// Watchtower's own subtitles (src/subtitles.php).

// GET /api/subtitles/file/{id} — one subtitle file (srt or vtt) as UTF-8 text
// (registered before /subtitles/{type}/{id}, which would also match it)
$router->get('/subtitles/file/{id}', function (array $params, array $user) {
    if (!preg_match('/^[a-f0-9]{16}$/', $params['id'])) throw new HttpError(404, 'Not found');
    $file = subtitle_file($params['id']);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: private, max-age=86400');
    echo $file['text'];
    exit;
});

// GET /api/subtitles/{type}/{id}?season=&episode=&lang= — subtitle files for an
// episode or film in one language, best first
$router->get('/subtitles/{type}/{id}', function (array $params, array $user) {
    $ref = parse_ref($params['type'], $params['id']);
    $lang = (string) ($_GET['lang'] ?? 'en');
    if (!isset(SUB_LANGS[$lang])) throw new HttpError(400, 'Unknown language');
    $int = fn ($k, $max) => isset($_GET[$k]) && $_GET[$k] !== ''
        ? filter_var($_GET[$k], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => $max]]) : null;
    $season = $int('season', 1000);
    $episode = $int('episode', 65535);
    if ($season === false || $episode === false) throw new HttpError(400, 'Invalid season or episode');
    $target = subtitle_target($ref, $season ?: null, $episode ?: null);
    json_response([
        'languages' => SUB_LANGS,
        'options' => $target ? subtitle_options($target, $lang) : [],
        'configured' => (bool) (env('WYZIE_API_KEY') || env('SUBDL_API_KEY')),
    ]);
});
