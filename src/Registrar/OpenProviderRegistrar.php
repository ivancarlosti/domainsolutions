<?php

declare(strict_types=1);

namespace DomainSolutions\Registrar;

use DomainSolutions\Http\HttpClientInterface;

final class OpenProviderRegistrar extends AbstractRegistrar
{
    private ?string $token = null;

    public function __construct(HttpClientInterface $http)
    {
        parent::__construct($http);
    }

    public function id(): string
    {
        return 'openprovider';
    }

    public function account(): string
    {
        return OPENPROVIDER_USERNAME !== '' ? OPENPROVIDER_USERNAME : 'default';
    }

    public function capabilities(): RegistrarCapabilities
    {
        return new RegistrarCapabilities(true, true, true, true, true, true);
    }

    public function configured(): bool
    {
        return OPENPROVIDER_USERNAME !== '' && OPENPROVIDER_PASSWORD !== '';
    }

    public function fetchDomains(): array
    {
        if (!$this->configured()) {
            throw new RegistrarException('OpenProvider credentials are not configured.');
        }

        $token = $this->login();
        $domains = [];
        $offset = 0;
        $limit = 100;
        for ($page = 0; $page < 50; $page++) {
            $response = $this->send('GET', rtrim(OPENPROVIDER_API_URL, '/') . '/v1/domains?' . http_build_query([
                'limit' => $limit,
                'offset' => $offset,
            ]), [
                'headers' => ['Authorization: Bearer ' . $token, 'Accept: application/json'],
            ]);
            $json = $this->json($response);
            $items = $json['data'] ?? [];
            if (!is_array($items)) {
                break;
            }
            foreach ($items as $item) {
                if (is_array($item)) {
                    $domains[] = $this->domain($item);
                }
            }
            if (count($items) < $limit) {
                break;
            }
            $offset += $limit;
        }

        return array_values(array_filter($domains, static fn (?RegistrarDomain $d): bool => $d !== null));
    }

    private function login(): string
    {
        if ($this->token !== null) {
            return $this->token;
        }

        $response = $this->send('POST', rtrim(OPENPROVIDER_API_URL, '/') . '/v1/auth/login', [
            'json' => ['username' => OPENPROVIDER_USERNAME, 'password' => OPENPROVIDER_PASSWORD],
        ]);
        $json = $this->json($response);
        $token = $json['data']['token'] ?? $json['token'] ?? null;
        if (!is_string($token) || $token === '') {
            throw new RegistrarException('OpenProvider did not return an authentication token.');
        }

        return $this->token = $token;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function domain(array $item): ?RegistrarDomain
    {
        $name = $item['domain'] ?? $item['name'] ?? null;
        if (is_array($name)) {
            $name = isset($name['name'], $name['extension'])
                ? $name['name'] . '.' . $name['extension']
                : ($name['name'] ?? null);
        }
        if (!is_string($name) || $name === '') {
            return null;
        }

        $statusValue = $item['status'] ?? null;
        $providerStatus = is_array($statusValue)
            ? (string) ($statusValue['description'] ?? $statusValue['value'] ?? '')
            : (is_scalar($statusValue) ? (string) $statusValue : null);
        $expires = $this->date(isset($item['expiration_date']) ? (string) $item['expiration_date'] : null);
        $nameservers = $item['nameservers'] ?? $item['name_servers'] ?? [];

        return new RegistrarDomain(
            $this->id(),
            $this->account(),
            strtolower($name),
            isset($item['id']) ? (string) $item['id'] : null,
            DomainStatus::fromProvider($providerStatus, $expires),
            $providerStatus,
            $this->strings($item['registry_statuses'] ?? []),
            isset($item['renewal_mode']) && is_scalar($item['renewal_mode']) ? (string) $item['renewal_mode'] : null,
            $expires,
            $this->date(isset($item['renewal_date']) ? (string) $item['renewal_date'] : null),
            $this->boolOrNull($item['auto_renew'] ?? null),
            $this->boolOrNull($item['is_locked'] ?? $item['locked'] ?? null),
            $this->strings($nameservers)
        );
    }
}
