<?php
declare(strict_types=1);

// Weekly database backup (Dean, 9 Dec 2026: weekly instead of the plan's nightly).
// Plain PHP, no mysqldump needed: shared hosts often don't allow it. The sync worker
// (bin/sync.php, cron every minute) calls backup_if_due(); `php bin/backup.php` forces one.
// Files: BACKUP_DIR from .env, or a backups/ folder next to .env (outside public_html
// on the host, the gitignored repo root locally). Restore by importing the .sql.gz
// into an empty database (phpMyAdmin accepts gzip).

const BACKUP_EVERY_SEC = 7 * 24 * 3600;
const BACKUP_KEEP = 8;                                         // about two months
const BACKUP_SCHEMA_ONLY = ['sessions', 'api_cache', 'login_attempts', 'ip_country']; // rebuildable, or short-lived

function backup_dir(): string
{
    $dir = env('BACKUP_DIR') ?? (defined('ENV_FILE') ? dirname(ENV_FILE) : dirname(SERVER_DIR)) . '/backups';
    if (!is_dir($dir) && !mkdir($dir, 0700, true)) throw new RuntimeException("Cannot create backup folder $dir");
    return $dir;
}

/** Backups, newest first: [{ file, path, size, time }]. */
function list_backups(): array
{
    $files = glob(backup_dir() . '/watchtower-*.sql.gz') ?: [];
    rsort($files);
    return array_map(fn ($f) => ['file' => basename($f), 'path' => $f, 'size' => filesize($f), 'time' => filemtime($f)], $files);
}

function backup_if_due(): ?string
{
    $last = list_backups()[0]['time'] ?? 0;
    return time() - $last >= BACKUP_EVERY_SEC ? run_backup() : null;
}

function sql_value(PDO $pdo, mixed $v): string
{
    if ($v === null) return 'NULL';
    if (is_int($v) || is_float($v)) return (string) $v;
    if (is_bool($v)) return $v ? '1' : '0';
    return $pdo->quote((string) $v);
}

/** Writes one gzipped SQL dump and prunes old ones; returns the file path. */
function run_backup(): string
{
    $pdo = db();
    $dir = backup_dir();
    $path = $dir . '/watchtower-' . date('Y-m-d-His') . '.sql.gz';
    $tmp = $path . '.part';
    $gz = gzopen($tmp, 'wb6');
    if (!$gz) throw new RuntimeException("Cannot write $tmp");

    try {
        gzwrite($gz, "-- Watchtower backup " . date('c') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n");
        foreach ($pdo->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"')->fetchAll(PDO::FETCH_NUM) as [$table]) {
            // Table names come from MySQL itself, quoted as identifiers.
            $ident = '`' . str_replace('`', '``', $table) . '`';
            $create = $pdo->query("SHOW CREATE TABLE $ident")->fetch(PDO::FETCH_NUM)[1];
            gzwrite($gz, "DROP TABLE IF EXISTS $ident;\n$create;\n\n");
            if (in_array($table, BACKUP_SCHEMA_ONLY, true)) continue;

            $stmt = $pdo->query("SELECT * FROM $ident");
            $batch = [];
            $cols = null;
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $cols ??= '(' . implode(', ', array_map(fn ($c) => '`' . str_replace('`', '``', $c) . '`', array_keys($row))) . ')';
                $batch[] = '(' . implode(', ', array_map(fn ($v) => sql_value($pdo, $v), $row)) . ')';
                if (count($batch) === 200) {
                    gzwrite($gz, "INSERT INTO $ident $cols VALUES\n" . implode(",\n", $batch) . ";\n");
                    $batch = [];
                }
            }
            if ($batch) gzwrite($gz, "INSERT INTO $ident $cols VALUES\n" . implode(",\n", $batch) . ";\n");
            gzwrite($gz, "\n");
        }
        gzwrite($gz, "SET FOREIGN_KEY_CHECKS = 1;\n");
    } finally {
        gzclose($gz);
    }
    rename($tmp, $path);
    @chmod($path, 0600);

    foreach (array_slice(list_backups(), BACKUP_KEEP) as $old) @unlink($old['path']);
    return $path;
}
