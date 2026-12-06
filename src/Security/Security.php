<?php

declare(strict_types=1);

namespace DomainSolutions\Security;

use DomainSolutions\Auth\AuthConfig;
use DomainSolutions\Net\IpMatcher;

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
            $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
            if (self::trustsForwardedHeaders($remote, (string) TRUSTED_PROXIES, TRUSTED_PROXY_HOPS)) {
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
            $script = "'self' 'nonce-{$nonce}'";
            $connect = "'self'";
            $frame = "'self'";
            if (AuthConfig::captchaEnabled()) {
                // reCAPTCHA v3 loads its API from google.com/gstatic.com and keeps
                // the score badge in a Google-hosted iframe.
                $script .= ' https://www.google.com/recaptcha/ https://www.gstatic.com/recaptcha/';
                $connect .= ' https://www.google.com/recaptcha/';
                $frame .= ' https://www.google.com/recaptcha/ https://recaptcha.google.com/recaptcha/';
            }
            header(
                "Content-Security-Policy: default-src 'self'; base-uri 'self'; form-action 'self'; " .
                "frame-ancestors 'none'; object-src 'none'; img-src 'self' data:; " .
                "script-src {$script}; style-src 'self'; connect-src {$connect}; frame-src {$frame}"
            );
        }

        if (self::isHttps()) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }

    public static function clientIp(): string
    {
        return self::resolveClientIp($_SERVER, (string) TRUSTED_PROXIES, TRUSTED_PROXY_HOPS);
    }

    /**
     * Resolve the requesting client from a server array.
     *
     * With TRUSTED_PROXIES, forwarded headers are honoured only when the direct
     * peer is a trusted proxy. With TRUSTED_PROXY_HOPS, the last N forwarding
     * hops are trusted instead. In both modes X-Forwarded-For is read from right
     * to left, so a client cannot spoof its address by prepending entries.
     *
     * @param array<string, mixed> $server
     */
    public static function resolveClientIp(array $server, string $trustedProxies, int $trustedHops = 0): string
    {
        $remote = trim((string) ($server['REMOTE_ADDR'] ?? ''));
        if ($remote === '') {
            $remote = '0.0.0.0';
        }

        $trustedProxies = trim($trustedProxies);
        $useIps = $trustedProxies !== '';
        $useHops = !$useIps && $trustedHops > 0;
        if (!$useIps && !$useHops) {
            return $remote;
        }
        if ($useIps && !IpMatcher::matches($remote, $trustedProxies)) {
            return $remote;
        }

        $forwarded = $server['HTTP_X_FORWARDED_FOR'] ?? '';
        if (is_string($forwarded) && trim($forwarded) !== '') {
            $hops = array_reverse(array_map('trim', explode(',', $forwarded)));

            if ($useIps) {
                foreach ($hops as $hop) {
                    $ip = IpMatcher::canonical($hop);
                    if ($ip === null || IpMatcher::matches($ip, $trustedProxies)) {
                        continue;
                    }

                    return $ip;
                }
            } else {
                // The direct peer is the first trusted hop and the rightmost
                // X-Forwarded-For entry is the second. With N=1 the rightmost
                // entry is the client; with N=2 it is another proxy and the
                // next entry is the client. Fail closed when the header has
                // fewer entries than the configured trust depth.
                if (count($hops) < $trustedHops) {
                    return $remote;
                }
                $ip = IpMatcher::canonical($hops[$trustedHops - 1]);
                if ($ip !== null) {
                    return $ip;
                }

                return $remote;
            }
        }

        // Some proxies only set X-Real-IP, so use it as a fallback when the
        // trust depth is unambiguous (a trusted peer or a single hop).
        $real = $server['HTTP_X_REAL_IP'] ?? '';
        if (($useIps || $trustedHops === 1)
            && is_string($real)
            && ($ip = IpMatcher::canonical(trim($real))) !== null
        ) {
            return $ip;
        }

        return $remote;
    }

    private static function trustsForwardedHeaders(string $remote, string $trustedProxies, int $trustedHops): bool
    {
        $trustedProxies = trim($trustedProxies);
        if ($trustedProxies !== '') {
            return IpMatcher::matches($remote, $trustedProxies);
        }

        return $trustedHops > 0;
    }
}
