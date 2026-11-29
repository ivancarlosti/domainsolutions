<?php

declare(strict_types=1);

namespace DomainSolutions\Ddns;

final class ApprovedFqdn
{
    /**
     * @return list<string>
     */
    public static function patterns(string $raw): array
    {
        $patterns = preg_split('/[\s,;]+/', strtolower(trim($raw)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $clean = [];
        foreach ($patterns as $pattern) {
            $pattern = rtrim(trim($pattern), '.');
            if ($pattern !== '') {
                $clean[] = $pattern;
            }
        }

        return array_values(array_unique($clean));
    }

    /**
     * Suggest a hostname that the configured patterns accept, for use as a form
     * placeholder. Wildcards are shown as a concrete example below the base.
     */
    public static function exampleHostname(string $raw): ?string
    {
        $patterns = self::patterns($raw);

        foreach ($patterns as $pattern) {
            if (!str_starts_with($pattern, '*.') || strlen($pattern) <= 2) {
                continue;
            }
            $base = substr($pattern, 2);
            if (self::normalizeHostname($base) !== null) {
                return 'host.' . $base;
            }
        }

        foreach ($patterns as $pattern) {
            if (self::normalizeHostname($pattern) !== null) {
                return $pattern;
            }
        }

        return null;
    }

    public static function matches(string $fqdn, string $raw): bool
    {
        $fqdn = rtrim(strtolower(trim($fqdn)), '.');
        if ($fqdn === '') {
            return false;
        }

        foreach (self::patterns($raw) as $pattern) {
            if (str_starts_with($pattern, '*.')) {
                $base = substr($pattern, 2);
                if ($base !== '' && preg_match('/^.+\.' . preg_quote($base, '/') . '$/', $fqdn) === 1) {
                    return true;
                }
                continue;
            }

            if ($fqdn === $pattern) {
                return true;
            }
        }

        return false;
    }

    public static function normalizeHostname(string $hostname): ?string
    {
        $hostname = strtolower(trim($hostname));
        $hostname = rtrim($hostname, '.');
        if ($hostname === '' || strlen($hostname) > 253) {
            return null;
        }

        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($hostname, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($ascii) && $ascii !== '') {
                $hostname = strtolower($ascii);
            }
        }

        if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $hostname)) {
            return null;
        }

        return $hostname;
    }
}
