<?php
declare(strict_types=1);

// Makes a database backup now: php bin/backup.php   (npm run backup in development)
// The weekly one runs by itself from bin/sync.php.

if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/backup.php';

$path = run_backup();
printf("Backup written: %s (%.1f KB)\n", $path, filesize($path) / 1024);
