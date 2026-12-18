<?php
declare(strict_types=1);

// Linked accounts: OAuth code flow for AniList, Trakt and MyAnimeList, tokens in oauth_tokens.
// Client ids and secrets stay in .env; the browser only ever sees the authorize URL.

const SYNC_PROVIDERS = ['anilist', 'trakt', 'mal'];
const TRAKT_API = 'https://api.trakt.tv';
const TRAKT_AUTH = 'https://auth.trakt.tv'; // OAuth routes (authorize, token, revoke)
const TRAKT_REFRESH_AHEAD_SEC = 24 * 3600; // tokens last 7 days; refresh in the last day
const MAL_API = 'https://api.myanimelist.net/v2';
const MAL_AUTH = 'https://myanimelist.net/v1/oauth2'; // authorize, token
const MAL_REFRESH_AHEAD_SEC = 7 * 24 * 3600; // tokens last 31 days; refresh in the last week
const SYNC_USER_AGENT = 'Watchtower/1.0';

/** Raised by provider calls; $permanent = retrying will not help (unknown title, bad request). */
class SyncError extends RuntimeException
{
    public function __construct(string $message, public readonly bool $permanent = false, public readonly bool $auth = false)
    {
        parent::__construct($message);
    }
}

function provider_label(string $p): string
{
    return ['anilist' => 'AniList', 'trakt' => 'Trakt', 'mal' => 'MyAnimeList'][$p] ?? $p;
}

/**
 * Client credentials from .env. Trakt and MyAnimeList apps sign in with PKCE and need
 * no secret (a secret is sent when set: older Trakt apps, MAL "web" apps); AniList needs both.
 */
function oauth_client(string $provider): ?array
{
    $prefix = strtoupper($provider);
    $id = env("{$prefix}_CLIENT_ID");
    $secret = env("{$prefix}_CLIENT_SECRET");
    if (!$id) return null;
    if ($provider === 'anilist' && !$secret) return null;
    return ['id' => $id, 'secret' => $secret];
}

function base64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/** Must match the redirect URL registered with the provider exactly. */
function oauth_redirect_uri(string $provider): string
{
    $base = env('APP_URL');
    if (!$base) throw new HttpError(500, 'APP_URL is not set in .env');
    return rtrim($base, '/') . "/auth/$provider/callback";
}

function parse_provider(mixed $p): string
{
    if (!in_array($p, SYNC_PROVIDERS, true)) throw new HttpError(404, 'Unknown provider');
    return $p;
}

/** The provider's consent page; state is kept in the session and checked on return. */
function oauth_authorize_url(string $provider): string
{
    $client = oauth_client($provider) ?? throw new HttpError(400, provider_label($provider) . ' is not set up in .env yet');
    $state = bin2hex(random_bytes(16));
    $_SESSION['oauth_state'][$provider] = $state;
    $params = [
        'client_id' => $client['id'],
        'redirect_uri' => oauth_redirect_uri($provider),
        'response_type' => 'code',
        'state' => $state,
    ];
    if ($provider === 'trakt' || $provider === 'mal') {
        // PKCE: the verifier stays in the session. Trakt gets its S256 hash; MyAnimeList
        // only supports the "plain" method, so it gets the verifier itself.
        $verifier = base64url(random_bytes(48)); // 64 chars from A-Z a-z 0-9 - _
        $_SESSION['oauth_verifier'][$provider] = $verifier;
        $params['code_challenge'] = $provider === 'mal' ? $verifier : base64url(hash('sha256', $verifier, true));
        $params['code_challenge_method'] = $provider === 'mal' ? 'plain' : 'S256';
    }
    $base = [
        'anilist' => 'https://anilist.co/api/v2/oauth/authorize',
        'trakt' => TRAKT_AUTH . '/oauth/authorize',
        'mal' => MAL_AUTH . '/authorize',
    ][$provider];
    return $base . '?' . http_build_query($params);
}

/** POST to a token endpoint (JSON; form-encoded for MyAnimeList); returns the decoded token response. */
function oauth_token_request(string $provider, array $body): array
{
    $url = [
        'anilist' => 'https://anilist.co/api/v2/oauth/token',
        'trakt' => TRAKT_AUTH . '/oauth/token',
        'mal' => MAL_AUTH . '/token',
    ][$provider];
    $body = array_filter($body, fn ($v) => $v !== null); // no client_secret for PKCE apps
    $form = $provider === 'mal';
    [$status, $res] = http_request($provider, 'POST', $url, [
        'Content-Type: ' . ($form ? 'application/x-www-form-urlencoded' : 'application/json'),
        'Accept: application/json',
        'User-Agent: ' . SYNC_USER_AGENT,
    ], $form ? http_build_query($body) : json_encode($body));
    $data = json_decode($res, true);
    if ($status !== 200 || empty($data['access_token'])) {
        error_log("[$provider] token request failed ($status): " . substr((string) $res, 0, 300));
        throw new SyncError(provider_label($provider) . " refused the login (HTTP $status)", auth: true);
    }
    return $data;
}

