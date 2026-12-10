<?php
declare(strict_types=1);

// Sign-in activity for the Users tab (Dean, 9 Dec 2026): every attempt goes
// into login_events with IP, country (offline DB-IP table, nothing is sent
// anywhere), user agent, and the time zone and language the browser reports.

const LOGIN_EVENTS_KEEP_DAYS = 90;
const GEOIP_REFRESH_SEC = 32 * 86400;
const ONLINE_SEC = 5 * 60;   // Users tab: a request within this long counts as online
const WATCHING_SEC = 90;     // ...and a progress save within this long as watching now

/** One sign-in attempt. $reason says why a failed one failed. Never throws. */
function record_login_event(?int $userId, string $method, bool $success, ?string $reason = null): void
{
    try {
        $ip = client_ip();
        // A blocked IP that keeps trying: one row per 10 minutes is enough
        if ($reason === 'ip_blocked' && q_one(
            "SELECT 1 AS x FROM login_events WHERE ip = ? AND reason = 'ip_blocked' AND created_at > DATE_SUB(NOW(), INTERVAL 10 MINUTE)",
            [$ip]
        )) return;

        $client = request_body()['client'] ?? [];
        $tz = is_string($client['tz'] ?? null) && preg_match('#^[A-Za-z0-9_+\-/]{1,64}$#', $client['tz']) ? $client['tz'] : null;
        $lang = is_string($client['lang'] ?? null) && preg_match('/^[A-Za-z0-9\-]{1,35}$/', $client['lang']) ? $client['lang'] : null;

        q('INSERT INTO login_events (user_id, method, success, reason, ip, country, user_agent, browser_tz, browser_lang)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [
            $userId, $method, $success ? 1 : 0, $reason, $ip, ip_to_country($ip),
            str_cut((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 400) ?: null, $tz, $lang,
        ]);
    } catch (Throwable $e) {
        error_log('[activity] ' . $e->getMessage()); // logging must never block a sign-in
    }
}

function purge_old_login_events(): void
{
    q('DELETE FROM login_events WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)', [LOGIN_EVENTS_KEEP_DAYS]);
}

/** True for addresses inside a home or office network (and the PC itself). */
function ip_is_private(string $ip): bool
{
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
}

/** Two-letter country code from the offline table, or null (unknown, private, or no table yet). */
function ip_to_country(string $ip): ?string
{
    if (ip_is_private($ip)) return null;
    $bin = @inet_pton($ip);
    if ($bin === false) return null;
    if (strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) $bin = substr($bin, 12); // ::ffff:1.2.3.4
    $v6 = strlen($bin) === 16 ? 1 : 0;
    $row = q_one('SELECT ip_end, country FROM ip_country WHERE v6 = ? AND ip_start <= ? ORDER BY ip_start DESC LIMIT 1', [$v6, $bin]);
    return $row && strcmp($bin, $row['ip_end']) <= 0 && $row['country'] !== 'ZZ' ? $row['country'] : null;
}

/** "Chrome on Android", phone/tablet/desktop, from a user agent. Rough on purpose. */
function describe_device(?string $ua): array
{
    $ua = (string) $ua;
    $os = match (true) {
        str_contains($ua, 'iPhone') => 'iPhone',
        str_contains($ua, 'iPad') => 'iPad',
        str_contains($ua, 'Android') => 'Android',
        str_contains($ua, 'CrOS') => 'ChromeOS',
        str_contains($ua, 'Windows') => 'Windows',
        str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh') => 'macOS',
        str_contains($ua, 'Linux') => 'Linux',
        default => null,
    };
    $browser = match (true) {
        str_contains($ua, 'Edg/') || str_contains($ua, 'EdgA/') || str_contains($ua, 'EdgiOS/') => 'Edge',
        str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
        str_contains($ua, 'SamsungBrowser/') => 'Samsung Internet',
        str_contains($ua, 'Firefox/') || str_contains($ua, 'FxiOS/') => 'Firefox',
        str_contains($ua, 'CriOS/') || str_contains($ua, 'Chrome/') => 'Chrome',
        str_contains($ua, 'Safari/') => 'Safari',
        str_contains($ua, 'curl/') || str_contains($ua, 'python') || str_contains($ua, 'Go-http') => 'Script',
        default => null,
    };
    $type = match (true) {
        $os === 'iPad' || (str_contains($ua, 'Android') && !str_contains($ua, 'Mobile')) => 'tablet',
        $os === 'iPhone' || str_contains($ua, 'Mobile') => 'phone',
        $os !== null => 'desktop',
        default => 'unknown',
    };
    $label = $browser && $os ? "$browser on $os" : ($browser ?? $os ?? 'Unknown device');
    return ['label' => $label, 'type' => $type];
}

