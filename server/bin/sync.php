<?php
declare(strict_types=1);

// Sync worker: sends sync_queue to AniList/Trakt, does the first import and daily pulls,
// and writes the weekly database backup (src/backup.php).
//   Hosting (cron, every minute):  php /path/to/api/bin/sync.php
//   Development:                    npm run sync   (add -- --loop to keep running every 60 s)

if (PHP_SAPI !== 'cli') exit(1);

$srv = dirname(__DIR__);
foreach (['bootstrap', 'http', 'db', 'cache', 'tmdb', 'anilist', 'catalog', 'settings', 'tracking', 'oauth', 'sync', 'backup', 'activity', 'tbl'] as $f) {
    require_once "$srv/src/$f.php";
}

$loop = in_array('--loop', $argv, true);
do {
    $started = time();
    try {
        $summary = run_sync();
        if (!empty($summary['busy'])) {
            echo date('H:i:s'), " another sync run is busy\n";
        } elseif ($summary) {
            echo date('H:i:s'), ' ', json_encode($summary), "\n";
        }
        if (random_int(1, 60) === 1) {
            purge_expired_cache();
            purge_old_login_events();
        }
        try {
            if (($n = geoip_update_if_due()) !== null) echo date('H:i:s'), " country table loaded: $n ranges
";
        } catch (Throwable $e) {
            fwrite(STDERR, date('H:i:s') . ' country table update failed: ' . $e->getMessage() . "
");
        }
        backfill_media_language(); // titles stored before migration 007; a no-op once done
        try {
            tbl_warm(); // TBL Cinemas: look up new films so the home row has them (cached, cheap when done)
        } catch (Throwable $e) {
            fwrite(STDERR, date('H:i:s') . ' TBL schedule failed: ' . $e->getMessage() . "
");
        }
        try {
            if ($b = backup_if_due()) echo date('H:i:s'), ' weekly backup written: ', basename($b), "
";
        } catch (Throwable $e) {
            fwrite(STDERR, date('H:i:s') . ' backup failed: ' . $e->getMessage() . "
");
        }
    } catch (Throwable $e) {
        fwrite(STDERR, date('H:i:s') . ' sync failed: ' . $e->getMessage() . "\n");
        if (!$loop) exit(1);
    }
    if ($loop) sleep(max(1, 60 - (time() - $started)));
} while ($loop);
