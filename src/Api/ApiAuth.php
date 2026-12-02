<?php

declare(strict_types=1);

namespace DomainSolutions\Api;

use DomainSolutions\Net\IpMatcher;
use DomainSolutions\Settings\SettingsRepository;

final class ApiAuth
{
    public function __construct(
        private ApiKeyRepository $keys,
        private ApiRateLimiter $limiter,
        private SettingsRepository $settings
    ) {
    }

    /**
     * @param array<string, string> $headers Lower-cased header names.
     * @return array{key: array<string, mixed>, client_ip: string, rate_limit: int}
     */
    public function requireKey(array $headers, string $clientIp): array
    {
        if (!$this->settings->bool('api_enabled', false)) {
            throw new ApiException(403, 'api_disabled', 'The API is disabled. An administrator must enable it under API access.');
        }

        $secret = self::secretFrom($headers);
        if ($secret === null) {
            throw new ApiException(401, 'missing_key', 'Send the API key as "Authorization: Bearer <key>" or in the "X-API-Key" header.');
        }

        $key = $this->keys->authenticate($secret);
        if ($key === null) {
            throw new ApiException(401, 'invalid_key', 'The API key is invalid, revoked or disabled.');
        }

        $allowedIps = (string) ($key['allowed_ips'] ?? '');
        if (!IpMatcher::matches($clientIp, $allowedIps)) {
            throw new ApiException(403, 'ip_not_allowed', 'This API key is not allowed from ' . $clientIp . '.');
        }

        $limit = max(0, $this->settings->int('api_rate_limit_per_minute', 120));
        if ($this->limiter->tooMany((int) $key['id'], $limit)) {
            throw new ApiException(429, 'rate_limited', 'The limit of ' . $limit . ' requests per minute was exceeded for this key.');
        }

        return ['key' => $key, 'client_ip' => $clientIp, 'rate_limit' => $limit];
    }

    /**
     * @param array<string, string> $headers
     */
    public static function secretFrom(array $headers): ?string
    {
        $authorization = $headers['authorization'] ?? '';
        if (is_string($authorization) && preg_match('/^Bearer\s+(\S+)$/i', trim($authorization), $match) === 1) {
            return $match[1];
        }

        $key = $headers['x-api-key'] ?? '';
        if (is_string($key) && trim($key) !== '') {
            return trim($key);
        }

        return null;
    }
}
