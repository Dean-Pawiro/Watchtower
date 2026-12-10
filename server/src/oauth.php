<?php
declare(strict_types=1);

// Linked accounts: OAuth code flow for AniList and Trakt, tokens in oauth_tokens.
// Client ids and secrets stay in .env; the browser only ever sees the authorize URL.

const SYNC_PROVIDERS = ['anilist', 'trakt'];
const TRAKT_API = 'https://api.trakt.tv';
const TRAKT_AUTH = 'https://auth.trakt.tv'; // OAuth routes (authorize, token, revoke)
const TRAKT_REFRESH_AHEAD_SEC = 24 * 3600; // tokens last 7 days; refresh in the last day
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
    return $p === 'anilist' ? 'AniList' : 'Trakt';
}

/**
 * Client credentials from .env. Trakt apps sign in with PKCE and have no secret
 * (an older Trakt app with a secret still works); AniList needs both.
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
    if ($provider === 'trakt') {
        // PKCE: the verifier stays in the session; only its S256 hash goes to Trakt.
        $verifier = base64url(random_bytes(48)); // 64 chars from A-Z a-z 0-9 - _
        $_SESSION['oauth_verifier']['trakt'] = $verifier;
        $params['code_challenge'] = base64url(hash('sha256', $verifier, true));
        $params['code_challenge_method'] = 'S256';
    }
    $base = $provider === 'anilist' ? 'https://anilist.co/api/v2/oauth/authorize' : TRAKT_AUTH . '/oauth/authorize';
    return $base . '?' . http_build_query($params);
}

/** POST JSON to a token endpoint; returns the decoded token response. */
function oauth_token_request(string $provider, array $body): array
{
    $url = $provider === 'anilist' ? 'https://anilist.co/api/v2/oauth/token' : TRAKT_AUTH . '/oauth/token';
    $body = array_filter($body, fn ($v) => $v !== null); // no client_secret for PKCE apps
    [$status, $res] = http_request($provider, 'POST', $url, [
        'Content-Type: application/json',
        'Accept: application/json',
        'User-Agent: ' . SYNC_USER_AGENT,
    ], json_encode($body));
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
            'code_verifier' => $provider === 'trakt' ? $verifier : null,
        ]);
        if ($provider === 'anilist') {
            $viewer = anilist_auth($tok['access_token'], 'query { Viewer { id name } }')['Viewer'];
            $username = $viewer['name'];
            $externalId = (string) $viewer['id'];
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
    // AniList has no revoke endpoint; remove the app under AniList Settings > Apps if wanted.
    q('DELETE FROM oauth_tokens WHERE user_id = ? AND provider = ?', [$userId, $provider]);
}

/** The stored token row for a user, with Trakt refreshed ahead of expiry. Null when not connected. */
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

    if ($forceRefresh || ($expiresAt && $expiresAt - time() < TRAKT_REFRESH_AHEAD_SEC)) {
        $client = oauth_client('trakt') ?? throw new SyncError('Trakt is not set up in .env', auth: true);
        if (!$row['refresh_token']) throw new SyncError('Trakt login expired: reconnect Trakt', auth: true);
        $tok = oauth_token_request('trakt', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $row['refresh_token'],
            'client_id' => $client['id'],
            'client_secret' => $client['secret'],
            'redirect_uri' => oauth_redirect_uri('trakt'),
        ]);
        store_tokens($userId, 'trakt', $tok); // refresh tokens are single-use: always replace both
        $row = q_one('SELECT * FROM oauth_tokens WHERE user_id = ? AND provider = ?', [$userId, 'trakt']);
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
