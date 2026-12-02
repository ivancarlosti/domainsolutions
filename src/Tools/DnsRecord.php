<?php

declare(strict_types=1);

namespace DomainSolutions\Tools;

final class DnsRecord
{
    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly ?int $ttl,
        public readonly string $value
    ) {
    }

    /**
     * @return array{name: string, type: string, ttl: int|null, value: string}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'type' => $this->type,
            'ttl' => $this->ttl,
            'value' => $this->value,
        ];
    }
}