function store_tokens(int $userId, string $provider, array $tok, ?string $username = null, ?string $externalId = null): void
{
    $expires = isset($tok['expires_in']) ? date('Y-m-d H:i:s', time() + (int) $tok['expires_in']) : null;
    q('INSERT INTO oauth_tokens (user_id, provider, access_token, refresh_token, expires_at, external_user, external_id)
       VALUES (?, ?, ?, ?, ?, ?, ?)
       ON DUPLICATE KEY UPDATE access_token = VALUES(access_token),
                               refresh_token = VALUES(refresh_token),
                               expires_at = VALUES(expires_at),
                               external_user = COALESCE(VALUES(external_user), external_user),
                               external_id = COALESCE(VALUES(external_id), external_id),
                               last_error = NULL',
      [$userId, $provider, $tok['access_token'], $tok['refresh_token'] ?? null, $expires, $username, $externalId]);
}

/** Finishes the connect: checks state, swaps the code for tokens, looks up the account name. */
function oauth_complete(int $userId, string $provider, string $code, string $state): array
{
    $expected = $_SESSION['oauth_state'][$provider] ?? null;
    $verifier = $_SESSION['oauth_verifier'][$provider] ?? null;
    unset($_SESSION['oauth_state'][$provider], $_SESSION['oauth_verifier'][$provider]);
    if (!$expected || !hash_equals($expected, $state)) {
        throw new HttpError(400, 'This connect link has expired. Start again from the Sync page.');
    }
    $client = oauth_client($provider) ?? throw new HttpError(400, provider_label($provider) . ' is not set up in .env');

    try {
        $tok = oauth_token_request($provider, [
            'grant_type' => 'authorization_code',
            'client_id' => $client['id'],
            'client_secret' => $client['secret'],
            'redirect_uri' => oauth_redirect_uri($provider),
            'code' => $code,
            'code_verifier' => $provider === 'anilist' ? null : $verifier,
        ]);
        if ($provider === 'anilist') {
            $viewer = anilist_auth($tok['access_token'], 'query { Viewer { id name } }')['Viewer'];
            $username = $viewer['name'];
            $externalId = (string) $viewer['id'];
        } elseif ($provider === 'mal') {
            $me = mal_call($tok['access_token'], 'GET', '/users/@me');
            $username = $me['name'] ?? null;
            $externalId = isset($me['id']) ? (string) $me['id'] : null;
        } else {
            $settings = trakt_call($tok['access_token'], 'GET', '/users/settings');
            $username = $settings['user']['username'] ?? null;
            $externalId = null;
        }
    } catch (SyncError $e) {
        throw new HttpError(502, $e->getMessage());
    }

    // A reconnect keeps the import dates, so it does not import everything again.
    store_tokens($userId, $provider, $tok, $username, $externalId);
    return ['provider' => $provider, 'username' => $username];
}

function oauth_disconnect(int $userId, string $provider): void
{
    $row = q_one('SELECT access_token FROM oauth_tokens WHERE user_id = ? AND provider = ?', [$userId, $provider]);
    if (!$row) return;
    if ($provider === 'trakt' && ($client = oauth_client('trakt'))) {
        try {
            http_request('trakt', 'POST', TRAKT_AUTH . '/oauth/revoke', [
                'Content-Type: application/json', 'User-Agent: ' . SYNC_USER_AGENT,
            ], json_encode(array_filter(['token' => $row['access_token'], 'client_id' => $client['id'], 'client_secret' => $client['secret']])));
        } catch (Throwable $e) {
            error_log('[trakt] revoke failed: ' . $e->getMessage()); // token is deleted locally either way
        }
    }
    // AniList and MyAnimeList have no revoke endpoint; remove the app in their settings if wanted.
    q('DELETE FROM oauth_tokens WHERE user_id = ? AND provider = ?', [$userId, $provider]);
}

/** The stored token row for a user, with Trakt and MAL refreshed ahead of expiry. Null when not connected. */
function provider_token(int $userId, string $provider, bool $forceRefresh = false): ?array
{
    $row = q_one('SELECT * FROM oauth_tokens WHERE user_id = ? AND provider = ?', [$userId, $provider]);
    if (!$row) return null;

    $expiresAt = $row['expires_at'] ? strtotime($row['expires_at']) : null;
    if ($provider === 'anilist') {
        // AniList tokens last a year and cannot be refreshed: reconnect when it runs out.
        if ($expiresAt && $expiresAt < time()) throw new SyncError('AniList login expired: reconnect AniList', auth: true);
        return $row;
    }

    $ahead = $provider === 'mal' ? MAL_REFRESH_AHEAD_SEC : TRAKT_REFRESH_AHEAD_SEC;
    if ($forceRefresh || ($expiresAt && $expiresAt - time() < $ahead)) {
        $label = provider_label($provider);
        $client = oauth_client($provider) ?? throw new SyncError("$label is not set up in .env", auth: true);
        if (!$row['refresh_token']) throw new SyncError("$label login expired: reconnect $label", auth: true);
        $tok = oauth_token_request($provider, array_filter([
            'grant_type' => 'refresh_token',
            'refresh_token' => $row['refresh_token'],
            'client_id' => $client['id'],
            'client_secret' => $client['secret'],
            'redirect_uri' => $provider === 'trakt' ? oauth_redirect_uri('trakt') : null,
        ], fn ($v) => $v !== null));
        store_tokens($userId, $provider, $tok); // refresh tokens may be single-use: always replace both
        $row = q_one('SELECT * FROM oauth_tokens WHERE user_id = ? AND provider = ?', [$userId, $provider]);
    }
    return $row;
}

