<?php

declare(strict_types=1);

namespace DomainSolutions\Alert;

final class AlertIssue
{
    /**
     * @param array<string, scalar|null> $context
     */
    public function __construct(
        public readonly string $key,
        public readonly string $kind,
        public readonly string $severity,
        public readonly string $subject,
        public readonly array $context
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'kind' => $this->kind,
            'severity' => $this->severity,
            'subject' => $this->subject,
            'context' => $this->context,
        ];
    }
}
