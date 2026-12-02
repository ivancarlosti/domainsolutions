<?php

declare(strict_types=1);

namespace DomainSolutions\Tools;

interface DnsResolverInterface
{
    public function query(string $name, string $type): DnsAnswer;
}
