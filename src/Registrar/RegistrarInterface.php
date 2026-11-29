<?php

declare(strict_types=1);

namespace DomainSolutions\Registrar;

interface RegistrarInterface
{
    public function id(): string;

    public function account(): string;

    public function capabilities(): RegistrarCapabilities;

    public function configured(): bool;

    /**
     * @return list<RegistrarDomain>
     */
    public function fetchDomains(): array;
}
