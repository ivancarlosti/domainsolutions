<?php

declare(strict_types=1);

namespace DomainSolutions\Tools;

final class DnsAnswer
{
    /**
     * @param list<DnsRecord> $records
     */
    public function __construct(
        public readonly array $records,
        public readonly bool $authenticated = false,
        public readonly int $status = 0,
        public readonly string $statusText = 'NOERROR',
        public readonly string $resolver = 'system'
    ) {
    }

    /**
     * @return array{records: list<array<string, mixed>>, authenticated: bool, status: int, status_text: string, resolver: string}
     */
    public function toArray(): array
    {
        return [
            'records' => array_map(static fn (DnsRecord $record): array => $record->toArray(), $this->records),
            'authenticated' => $this->authenticated,
            'status' => $this->status,
            'status_text' => $this->statusText,
            'resolver' => $this->resolver,
        ];
    }
}
