<?php

declare(strict_types=1);

namespace DomainSolutions\Support;

final class Logger
{
    /**
     * @param array<string, mixed> $context
     */
    public static function log(string $level, string $message, array $context = []): void
    {
        $payload = [
            'level' => $level,
            'message' => $message,
            'context' => self::redact($context),
            'time' => gmdate('c'),
        ];
        error_log('[domain-solutions] ' . json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public static function redact(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $clean = [];
        foreach ($value as $key => $item) {
            $normalized = strtolower((string) $key);
            if (preg_match('/(password|passwd|secret|token|api[_-]?key|authorization|credential)/', $normalized)) {
                $clean[$key] = '[redacted]';
                continue;
            }
            $clean[$key] = is_array($item) ? self::redact($item) : $item;
        }

        return $clean;
    }
}
