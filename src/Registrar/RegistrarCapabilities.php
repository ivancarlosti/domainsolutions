<?php

declare(strict_types=1);

namespace DomainSolutions\Registrar;

final class RegistrarCapabilities
{
    public function __construct(
        public readonly bool $listDomains,
        public readonly bool $expiry,
        public readonly bool $autoRenew,
        public readonly bool $lock,
        public readonly bool $nameservers,
        public readonly bool $status,
        public readonly bool $beta = false
    ) {
    }

    public function supports(string $capability): bool
    {
        return match ($capability) {
            'expiry' => $this->expiry,
            'auto_renew' => $this->autoRenew,
            'lock' => $this->lock,
            'nameservers' => $this->nameservers,
            'status' => $this->status,
            default => false,
        };
    }

    /**
     * @return array<string, bool>
     */
    public function toArray(): array
    {
        return [
            'expiry' => $this->expiry,
            'auto_renew' => $this->autoRenew,
            'lock' => $this->lock,
            'nameservers' => $this->nameservers,
            'status' => $this->status,
        ];
    }
}
