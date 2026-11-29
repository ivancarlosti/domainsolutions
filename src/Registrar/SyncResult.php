<?php

declare(strict_types=1);

namespace DomainSolutions\Registrar;

final class SyncResult
{
    public function __construct(
        public readonly string $provider,
        public readonly bool $ok,
        public readonly bool $skipped,
        public readonly int $count,
        public readonly int $missingExpiry,
        public readonly int $durationMs,
        public readonly string $error = ''
    ) {
    }

    public static function success(string $provider, int $count, int $missingExpiry, int $durationMs): self
    {
        return new self($provider, true, false, $count, $missingExpiry, $durationMs);
    }

    public static function skipped(string $provider, string $reason): self
    {
        return new self($provider, false, true, 0, 0, 0, $reason);
    }

    public static function failure(string $provider, string $error, int $durationMs = 0): self
    {
        return new self($provider, false, false, 0, 0, $durationMs, $error);
    }
}
