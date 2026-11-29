<?php

declare(strict_types=1);

namespace DomainSolutions\Support;

final class Env
{
    public static function get(string $key, ?string $default = null): ?string
    {
        $file = getenv($key . '_FILE');
        if (is_string($file) && $file !== '') {
            $value = @file_get_contents($file);
            if ($value !== false) {
                return trim($value);
            }
        }

        $value = getenv($key);

        return ($value === false || $value === '') ? $default : $value;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::get($key);
        if ($value === null) {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    public static function int(string $key, int $default): int
    {
        $value = self::get($key);

        return ($value !== null && is_numeric($value)) ? (int) $value : $default;
    }

    /**
     * @return list<string>
     */
    public static function csv(string $key, string $default = ''): array
    {
        $value = self::get($key, $default) ?? '';
        $parts = preg_split('/[\s,;]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_map('trim', $parts)));
    }
}
