<?php

declare(strict_types=1);

namespace DomainSolutions\Registrar;

use DomainSolutions\Http\HttpClientInterface;

final class OpenProviderRegistrar extends AbstractRegistrar
{
    private const MAX_PAGES = 50;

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
        $username = $this->username();

        return $username !== '' ? $username : 'default';
    }

    public function capabilities(): RegistrarCapabilities
    {
        return new RegistrarCapabilities(true, true, true, true, true, true);
    }

    public function configured(): bool
    {
        return $this->username() !== '' && $this->password() !== '';
    }

    public function fetchDomains(): array
    {
        if (!$this->configured()) {
            throw new RegistrarException('OpenProvider credentials are not configured.');
        }

        $token = $this->login();
        $domains = [];
        $seen = [];
        $limit = 100;
        $offset = 0;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $json = $this->api('GET', '/v1/domains?' . http_build_query([
                'limit' => $limit,
                'offset' => $offset,
            ]), ['headers' => ['Authorization: Bearer ' . $token, 'Accept: application/json']]);
            $this->assertSuccess($json, 'domain list');

            // GET /v1/domains answers {code, data: {total, results: [...]}, desc};
            // reading `data` as the list silently returned zero domains.
            $data = $json['data'] ?? null;
            if (!is_array($data)) {
                throw new RegistrarException('OpenProvider returned an unexpected domain list payload.');
            }
            $results = isset($data['results']) && is_array($data['results']) ? $data['results'] : $data;

            $count = 0;
            foreach ($results as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $domain = $this->domain($item);
                if ($domain === null || isset($seen[$domain->domain])) {
                    continue;
                }
                $seen[$domain->domain] = true;
                $domains[] = $domain;
                $count++;
            }

            $total = isset($data['total']) && is_numeric($data['total']) ? (int) $data['total'] : null;
            $offset += count($results);
            if ($count === 0 || count($results) < $limit) {
                break;
            }
            if ($total !== null && $offset >= $total) {
                break;
            }
        }

        return $domains;
    }

    private function username(): string
    {
        return trim(OPENPROVIDER_USERNAME);
    }

    private function password(): string
    {
        return trim(OPENPROVIDER_PASSWORD);
    }

    private function login(): string
    {
        if ($this->token !== null) {
            return $this->token;
        }

        $json = $this->api('POST', '/v1/auth/login', [
            'json' => ['username' => $this->username(), 'password' => $this->password()],
        ]);
        $this->assertSuccess($json, 'login');

        $token = $json['data']['token'] ?? $json['token'] ?? null;
        if (!is_string($token) || trim($token) === '') {
            throw new RegistrarException('OpenProvider did not return an authentication token.');
        }

        return $this->token = trim($token);
    }

    /**
     * Unlike AbstractRegistrar::send(), this keeps the response body so an HTTP
     * error can report OpenProvider's own `desc` (a 403 usually explains which
     * IP or credential was rejected).
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>|list<mixed>
     */
    private function api(string $method, string $path, array $options = []): array
    {
        $response = $this->http->request($method, rtrim(OPENPROVIDER_API_URL, '/') . $path, $options);
        if ($response->status === 0) {
            throw new RegistrarException('Network error while contacting OpenProvider.');
        }
        if ($response->status === 429) {
            throw new RegistrarException('OpenProvider rate-limited the request. Try again later.');
        }
        if ($response->status >= 400) {
            $desc = $this->desc($response->body);
            throw new RegistrarException(
                'OpenProvider returned HTTP ' . $response->status . ($desc !== null ? ': ' . $desc : '.')
            );
        }

        return $this->json($response);
    }

    /**
     * @param array<string, mixed>|list<mixed> $json
     */
    private function assertSuccess(array $json, string $context): void
    {
        $desc = isset($json['desc']) && is_string($json['desc']) ? trim($json['desc']) : '';
        if (preg_match('/maintenance/i', $desc) === 1) {
            throw new RegistrarException('OpenProvider ' . $context . ' unavailable: ' . $desc);
        }
        if (!array_key_exists('code', $json)) {
            return;
        }
        $code = $json['code'];
        if (!is_numeric($code)) {
            throw new RegistrarException('OpenProvider ' . $context . ' returned a non-numeric result code.');
        }
        if ((int) $code === 0) {
            return;
        }

        throw new RegistrarException(
            'OpenProvider ' . $context . ' failed (code ' . (int) $code . ')' . ($desc !== '' ? ': ' . $desc : '.')
        );
    }

    private function desc(string $body): ?string
    {
        $json = json_decode($body, true);
        if (!is_array($json)) {
            return null;
        }
        $desc = $json['desc'] ?? $json['message'] ?? null;
        if (!is_string($desc)) {
            return null;
        }
        $desc = trim(preg_replace('/\s+/', ' ', $desc) ?? $desc);

        return $desc === '' ? null : mb_substr($desc, 0, 200);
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
        if (!is_string($name) || trim($name) === '') {
            return null;
        }

        $statusValue = $item['status'] ?? null;
        $providerStatus = is_array($statusValue)
            ? ($statusValue['description'] ?? $statusValue['value'] ?? null)
            : (is_scalar($statusValue) ? (string) $statusValue : null);
        $providerStatus = is_string($providerStatus) && trim($providerStatus) !== ''
            ? trim($providerStatus)
            : null;

        $registryStatuses = $this->registryStatuses($item['registry_statuses'] ?? []);
        $expires = $this->date($this->value($item, ['registry_expiration_date', 'expiration_date']));
        $locked = $this->boolOrNull($item['is_locked'] ?? $item['locked'] ?? null);
        if ($locked === null) {
            foreach ($registryStatuses as $status) {
                if (str_contains(strtolower($status), 'prohibited')) {
                    $locked = true;
                    break;
                }
            }
        }

        return new RegistrarDomain(
            $this->id(),
            $this->account(),
            strtolower(trim($name)),
            $this->value($item, ['id']),
            // OpenProvider reports short codes (ACT) and, for some endpoints,
            // words; map only the known codes and keep the original in
            // provider_status.
            DomainStatus::fromProvider($this->statusText($providerStatus, $registryStatuses), $expires),
            $providerStatus,
            $registryStatuses,
            $this->value($item, ['renewal_mode']),
            $expires,
            $this->date($this->value($item, ['renewal_date'])),
            $this->boolOrNull($item['autorenew'] ?? $item['auto_renew'] ?? null),
            $locked,
            $this->strings($item['name_servers'] ?? $item['nameservers'] ?? [])
        );
    }

    /**
     * @param list<string> $registryStatuses
     */
    private function statusText(?string $status, array $registryStatuses): ?string
    {
        if ($status === null || $status === '') {
            return $registryStatuses === [] ? null : $registryStatuses[0];
        }

        return match (strtoupper($status)) {
            'ACT' => 'active',
            'PEN', 'REQ', 'PRE' => 'pending',
            'EXP' => 'expired',
            'RED' => 'redemption',
            'DEL' => 'deleted',
            default => $status,
        };
    }

    /**
     * @param array<string, mixed> $item
     * @param list<string> $keys
     */
    private function value(array $item, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $item[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
            if (is_int($value)) {
                return (string) $value;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function registryStatuses(mixed $value): array
    {
        $result = [];
        foreach (is_array($value) ? $value : [] as $entry) {
            if (is_array($entry)) {
                $entry = $entry['status'] ?? $entry['description'] ?? $entry['value'] ?? '';
            }
            if (is_string($entry) && trim($entry) !== '') {
                $result[] = trim($entry);
            }
        }

        return $result;
    }
}
