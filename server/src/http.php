<?php
declare(strict_types=1);

/** An error whose message is safe to show the client. */
class HttpError extends RuntimeException
{
    public function __construct(public int $status, string $message)
    {
        parent::__construct($message);
    }
}

/** A failed call to TMDB or AniList; $upstreamStatus is 0 for network errors. */
class UpstreamError extends RuntimeException
{
    public function __construct(public string $source, public int $upstreamStatus, string $message = '')
    {
        parent::__construct($message ?: "$source responded with $upstreamStatus");
    }
}

function json_response(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function no_content(): never
{
    http_response_code(204);
    exit;
}

/** The decoded JSON request body (an empty array if there is none). */
function request_body(int $maxBytes = 100_000): array
{
    static $body = null;
    if ($body !== null) return $body;
    $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1) ?: '';
    if (strlen($raw) > $maxBytes) throw new HttpError(413, 'Request is too large');
    if ($raw === '') return $body = [];
    $type = $_SERVER['CONTENT_TYPE'] ?? '';
    if (!str_starts_with(strtolower($type), 'application/json')) {
        throw new HttpError(415, 'Send JSON');
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) throw new HttpError(400, 'Invalid JSON');
    return $body = $data;
}

/** Cuts a UTF-8 string to $max characters without needing mbstring. */
function str_cut(?string $s, int $max): ?string
{
    if ($s === null || $s === '') return $s;
    return preg_match('/^.{0,' . $max . '}/su', $s, $m) ? $m[0] : substr($s, 0, $max);
}

/**
 * curl errors worth a quick second try: DNS (6), refused (7), SSL handshake (35),
 * empty reply (52), send (55) and receive (56) failures. Timeouts (28) are not
 * retried, so a dead host costs one timeout, not three.
 */
const HTTP_RETRY_ERRNO = [6, 7, 35, 52, 55, 56];
const HTTP_RETRY_WAIT_MS = [300, 900]; // GET only: one wait per extra try

/**
 * Minimal curl wrapper for TMDB/AniList/Trakt. Returns [status, body].
 * Throws UpstreamError on network failure. A GET that drops its connection or
 * gets a 502/503/504 is tried again up to twice.
 */
function http_request(string $source, string $method, string $url, array $headers = [], ?string $body = null): array
{
    if (defined('HTTP_FAKE')) return (HTTP_FAKE)($source, $method, $url, $body); // tests/lib.php: nothing goes online
    $waits = $method === 'GET' ? HTTP_RETRY_WAIT_MS : [];
    for ($try = 0; ; $try++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_ENCODING => '',
        ]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $resBody = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);

        $retry = $resBody === false ? in_array($errno, HTTP_RETRY_ERRNO, true) : in_array($status, [502, 503, 504], true);
        if ($retry && isset($waits[$try])) {
            error_log("[http] $source retry " . ($try + 1) . ': ' . ($resBody === false ? $error : "HTTP $status"));
            usleep($waits[$try] * 1000);
            continue;
        }
        if ($resBody === false) {
            throw new UpstreamError($source, 0, "$source unreachable: $error");
        }
        return [$status, $resBody];
    }
}
