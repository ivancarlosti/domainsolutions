<?php

declare(strict_types=1);

namespace DomainSolutions\Tools;

final class ToolResult
{
    /**
     * @param array<string, mixed> $summary
     * @param array<string, mixed> $data
     * @param list<array<string, mixed>> $records
     * @param array{code: string, message: string}|null $error
     */
    public function __construct(
        public readonly string $tool,
        public readonly string $target,
        public readonly array $summary = [],
        public readonly array $data = [],
        public readonly array $records = [],
        public readonly string $raw = '',
        public readonly ?array $error = null,
        public readonly int $durationMs = 0
    ) {
    }

    public function ok(): bool
    {
        return $this->error === null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'tool' => $this->tool,
            'target' => $this->target,
            'ok' => $this->ok(),
            'summary' => $this->summary,
            'data' => $this->data,
            'records' => $this->records,
            'raw' => $this->raw,
            'error' => $this->error,
            'duration_ms' => $this->durationMs,
        ];
    }

    public static function failure(string $tool, string $target, string $code, string $message, int $durationMs = 0): self
    {
        return new self($tool, $target, [], [], [], '', ['code' => $code, 'message' => $message], $durationMs);
    }
}
