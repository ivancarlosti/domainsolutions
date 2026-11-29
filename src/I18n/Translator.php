<?php

declare(strict_types=1);

namespace DomainSolutions\I18n;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use NumberFormatter;
use RuntimeException;

final class Translator
{
    /** @var array<string, array{label: string, dir: string}> */
    public const SUPPORTED = [
        'en-US' => ['label' => 'English', 'dir' => 'ltr'],
        'pt-BR' => ['label' => 'Português', 'dir' => 'ltr'],
        'es-ES' => ['label' => 'Español', 'dir' => 'ltr'],
        'fr-FR' => ['label' => 'Français', 'dir' => 'ltr'],
        'zh-CN' => ['label' => '中文', 'dir' => 'ltr'],
        'hi-IN' => ['label' => 'हिन्दी', 'dir' => 'ltr'],
        'ar-SA' => ['label' => 'العربية', 'dir' => 'rtl'],
    ];

    private const FALLBACK = 'en-US';

    /** @var array<string, array<string, string>> */
    private array $catalogs = [];

    public function __construct(private string $locale, private string $path)
    {
        if (!isset(self::SUPPORTED[$locale])) {
            $this->locale = self::FALLBACK;
        }
    }

    public function locale(): string
    {
        return $this->locale;
    }

    public function dir(): string
    {
        return self::SUPPORTED[$this->locale]['dir'] ?? 'ltr';
    }

    public function htmlLang(): string
    {
        return strtolower($this->locale);
    }

    public function label(): string
    {
        return self::SUPPORTED[$this->locale]['label'] ?? $this->locale;
    }

    /**
     * @param array<string, scalar> $replace
     */
    public function t(string $key, array $replace = []): string
    {
        $value = $this->catalog($this->locale)[$key]
            ?? $this->catalog(self::FALLBACK)[$key]
            ?? $key;

        foreach ($replace as $name => $replacement) {
            $value = str_replace('{' . $name . '}', (string) $replacement, $value);
        }

        return $value;
    }

    public function has(string $key): bool
    {
        return isset($this->catalog($this->locale)[$key]);
    }

    /**
     * @return array<string, string>
     */
    public function catalog(string $locale): array
    {
        if (isset($this->catalogs[$locale])) {
            return $this->catalogs[$locale];
        }

        $file = rtrim($this->path, '/') . '/' . $locale . '.json';
        if (!is_file($file)) {
            return $this->catalogs[$locale] = [];
        }

        $decoded = json_decode((string) file_get_contents($file), true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Invalid translation catalog: ' . $file);
        }

        return $this->catalogs[$locale] = $decoded;
    }

    public function formatDate(mixed $value, bool $withTime = true): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        try {
            $date = $value instanceof DateTimeInterface
                ? DateTimeImmutable::createFromInterface($value)
                : new DateTimeImmutable((string) $value, new DateTimeZone('UTC'));
            $date = $date->setTimezone(new DateTimeZone(APP_TIMEZONE));
        } catch (\Throwable) {
            return (string) $value;
        }

        if (class_exists(IntlDateFormatter::class)) {
            $formatter = new \IntlDateFormatter(
                $this->locale,
                \IntlDateFormatter::MEDIUM,
                $withTime ? \IntlDateFormatter::SHORT : \IntlDateFormatter::NONE,
                APP_TIMEZONE,
                \IntlDateFormatter::GREGORIAN
            );
            $formatted = $formatter->format($date);
            if ($formatted !== false) {
                return $formatted;
            }
        }

        return $date->format($withTime ? 'Y-m-d H:i' : 'Y-m-d');
    }

    public function formatNumber(int|float $value): string
    {
        if (class_exists(NumberFormatter::class)) {
            $formatter = new NumberFormatter($this->locale, NumberFormatter::DECIMAL);
            $formatted = $formatter->format($value);
            if ($formatted !== false) {
                return $formatted;
            }
        }

        return (string) $value;
    }

    public static function negotiate(?string $requested, ?string $cookie, ?string $default, ?string $acceptLanguage = null): string
    {
        foreach ([$requested, $cookie] as $candidate) {
            if (is_string($candidate) && isset(self::SUPPORTED[$candidate])) {
                return $candidate;
            }
        }

        if (is_string($acceptLanguage) && $acceptLanguage !== '') {
            $accepted = [];
            foreach (explode(',', $acceptLanguage) as $part) {
                $bits = array_map('trim', explode(';', $part));
                $tag = $bits[0] ?? '';
                $quality = 1.0;
                foreach (array_slice($bits, 1) as $bit) {
                    if (str_starts_with($bit, 'q=')) {
                        $quality = (float) substr($bit, 2);
                    }
                }
                $accepted[] = ['tag' => $tag, 'q' => $quality];
            }
            usort($accepted, static fn (array $a, array $b): int => $b['q'] <=> $a['q']);
            foreach ($accepted as $item) {
                if (isset(self::SUPPORTED[$item['tag']])) {
                    return $item['tag'];
                }
                $base = strtolower(explode('-', $item['tag'])[0]);
                foreach (array_keys(self::SUPPORTED) as $supported) {
                    if (strtolower(explode('-', $supported)[0]) === $base) {
                        return $supported;
                    }
                }
            }
        }

        if (is_string($default) && isset(self::SUPPORTED[$default])) {
            return $default;
        }

        return self::FALLBACK;
    }
}
