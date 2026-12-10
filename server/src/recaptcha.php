<?php
declare(strict_types=1);

// Invisible reCAPTCHA v3 on sign-in (Dean, 9 Dec 2026). Off until both keys are
// set in .env. The site key is public by design (the login page needs it); the
// secret stays here. Only the token goes to Google, not the username or the IP.

const RECAPTCHA_ACTION = 'login';

function recaptcha_site_key(): ?string
{
    $site = env('RECAPTCHA_SITE_KEY');
    return $site && env('RECAPTCHA_SECRET') ? $site : null;
}

/** Answers 403 unless the token is valid, for the login action, with a good enough score. */
function verify_recaptcha(mixed $token): void
{
    $secret = env('RECAPTCHA_SECRET');
    if (!$secret || !env('RECAPTCHA_SITE_KEY')) return; // not configured: off
    if (!is_string($token) || $token === '' || strlen($token) > 4000) {
        throw new HttpError(403, 'Security check missing. Reload the page and try again.');
    }
    [$status, $body] = http_request('recaptcha', 'POST', 'https://www.google.com/recaptcha/api/siteverify',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['secret' => $secret, 'response' => $token]));
    $r = json_decode($body, true);
    if ($status !== 200 || !is_array($r)) throw new UpstreamError('recaptcha', $status);

    $min = (float) (env('RECAPTCHA_MIN_SCORE') ?: '0.5');
    if (empty($r['success']) || ($r['action'] ?? '') !== RECAPTCHA_ACTION || (float) ($r['score'] ?? 0) < $min) {
        error_log('[recaptcha] refused: ' . json_encode(['success' => $r['success'] ?? null, 'score' => $r['score'] ?? null, 'action' => $r['action'] ?? null, 'errors' => $r['error-codes'] ?? null]));
        throw new HttpError(403, 'The security check failed. Reload the page and try again.');
    }
}
