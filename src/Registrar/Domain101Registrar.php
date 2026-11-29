<?php

declare(strict_types=1);

namespace DomainSolutions\Registrar;

use DomainSolutions\Http\HttpClientInterface;

final class Domain101Registrar extends AbstractRegistrar
{
    public function __construct(HttpClientInterface $http)
    {
        parent::__construct($http);
    }

    public function id(): string
    {
        return '101domain';
    }

    public function account(): string
    {
        return 'default';
    }

    public function capabilities(): RegistrarCapabilities
    {
        return new RegistrarCapabilities(true, true, true, true, true, true, true);
    }

    public function configured(): bool
    {
        return DOMAIN101_API_TOKEN !== '';
    }

    public function fetchDomains(): array
    {
        if (!$this->configured()) {
            throw new RegistrarException('101Domain API token is not configured.');
        }

        $domains = [];
        $perPage = 50;
        for ($page = 1; $page <= 50; $page++) {
            $response = $this->send('GET', rtrim(DOMAIN101_API_URL, '/') . '/v1/domains?' . http_build_query([
                'page' => $page,
                'per_page' => $perPage,
            ]), [
                'headers' => [
                    'Authorization: Bearer ' . DOMAIN101_API_TOKEN,
                    'Accept: application/json',
                ],
            ]);
            $json = $this->json($response);
            $items = $json['data'] ?? [];
            if (!is_array($items)) {
                break;
            }
            foreach ($items as $item) {
                if (is_array($item)) {
                    $domain = $this->domain($item);
                    if ($domain !== null) {
                        $domains[] = $domain;
                    }
                }
            }

            $totalPages = (int) ($json['meta']['pagination']['total_pages'] ?? 0);
            if (count($items) < $perPage || ($totalPages > 0 && $page >= $totalPages)) {
                break;
            }
        }

        return $domains;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function domain(array $item): ?RegistrarDomain
    {
        $name = $item['name'] ?? $item['domain'] ?? $item['domain_name'] ?? null;
        if (is_array($name)) {
            $name = $name['name'] ?? null;
        }
        if (!is_string($name) || $name === '') {
            return null;
        }

        $rawStatus = $item['status'] ?? $item['registry_statuses'] ?? null;
        $registryStatuses = $this->strings($rawStatus);
        $providerStatus = implode(', ', $registryStatuses);
        $expires = $this->date(isset($item['expiration_date'])
            ? (string) $item['expiration_date']
            : (isset($item['expires_at']) ? (string) $item['expires_at'] : null));
        $locked = $this->boolOrNull($item['locked'] ?? $item['is_locked'] ?? null);
        if ($locked === null) {
            foreach ($registryStatuses as $status) {
                if (stripos($status, 'prohibited') !== false || stripos($status, 'lock') !== false) {
                    $locked = true;
                    break;
                }
            }
        }

        return new RegistrarDomain(
            $this->id(),
            $this->account(),
            strtolower($name),
            isset($item['id']) ? (string) $item['id'] : (isset($item['domain_id']) ? (string) $item['domain_id'] : null),
            DomainStatus::fromProvider($providerStatus !== '' ? $providerStatus : null, $expires),
            $providerStatus !== '' ? $providerStatus : null,
            $registryStatuses,
            isset($item['renewal_mode']) && is_scalar($item['renewal_mode']) ? (string) $item['renewal_mode'] : null,
            $expires,
            $this->date(isset($item['renewal_date']) ? (string) $item['renewal_date'] : null),
            $this->boolOrNull($item['auto_renew'] ?? $item['autorenew'] ?? null),
            $locked,
            $this->strings($item['nameservers'] ?? $item['name_servers'] ?? [])
        );
    }
}
