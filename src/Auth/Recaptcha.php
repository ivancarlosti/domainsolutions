<?php

declare(strict_types=1);

namespace DomainSolutions\Auth;

use DomainSolutions\Http\HttpClientInterface;

/**
 * Google reCAPTCHA v3 verification for the account sign-in form.
 *
 * Both keys are optional. When either is empty the captcha is disabled and
 * {@see self::fromEnv()} returns null, so callers can skip the check entirely.
 */
final class Recaptcha
{
    public const VERIFY_URL = 'https://www.google.com/recaptcha/api/siteverify';

    /** reCAPTCHA v3 returns a score from 0.0 (bot) to 1.0 (human). */
    public const MIN_SCORE = 0.5;

    public function __construct(
        private HttpClientInterface $http,
        private string $secret,
        private string $siteKey
    ) {
    }

    public static function fromEnv(HttpClientInterface $http): ?self
    {
        $siteKey = AuthConfig::captchaSiteKey();
        $secret = AuthConfig::captchaSecret();
        if ($siteKey === '' || $secret === '') {
            return null;
        }

        return new self($http, $secret, $siteKey);
    }

    public function siteKey(): string
    {
        return $this->siteKey;
    }

    /**
     * Verify a client token. Network failures are treated as a failed check:
     * the caller counts the attempt and asks the visitor to try again.
     */
    public function verify(?string $token, string $ip): bool
    {
        $token = is_string($token) ? trim($token) : '';
        if ($token === '') {
            return false;
        }

        $response = $this->http->request('POST', self::VERIFY_URL, [
            'form' => [
                'secret' => $this->secret,
                'response' => $token,
                'remoteip' => $ip,
            ],
            'timeout' => 10,
            'retries' => 1,
        ]);

        if (!$response->successful()) {
            error_log('[domain-solutions] reCAPTCHA verification failed with HTTP ' . $response->status . '.');

            return false;
        }

        $data = $response->json();
        if (!is_array($data) || !($data['success'] ?? false)) {
            return false;
        }

        // v2 responses have no score; only enforce the threshold when present.
        if (isset($data['score']) && is_numeric($data['score']) && (float) $data['score'] < self::MIN_SCORE) {
            error_log('[domain-solutions] reCAPTCHA score below threshold: ' . (string) $data['score']);

            return false;
        }

        return true;
    }
}
