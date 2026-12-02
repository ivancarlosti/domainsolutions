<?php

declare(strict_types=1);

namespace DomainSolutions\Net;

/**
 * IPv4/IPv6 allow-list matcher.
 *
 * A rule is a plain address ("203.0.113.10") or a CIDR range
 * ("198.51.100.0/24", "2001:db8:abcd::/48"). Rules are separated by newlines,
 * commas, semicolons or spaces and may carry "#" comments so the examples from
 * the API settings page can be pasted verbatim.
 */
final class IpMatcher
{
    /**
     * @return array{rules: list<string>, errors: list<string>}
     */
    public static function normalize(string $list): array
    {
        $rules = [];
        $errors = [];
        foreach (self::split($list) as $raw) {
            $rule = self::canonical($raw);
            if ($rule === null) {
                $errors[] = $raw;
                continue;
            }
            $rules[] = $rule;
        }

        return ['rules' => array_values(array_unique($rules)), 'errors' => $errors];
    }

    public static function isValidList(string $list): bool
    {
        return self::normalize($list)['errors'] === [];
    }

    /**
     * An empty list allows every address.
     */
    public static function matches(string $ip, string $list): bool
    {
        if (trim($list) === '') {
            return true;
        }

        $candidates = self::candidates($ip);
        if ($candidates === []) {
            return false;
        }

        foreach (self::split($list) as $raw) {
            $rule = self::parseRule($raw);
            if ($rule === null) {
                continue;
            }
            foreach ($candidates as $packed) {
                if (self::inRange($packed, $rule[0], $rule[1])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public static function split(string $list): array
    {
        $tokens = [];
        foreach (preg_split('/[\r\n]+/', $list) ?: [] as $line) {
            $hash = strpos($line, '#');
            if ($hash !== false) {
                $line = substr($line, 0, $hash);
            }
            foreach (preg_split('/[\s,;]+/', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
                $token = trim($token);
                if ($token !== '') {
                    $tokens[] = $token;
                }
            }
        }

        return $tokens;
    }

    public static function canonical(string $rule): ?string
    {
        $parsed = self::parseRule($rule);
        if ($parsed === null) {
            return null;
        }

        [$packed, $prefix] = $parsed;
        $max = strlen($packed) === 4 ? 32 : 128;
        $address = (string) inet_ntop($packed);

        return $prefix === $max ? $address : $address . '/' . $prefix;
    }

    /**
     * @return array{0: string, 1: int}|null
     */
    private static function parseRule(string $rule): ?array
    {
        $rule = trim($rule);
        if ($rule === '' || substr_count($rule, '/') > 1) {
            return null;
        }

        $address = $rule;
        $prefix = null;
        $slash = strpos($rule, '/');
        if ($slash !== false) {
            $address = substr($rule, 0, $slash);
            $prefix = substr($rule, $slash + 1);
        }

        $packed = @inet_pton(self::stripZone($address));
        if ($packed === false) {
            return null;
        }

        $max = strlen($packed) === 4 ? 32 : 128;
        if ($prefix === null) {
            return [$packed, $max];
        }
        if ($prefix === '' || !ctype_digit($prefix)) {
            return null;
        }
        $value = (int) $prefix;
        if ($value < 0 || $value > $max) {
            return null;
        }

        return [$packed, $value];
    }

    /**
     * A client may reach us as an IPv4-mapped IPv6 address; try the embedded
     * IPv4 address as well so "127.0.0.0/8" keeps matching "::ffff:127.0.0.1".
     *
     * @return list<string>
     */
    private static function candidates(string $ip): array
    {
        $packed = @inet_pton(self::stripZone(trim($ip)));
        if ($packed === false) {
            return [];
        }

        $out = [$packed];
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            $out[] = substr($packed, 12);
        }

        return $out;
    }

    private static function inRange(string $packed, string $network, int $prefix): bool
    {
        if (strlen($packed) !== strlen($network)) {
            return false;
        }

        $bytes = intdiv($prefix, 8);
        $bits = $prefix % 8;
        if ($bytes > 0 && substr($packed, 0, $bytes) !== substr($network, 0, $bytes)) {
            return false;
        }
        if ($bits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $bits)) & 0xFF;

        return (ord($packed[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }

    public static function stripZone(string $ip): string
    {
        $percent = strpos($ip, '%');

        return $percent === false ? trim($ip) : trim(substr($ip, 0, $percent));
    }
}
