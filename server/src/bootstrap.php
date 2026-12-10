<?php
declare(strict_types=1);

// Shared setup for the web front controller and the CLI scripts.
// Targets PHP 8.1+ with pdo_mysql and curl (standard on shared hosting).

define('SERVER_DIR', dirname(__DIR__));

require __DIR__ . '/env.php';
require __DIR__ . '/http.php';
require __DIR__ . '/db.php';

load_env();

// One clock for PHP and MySQL: stored times are naive DATETIMEs in APP_TIMEZONE.
// db() sets the MySQL session to the same offset, so NOW() and date() agree.
date_default_timezone_set(env('APP_TIMEZONE', 'UTC'));

function config(): array
{
    static $c = null;
    return $c ??= [
        'session_secure' => env('SESSION_SECURE') === 'true',
        'db' => [
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => (int) env('DB_PORT', '3306'),
            'user' => env('DB_USER', ''),
            'password' => env('DB_PASSWORD', ''),
            'name' => env('DB_NAME', 'watch_library'),
        ],
        'tmdb_token' => env('TMDB_READ_TOKEN', ''),
    ];
}
