<?php
declare(strict_types=1);

// Applies db/migrations/*.sql in name order, once each.
//   php bin/migrate.php          (from server/)
// No shell access on the host? Import the .sql files in phpMyAdmin instead,
// in order; this script then sees them as missing, so only use one method.

if (PHP_SAPI !== 'cli') exit("CLI only\n");
require_once __DIR__ . '/../src/bootstrap.php';

$pdo = db();
$pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
  name       VARCHAR(255) NOT NULL PRIMARY KEY,
  applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

$done = array_column(q_all('SELECT name FROM schema_migrations'), 'name');
$files = glob(__DIR__ . '/../db/migrations/*.sql');
sort($files);

$applied = 0;
foreach ($files as $file) {
    $name = basename($file);
    if (in_array($name, $done, true)) continue;
    echo "Applying $name\n";
    // Split on semicolons at line ends; migration files hold plain DDL only.
    $sql = preg_replace('/^\s*--.*$/m', '', file_get_contents($file));
    foreach (preg_split('/;\s*$/m', $sql) as $statement) {
        if (trim($statement) !== '') $pdo->exec($statement);
    }
    q('INSERT INTO schema_migrations (name) VALUES (?)', [$name]);
    $applied++;
}

$version = q_one('SELECT VERSION() AS v')['v'];
echo $applied ? "Applied $applied migration(s) on $version.\n" : "Up to date ($version).\n";
