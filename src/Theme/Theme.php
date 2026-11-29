<?php

declare(strict_types=1);

namespace DomainSolutions\Theme;

final class Theme
{
    public const COOKIE = 'ds_theme';
    public const LOCALE_COOKIE = 'ds_locale';
    public const VALUES = ['system', 'light', 'dark'];

    public function __construct(private string $default = 'system', private ?string $cookie = null)
    {
        if (!in_array($this->default, self::VALUES, true)) {
            $this->default = 'system';
        }
    }

    public function current(): string
    {
        if (is_string($this->cookie) && in_array($this->cookie, self::VALUES, true)) {
            return $this->cookie;
        }

        return $this->default;
    }

    public function dataTheme(): string
    {
        return $this->current();
    }

    public function isDark(): bool
    {
        return $this->current() === 'dark';
    }

    public static function isValid(string $value): bool
    {
        return in_array($value, self::VALUES, true);
    }
}
