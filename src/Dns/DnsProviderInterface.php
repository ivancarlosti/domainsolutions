<?php

declare(strict_types=1);

namespace DomainSolutions\Dns;

interface DnsProviderInterface
{
    public function upsert(string $zoneId, string $fqdn, string $type, string $value, int $ttl): void;

    public function delete(string $zoneId, string $fqdn, string $type, string $value, int $ttl): void;

    public function test(string $zoneId): void;
}
