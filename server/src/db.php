<?php
declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $c = config()['db'];
    $dsn = "mysql:host={$c['host']};port={$c['port']};dbname={$c['name']};charset=utf8mb4";
    $pdo = new PDO($dsn, $c['user'], $c['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false, // real ? placeholders, typed results
        PDO::ATTR_STRINGIFY_FETCHES => false,
    ]);
    // Offset form (e.g. -03:00) works without MySQL's time zone tables.
    $pdo->prepare('SET time_zone = ?')->execute([date('P')]);
    // Strict mode on every host: a value a column can't hold (an ENUM the migration hasn't
    // added yet, too-long text) fails loudly instead of being stored as '' or cut off.
    // WAMP runs MySQL non-strict by default, and so do some shared hosts.
    $pdo->exec("SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), 'STRICT_ALL_TABLES')");
    return $pdo;
}

/** Runs a query with ? placeholders and returns the statement. */
function q(string $sql, array $params = []): PDOStatement
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function q_one(string $sql, array $params = []): ?array
{
    $row = q($sql, $params)->fetch();
    return $row === false ? null : $row;
}

function q_all(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}
