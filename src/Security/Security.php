<?php

declare(strict_types=1);

namespace DomainSolutions\Security;

final class Security
{
    private static ?string $nonce = null;

    public static function isHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }

        if (APP_URL !== '' && str_starts_with(strtolower(APP_URL), 'https://')) {
            return true;
        }

        $proto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '';
        if (is_string($proto) && strtolower($proto) === 'https') {
            $remote = $_SERVER['REMOTE_ADDR'] ?? '';
            $trusted = array_filter(array_map('trim', explode(',', (string) TRUSTED_PROXIES)));
            if ($trusted !== [] && in_array($remote, $trusted, true)) {
                return true;
            }
        }

        return false;
    }

    public static function nonce(): string
    {
        if (self::$nonce === null) {
            self::$nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
        }

        return self::$nonce;
    }

    public static function sendHeaders(bool $html = true): void
    {
        if (headers_sent()) {
            return;
        }

        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('X-Frame-Options: DENY');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        header('Cross-Origin-Opener-Policy: same-origin');

        if ($html) {
            $nonce = self::nonce();
            header(
                "Content-Security-Policy: default-src 'self'; base-uri 'self'; form-action 'self'; " .
                "frame-ancestors 'none'; object-src 'none'; img-src 'self' data:; " .
                "script-src 'self' 'nonce-{$nonce}'; style-src 'self'; connect-src 'self'"
            );
        }

        if (self::isHttps()) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }

    public static function clientIp(): string
    {
        $remote = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $trusted = array_filter(array_map('trim', explode(',', (string) TRUSTED_PROXIES)));
        if ($trusted === [] || !in_array($remote, $trusted, true)) {
            return $remote;
        }

        $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
        if (is_string($forwarded) && $forwarded !== '') {
            $first = trim(explode(',', $forwarded)[0]);
            if (filter_var($first, FILTER_VALIDATE_IP)) {
                return $first;
            }
        }

        return $remote;
    }
}
