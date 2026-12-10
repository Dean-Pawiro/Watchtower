<?php
declare(strict_types=1);

// php bin/unlock.php — clears every sign-in block: the per-IP 12-hour blocks and
// all locked PINs. For when you lock yourself out (e.g. the whole home network).

if (PHP_SAPI !== 'cli') exit("CLI only
");
require __DIR__ . '/../src/bootstrap.php';

$ips = q('DELETE FROM login_attempts')->rowCount();
$pins = q('UPDATE users SET failed_unlocks = 0, locked_until = NULL WHERE failed_unlocks > 0 OR locked_until IS NOT NULL')->rowCount();
echo "Cleared $ips failed sign-in record(s) and unlocked $pins PIN(s).
";
