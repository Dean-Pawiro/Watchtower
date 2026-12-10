<?php
declare(strict_types=1);

/**
 * Loads KEY=value lines from the first .env found:
 *   1. the path in the WATCHTOWER_ENV environment variable
 *   2. the folder above server/ (the repo root in development)
 *   3. watchtower-private/ three folders above server/ (shared hosting with the
 *      app in public_html/watchtower: watchtower-private/.env next to public_html, outside
 *      every web root; backups land next to it)
 *   4. two folders above server/ (shared hosting with the app at public_html itself)
 * Secrets never leave the server.
 */
function load_env(): void
{
    $candidates = array_filter([
        getenv('WATCHTOWER_ENV') ?: null,
        dirname(SERVER_DIR) . '/.env',
        dirname(SERVER_DIR, 3) . '/watchtower-private/.env',
        dirname(SERVER_DIR, 2) . '/.env',
    ]);
    foreach ($candidates as $file) {
        if (!is_file($file)) continue;
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
            [$key, $value] = array_map('trim', explode('=', $line, 2));
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
                $value = substr($value, 1, -1);
            }
            $_ENV[$key] = $value;
        }
        if (!defined('ENV_FILE')) define('ENV_FILE', $file);
        return;
    }
}

function env(string $key, ?string $default = null): ?string
{
    $v = $_ENV[$key] ?? getenv($key);
    return ($v === false || $v === null || $v === '') ? $default : (string) $v;
}