// ---- provider calls (never cached: they are per user) ----

/** An authenticated AniList GraphQL call. A missing list entry comes back as null data, not an error. */
function anilist_auth(string $token, string $query, array $variables = []): array
{
    [$status, $body] = http_request('anilist', 'POST', ANILIST_ENDPOINT, [
        'Content-Type: application/json',
        'Accept: application/json',
        'Authorization: Bearer ' . $token,
    ], json_encode(['query' => $query, 'variables' => (object) $variables]));
    $data = json_decode($body, true);
    $err = $data['errors'][0] ?? null;
    $code = (int) ($err['status'] ?? $status);

    if ($status === 200 && !$err) return $data['data'] ?? [];
    if ($code === 404) return $data['data'] ?? [];
    if ($code === 401 || $code === 403 || ($err['message'] ?? '') === 'Invalid token') {
        throw new SyncError('AniList rejected the login: reconnect AniList', auth: true);
    }
    if ($code === 429) throw new SyncError('AniList rate limit, will retry');
    if ($code === 400) throw new SyncError('AniList: ' . ($err['message'] ?? 'bad request'), permanent: true);
    throw new SyncError('AniList error ' . $code . ($err['message'] ?? '' ? ': ' . $err['message'] : ''));
}

/** A Trakt API call with a given access token. */
function trakt_call(string $token, string $method, string $path, ?array $body = null): array
{
    $client = oauth_client('trakt') ?? throw new SyncError('Trakt is not set up in .env', auth: true);
    [$status, $res] = http_request('trakt', $method, TRAKT_API . $path, [
        'Content-Type: application/json',
        'Accept: application/json',
        'User-Agent: ' . SYNC_USER_AGENT,
        'trakt-api-version: 2',
        'trakt-api-key: ' . $client['id'],
        'Authorization: Bearer ' . $token,
    ], $body === null ? null : json_encode($body));

    if ($status >= 200 && $status < 300) return json_decode($res, true) ?? [];
    if ($status === 401 || $status === 403) throw new SyncError('Trakt rejected the login', auth: true);
    if ($status === 429 || $status >= 500) throw new SyncError("Trakt is busy or down (HTTP $status), will retry");
    throw new SyncError("Trakt refused the request (HTTP $status)", permanent: true);
}

/** Trakt call for a user: refreshes the token once and retries when Trakt says it is no longer valid. */
function trakt_user_call(int $userId, string $method, string $path, ?array $body = null): array
{
    $tok = provider_token($userId, 'trakt') ?? throw new SyncError('Trakt is not connected', auth: true);
    try {
        return trakt_call($tok['access_token'], $method, $path, $body);
    } catch (SyncError $e) {
        if (!$e->auth) throw $e;
        $tok = provider_token($userId, 'trakt', forceRefresh: true);
        return trakt_call($tok['access_token'], $method, $path, $body);
    }
}

/**
 * A MyAnimeList API v2 call. $path is relative to MAL_API, or a full api.myanimelist.net URL
 * (the paging.next links). PATCH/POST bodies are form-encoded, as MAL expects.
 */
function mal_call(string $token, string $method, string $path, ?array $form = null): array
{
    $url = str_starts_with($path, MAL_API . '/') ? $path : MAL_API . $path;
    [$status, $res] = http_request('mal', $method, $url, array_filter([
        $form === null ? null : 'Content-Type: application/x-www-form-urlencoded',
        'Accept: application/json',
        'User-Agent: ' . SYNC_USER_AGENT,
        'Authorization: Bearer ' . $token,
    ]), $form === null ? null : http_build_query($form));

    if ($status >= 200 && $status < 300) return json_decode($res, true) ?? [];
    if ($status === 401) throw new SyncError('MyAnimeList rejected the login', auth: true);
    if ($status === 404) throw new SyncError('MyAnimeList does not know this title', permanent: true);
    if ($status === 429 || $status >= 500 || $status === 403) {
        // MAL answers 403 when it throttles a client; treat it as temporary
        throw new SyncError("MyAnimeList is busy or down (HTTP $status), will retry");
    }
    throw new SyncError("MyAnimeList refused the request (HTTP $status)", permanent: true);
}

/** MAL call for a user: refreshes the token once and retries when MAL says it is no longer valid. */
function mal_user_call(int $userId, string $method, string $path, ?array $form = null): array
{
    $tok = provider_token($userId, 'mal') ?? throw new SyncError('MyAnimeList is not connected', auth: true);
    try {
        return mal_call($tok['access_token'], $method, $path, $form);
    } catch (SyncError $e) {
        if (!$e->auth) throw $e;
        $tok = provider_token($userId, 'mal', forceRefresh: true);
        return mal_call($tok['access_token'], $method, $path, $form);
    }
}
