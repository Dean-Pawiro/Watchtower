<?php
declare(strict_types=1);

// Server tests: `npm run test:server`, or with a word to run only matching tests:
// `npm run test:server -- trakt`. Needs MySQL running (WAMP).
// Uses its own database (DB_NAME from .env + "_test"), rebuilt from the migrations on
// every run; the real one is never opened. Each test runs in a transaction that is
// rolled back. Nothing goes online: every service is faked (tests/lib.php).

if (PHP_SAPI !== 'cli') exit("CLI only\n");
require __DIR__ . '/lib.php';

try {
    create_test_database();
} catch (PDOException $e) {
    fwrite(STDERR, "Could not set up the test database (is WAMP running?): " . $e->getMessage() . "\n");
    exit(1);
}

foreach (glob(__DIR__ . '/server/*.php') as $file) require $file;

$only = $argv[1] ?? '';
$ran = 0;
$failed = 0;
foreach ($GLOBALS['tests'] as [$name, $run]) {
    if ($only !== '' && stripos($name, $only) === false) continue;
    $ran++;
    Fake::reset();
    file_put_contents(TEST_LOG, '');
    db()->beginTransaction();
    try {
        $run();
        echo "  ok    $name\n";
    } catch (Throwable $e) {
        $failed++;
        $at = basename($e->getFile()) . ':' . $e->getLine();
        foreach ($e->getTrace() as $t) {
            if (!str_contains(str_replace('\\', '/', $t['file'] ?? ''), '/tests/server/')) continue;
            $at = basename($t['file']) . ':' . $t['line'];
            break;
        }
        echo "  FAIL  $name\n        " . str_replace("\n", "\n        ", $e->getMessage()) . "\n        at $at\n";
        if ($log = trim((string) file_get_contents(TEST_LOG))) echo '        log: ' . substr($log, 0, 1500) . "\n";
    } finally {
        if (db()->inTransaction()) db()->rollBack();
    }
}
@unlink(TEST_LOG);
echo $failed ? "\n$failed of $ran failed\n" : "\nAll $ran passed\n";
exit($failed || !$ran ? 1 : 0);
