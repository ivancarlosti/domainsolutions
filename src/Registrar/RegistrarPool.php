<?php

declare(strict_types=1);

namespace DomainSolutions\Registrar;

use DomainSolutions\Dns\AwsCredentialsRepository;
use DomainSolutions\Http\CurlHttpClient;
use DomainSolutions\Http\HttpClientInterface;
use DomainSolutions\Tools\RdapClient;

final class RegistrarPool
{
    /** @var array<string, RegistrarInterface> */
    private array $registrars;

    /**
     * @param array<string, RegistrarInterface>|null $registrars
     */
    public function __construct(
        ?array $registrars = null,
        ?AwsCredentialsRepository $awsCredentials = null,
        ?RegistrarRepository $repository = null,
        int $nicBrLookupDelaySeconds = NicBrRegistrar::DEFAULT_LOOKUP_DELAY_SECONDS,
        ?HttpClientInterface $http = null,
        ?RdapClient $rdap = null
    ) {
        if ($registrars !== null) {
            $this->registrars = $registrars;
            return;
        }

        $http ??= new CurlHttpClient(REGISTRAR_TIMEOUT);
        $this->registrars = [
            'enom' => new EnomRegistrar($http),
            'opensrs' => new OpenSrsRegistrar($http),
            'openprovider' => new OpenProviderRegistrar($http),
            '101domain' => new Domain101Registrar($http),
            'aws' => new AwsRoute53DomainsRegistrar($http, $awsCredentials),
        ];
        if ($repository !== null) {
            // Registro.br has no list API; entries are added manually and verified
            // through RDAP.
            $this->registrars['nicbr'] = new NicBrRegistrar(
                $repository,
                $rdap ?? new RdapClient($http),
                $nicBrLookupDelaySeconds
            );
        }
    }

    /**
     * @return array<string, RegistrarInterface>
     */
    public function all(): array
    {
        return $this->registrars;
    }

    /**
     * @return array<string, RegistrarInterface>
     */
    public function configured(): array
    {
        return array_filter($this->registrars, static fn (RegistrarInterface $r): bool => $r->configured());
    }

    public function get(string $id): ?RegistrarInterface
    {
        return $this->registrars[$id] ?? null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function metadata(): array
    {
        $rows = [];
        foreach ($this->registrars as $registrar) {
            $rows[] = [
                'id' => $registrar->id(),
                'label_key' => 'registrar.provider.' . $registrar->id(),
                'account' => $registrar->account(),
                'configured' => $registrar->configured(),
                'beta' => $registrar->capabilities()->beta,
                'manual' => $registrar instanceof NicBrRegistrar,
                'capabilities' => $registrar->capabilities(),
            ];
        }

        return $rows;
    }
}
