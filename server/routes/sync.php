<?php
declare(strict_types=1);

/** @var Router $router */

// GET /api/sync — linked accounts, queue counts and failed items
$router->get('/sync', function (array $params, array $user) {
    json_response(sync_status($user['id']));
});

// POST /api/sync/{provider}/connect — returns the provider's consent URL
$router->post('/sync/{provider}/connect', function (array $params, array $user) {
    json_response(['url' => oauth_authorize_url(parse_provider($params['provider']))]);
});

// POST /api/sync/{provider}/callback — body { code, state } from /auth/{provider}/callback
$router->post('/sync/{provider}/callback', function (array $params, array $user) {
    $provider = parse_provider($params['provider']);
    $body = request_body();
    $code = is_string($body['code'] ?? null) ? $body['code'] : '';
    $state = is_string($body['state'] ?? null) ? $body['state'] : '';
    if ($code === '' || $state === '') throw new HttpError(400, 'Missing code or state');
    json_response(oauth_complete($user['id'], $provider, $code, $state));
});

// DELETE /api/sync/{provider} — unlink (queued items stay and go out if you reconnect)
$router->delete('/sync/{provider}', function (array $params, array $user) {
    oauth_disconnect($user['id'], parse_provider($params['provider']));
    no_content();
});

// POST /api/sync/{provider}/send-all — queue your whole anime list for AniList or MyAnimeList (both must be linked)
$router->post('/sync/{provider}/send-all', function (array $params, array $user) {
    $provider = parse_provider($params['provider']);
    if ($provider === 'trakt') throw new HttpError(400, 'Only for AniList and MyAnimeList');
    if (!provider_linked($user['id'], 'anilist') || !provider_linked($user['id'], 'mal')) {
        throw new HttpError(400, 'Link both AniList and MyAnimeList first');
    }
    json_response(['queued' => queue_all_anime($user['id'], $provider)]);
});

// POST /api/sync/run — send your queue now; imports and daily pulls are left to the worker
$router->post('/sync/run', function (array $params, array $user) {
    set_time_limit(120);
    q('UPDATE sync_queue SET next_try = NOW() WHERE user_id = ? AND stuck = 0', [$user['id']]);
    $result = run_sync($user['id'], pull: false);
    json_response(['busy' => !empty($result['busy']), 'status' => sync_status($user['id'])]);
});

// POST /api/sync/pull — have the worker pull from both services on its next run
$router->post('/sync/pull', function (array $params, array $user) {
    q('UPDATE oauth_tokens SET pulled_at = NULL WHERE user_id = ?', [$user['id']]);
    no_content();
});

// POST /api/sync/queue/{id}/retry — try a failed item again now
$router->post('/sync/queue/{id}/retry', function (array $params, array $user) {
    q('UPDATE sync_queue SET stuck = 0, next_try = NOW() WHERE id = ? AND user_id = ?', [(int) $params['id'], $user['id']]);
    no_content();
});

// DELETE /api/sync/queue/{id} — drop an item that will never go through
$router->delete('/sync/queue/{id}', function (array $params, array $user) {
    q('DELETE FROM sync_queue WHERE id = ? AND user_id = ?', [(int) $params['id'], $user['id']]);
    no_content();
});
