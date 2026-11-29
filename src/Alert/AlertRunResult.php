<?php

declare(strict_types=1);

namespace DomainSolutions\Alert;

final class AlertRunResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly bool $skipped,
        public readonly int $issues,
        public readonly int $due,
        public readonly int $sent,
        public readonly int $resolved,
        public readonly string $error = ''
    ) {
    }

    public static function skipped(string $reason): self
    {
        return new self(false, true, 0, 0, 0, 0, $reason);
    }

    public static function success(int $issues, int $sent, int $resolved): self
    {
        return new self(true, false, $issues, $sent, $sent, $resolved);
    }

    public static function failure(string $error, int $issues = 0, int $due = 0): self
    {
        return new self(false, false, $issues, $due, 0, 0, $error);
    }
}
