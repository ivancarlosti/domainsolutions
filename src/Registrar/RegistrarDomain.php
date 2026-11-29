<?php

declare(strict_types=1);

namespace DomainSolutions\Registrar;

use DateTimeImmutable;

final class RegistrarDomain
{
    /**
     * @param list<string> $registryStatuses
     * @param list<string> $nameservers
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $account,
        public readonly string $domain,
        public readonly ?string $providerDomainId,
        public readonly DomainStatus $status,
        public readonly ?string $providerStatus,
        public readonly array $registryStatuses,
        public readonly ?string $renewalMode,
        public readonly ?DateTimeImmutable $expiresAt,
        public readonly ?DateTimeImmutable $renewalAt,
        public readonly ?bool $autoRenew,
        public readonly ?bool $locked,
        public readonly array $nameservers
    ) {
    }
}