/** An event or session row as the Users tab shows it. */
/** Which internet connection an IP belongs to: the IPv4 address, an IPv6 /64, or 'lan'. */
function network_key(string $ip): string
{
    if ($ip === '' || ip_is_private($ip)) return 'lan';
    $bin = @inet_pton($ip);
    if ($bin === false) return $ip;
    return strlen($bin) === 16 ? bin2hex(substr($bin, 0, 8)) : $ip;
}

function activity_place(?string $ip, ?string $country): array
{
    $ip = (string) $ip;
    return [
        'ip' => $ip,
        'country' => $country ?? ($ip !== '' ? ip_to_country($ip) : null),
        'local' => $ip !== '' && ip_is_private($ip),
    ];
}

/**
 * Downloads this month's DB-IP "IP to Country Lite" CSV (about 5 MB gzipped,
 * CC BY 4.0, no account) and swaps it in. Falls back to last month's file early
 * in the month. Returns the number of ranges loaded.
 */
function geoip_update(): int
{
    $tmp = tempnam(sys_get_temp_dir(), 'dbip');
    try {
        $got = null;
        foreach ([date('Y-m'), date('Y-m', strtotime('first day of last month'))] as $month) {
            $url = "https://download.db-ip.com/free/dbip-country-lite-$month.csv.gz";
            $fh = fopen($tmp, 'wb');
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 300, CURLOPT_FOLLOWLOCATION => false]);
            curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            fclose($fh);
            if ($status === 200 && filesize($tmp) > 100_000) { $got = $month; break; }
        }
        if (!$got) throw new RuntimeException('Could not download the DB-IP country file');

        q('DROP TABLE IF EXISTS ip_country_new');
        q('CREATE TABLE ip_country_new LIKE ip_country');
        $gz = gzopen($tmp, 'rb');
        $batch = [];
        $count = 0;
        $flush = function () use (&$batch) {
            if (!$batch) return;
            q('INSERT IGNORE INTO ip_country_new (v6, ip_start, ip_end, country) VALUES ' . implode(',', array_fill(0, count($batch) / 4, '(?, ?, ?, ?)')), $batch);
            $batch = [];
        };
        while (($line = gzgets($gz)) !== false) {
            $f = explode(",", trim($line)); // plain "start,end,CC" lines, no quoting
            if (count($f) < 3) continue;
            $a = @inet_pton($f[0]);
            $b = @inet_pton($f[1]);
            if ($a === false || $b === false || strlen($a) !== strlen($b) || !preg_match('/^[A-Z]{2}$/', $f[2])) continue;
            array_push($batch, strlen($a) === 16 ? 1 : 0, $a, $b, $f[2]);
            $count++;
            if (count($batch) >= 4000) $flush();
        }
        $flush();
        gzclose($gz);
        if ($count < 10_000) throw new RuntimeException("The DB-IP file looks incomplete ($count ranges)");

        q('RENAME TABLE ip_country TO ip_country_old, ip_country_new TO ip_country');
        q('DROP TABLE ip_country_old');
        cached('geoip:updated', GEOIP_REFRESH_SEC, fn () => $got); // remembered for geoip_update_if_due()
        return $count;
    } finally {
        @unlink($tmp);
    }
}

/** Called by the sync job: loads the table when it's empty or a month old. */
function geoip_update_if_due(): ?int
{
    $fresh = q_one("SELECT 1 AS x FROM api_cache WHERE cache_key = ? AND expires_at > NOW()", [cache_key('geoip:updated')]);
    if ($fresh && q_one('SELECT 1 AS x FROM ip_country LIMIT 1')) return null;
    return geoip_update();
}
