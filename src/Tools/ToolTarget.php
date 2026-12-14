<?php

declare(strict_types=1);

namespace DomainSolutions\Tools;

use DomainSolutions\Net\IpMatcher;

final class ToolTarget
{
    private const DOMAIN = '/^(?=.{1,253}$)(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\.)+[a-z]{2,63}$/';

    public static function domain(string $value): string
    {
        $value = rtrim(strtolower(trim($value)), '.');
        if ($value === '' || strlen($value) > 253 || preg_match(self::DOMAIN, $value) !== 1) {
            throw new ToolException('invalid_target', 'Enter a valid domain name, for example example.com.');
        }

        return $value;
    }

    public static function ip(string $value): string
    {
        $value = IpMatcher::stripZone(trim($value));
        if (filter_var($value, FILTER_VALIDATE_IP) === false) {
            throw new ToolException('invalid_target', 'Enter a valid IPv4 or IPv6 address.');
        }

        return $value;
    }

    public static function host(string $value): string
    {
        $value = trim($value);
        $candidate = IpMatcher::stripZone($value);
        if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
            return $candidate;
        }

        return self::domain($value);
    }

    /**
     * @return string "domain:example.com", "ip:203.0.113.10" or "autnum:64500"
     */
    public static function rdapTarget(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            throw new ToolException('invalid_target', 'Enter a domain, an IP address or an AS number.');
        }
        if (preg_match('/^as(\d{1,10})$/i', $value, $match) === 1) {
            return 'autnum:' . $match[1];
        }

        $candidate = IpMatcher::stripZone($value);
        if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
            return 'ip:' . $candidate;
        }

        return 'domain:' . self::domain($value);
    }

    public static function port(mixed $value): int
    {
        $port = (int) $value;
        if ($port < 1 || $port > 65535) {
            throw new ToolException('invalid_request', 'Enter a port between 1 and 65535.');
        }

        return $port;
    }

    /**
     * Refuse addresses that turn the toolbox into an SSRF pivot: loopback,
     * link-local (which includes 169.254.169.254 cloud metadata) and the
     * unspecified address. RFC1918 LAN addresses stay reachable on purpose.
     */
    public static function isForbiddenAddress(string $ip): bool
    {
        return IpMatcher::matches($ip, '127.0.0.0/8, ::1/128, 0.0.0.0/32, ::/128, 169.254.0.0/16, fe80::/10');
    }

    public static function reverseName(string $ip): string
    {
        $packed = @inet_pton(IpMatcher::stripZone($ip));
        if ($packed === false) {
            throw new ToolException('invalid_target', 'Enter a valid IPv4 or IPv6 address.');
        }
        if (strlen($packed) === 4) {
            return implode('.', array_reverse(explode('.', (string) inet_ntop($packed)))) . '.in-addr.arpa';
        }

        return implode('.', array_reverse(str_split(bin2hex($packed)))) . '.ip6.arpa';
    }
}
