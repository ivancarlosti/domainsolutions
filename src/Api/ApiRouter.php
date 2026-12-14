<?php

declare(strict_types=1);

namespace DomainSolutions\Api;

use DomainSolutions\Alert\AlertRepository;
use DomainSolutions\Ddns\DdnsRepository;
use DomainSolutions\Registrar\DomainStatus;
use DomainSolutions\Registrar\RegistrarRepository;
use DomainSolutions\Settings\SettingsRepository;
use DomainSolutions\Tools\ToolDescriptor;
use DomainSolutions\Tools\ToolException;
use DomainSolutions\Tools\Toolbox;
use DomainSolutions\Tools\ToolTarget;
use Throwable;

final class ApiRouter
{
    private const ENDPOINTS = [
        ['method' => 'GET', 'path' => '/api/v1/meta', 'description' => 'API metadata, your key and the tool catalog.'],
        ['method' => 'GET', 'path' => '/api/v1/summary', 'description' => 'Domain, DDNS and alert counters.'],
        ['method' => 'GET', 'path' => '/api/v1/domains', 'description' => 'Paginated domain inventory. Filters: provider, status, search, page, per_page.'],
        ['method' => 'GET', 'path' => '/api/v1/domains/{domain}', 'description' => 'One domain with expiry, renewal and nameservers.'],
        ['method' => 'GET', 'path' => '/api/v1/ddns', 'description' => 'DDNS entries without secrets. Filters: search, enabled.'],
        ['method' => 'GET', 'path' => '/api/v1/ddns/{id}', 'description' => 'One DDNS entry.'],
        ['method' => 'GET', 'path' => '/api/v1/tools', 'description' => 'Tool catalog with parameters and examples.'],
        ['method' => 'GET|POST', 'path' => '/api/v1/tools/{tool}', 'description' => 'Run a toolbox tool. GET uses query parameters, POST accepts a JSON body.'],
    ];

    public function __construct(
        private ApiAuth $auth,
        private ApiRateLimiter $limiter,
        private ApiKeyRepository $keys,
        private RegistrarRepository $registrars,
        private DdnsRepository $ddns,
        private AlertRepository $alerts,
        private Toolbox $toolbox,
        private SettingsRepository $settings,
        private string $version
    ) {
    }

    /**
     * @param array<string, string> $headers Lower-cased header names.
     */
    public function handle(string $method, string $path, array $headers, string $clientIp): ApiResult
    {
        $started = microtime(true);
        $method = strtoupper($method);
        $logPath = parse_url($path, PHP_URL_PATH);
        $logPath = is_string($logPath) && $logPath !== '' ? $logPath : $path;
        $keyId = null;

        try {
            $auth = $this->auth->requireKey($headers, $clientIp);
            $keyId = (int) $auth['key']['id'];
            $this->keys->touch($keyId, $clientIp);
            $result = $this->dispatch($method, $path, $auth['key'], $auth['rate_limit']);
        } catch (ApiException $e) {
            $result = new ApiResult($e->status, ['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]]);
        } catch (Throwable $e) {
            error_log('[domain-solutions] API failure: ' . $e->getMessage());
            $result = new ApiResult(500, ['error' => ['code' => 'internal_error', 'message' => 'The request could not be completed.']]);
        }

        $this->limiter->record(
            $keyId,
            $method,
            $logPath,
            $result->status,
            $clientIp,
            (int) round((microtime(true) - $started) * 1000)
        );

        return $result;
    }

    /**
     * @param array<string, mixed> $key
     */
    private function dispatch(string $method, string $path, array $key, int $rateLimit): ApiResult
    {
        $segments = $this->routeSegments($path);
        if (count($segments) > 2) {
            throw new ApiException(404, 'not_found', 'Unknown endpoint.');
        }

        $resource = $segments[0] ?? 'meta';
        $identifier = $segments[1] ?? null;

        if ($resource === 'meta') {
            $this->requireGet($method);

            return new ApiResult(200, $this->meta($key, $rateLimit));
        }
        if ($resource === 'summary') {
            $this->requireGet($method);

            return new ApiResult(200, ['data' => $this->summary()]);
        }
        if ($resource === 'domains') {
            return $this->domains($method, $identifier);
        }
        if ($resource === 'ddns') {
            return $this->ddns($method, $identifier);
        }
        if ($resource === 'tools') {
            return $this->tools($method, $identifier);
        }

        throw new ApiException(404, 'not_found', 'Unknown endpoint.');
    }

    /**
     * @return list<string>
     */
    private function routeSegments(string $path): array
    {
        $segments = array_values(array_filter(
            explode('/', trim($path, '/')),
            static fn (string $segment): bool => $segment !== ''
        ));
        foreach (['api.php', 'api', 'v1'] as $prefix) {
            if (($segments[0] ?? '') === $prefix) {
                array_shift($segments);
            }
        }

        return $segments;
    }

    private function requireGet(string $method): void
    {
        if ($method !== 'GET') {
            throw new ApiException(405, 'method_not_allowed', 'This endpoint only accepts GET.');
        }
    }

    /**
     * @param array<string, mixed> $key
     * @return array<string, mixed>
     */
    private function meta(array $key, int $rateLimit): array
    {
        return [
            'api' => [
                'name' => APP_NAME,
                'version' => $this->version,
                'base_path' => '/api/v1',
                'generated_at' => gmdate('c'),
            ],
            'key' => [
                'label' => (string) ($key['label'] ?? ''),
                'prefix' => (string) ($key['key_prefix'] ?? ''),
                'allowed_ips' => (string) ($key['allowed_ips'] ?? ''),
                'rate_limit_per_minute' => $rateLimit,
            ],
            'auth' => [
                'scheme' => 'Bearer',
                'headers' => ['Authorization: Bearer <key>', 'X-API-Key: <key>'],
            ],
            'endpoints' => self::ENDPOINTS,
            'tools' => array_map(
                static fn (ToolDescriptor $descriptor): array => $descriptor->toArray(),
                $this->toolbox->descriptors()
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(): array
    {
        $lastLog = $this->alerts->lastLog();

        return [
            'domains' => $this->registrars->counts($this->expiringDays()),
            'ddns' => $this->ddns->counts($this->settings->int('alert_ddns_silent_hours', 48)),
            'alerts' => [
                'active' => $this->alerts->activeCount(),
                'last_sent_at' => $this->iso(is_array($lastLog) ? ($lastLog['sent_at'] ?? null) : null),
            ],
            'generated_at' => gmdate('c'),
        ];
    }

    private function expiringDays(): int
    {
        $thresholds = $this->settings->intList('alert_domain_days', '30,14,7,3,1');

        return $thresholds[0] ?? 30;
    }

    private function domains(string $method, ?string $identifier): ApiResult
    {
        $this->requireGet($method);

        if ($identifier === null) {
            $page = max(1, (int) ($_GET['page'] ?? 1));
            $perPage = min(100, max(1, (int) ($_GET['per_page'] ?? 25)));
            $filters = [
                'provider' => trim((string) ($_GET['provider'] ?? '')),
                'status' => strtolower(trim((string) ($_GET['status'] ?? ''))),
                'search' => trim((string) ($_GET['search'] ?? '')),
            ];
            if ($filters['status'] !== '' && DomainStatus::tryFrom($filters['status']) === null) {
                throw new ApiException(400, 'invalid_request', 'Unknown status filter "' . $filters['status'] . '".');
            }
            $filters = array_filter($filters, static fn (string $value): bool => $value !== '');
            $result = $this->registrars->paginate($filters, $page, $perPage);

            return new ApiResult(200, [
                'data' => array_map(fn (array $row): array => $this->domainPayload($row), $result['rows']),
                'meta' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $result['total'],
                    'pages' => $perPage > 0 ? (int) ceil($result['total'] / $perPage) : 0,
                    'filters' => $filters,
                ],
            ]);
        }

        try {
            $domain = ToolTarget::domain(rawurldecode($identifier));
        } catch (ToolException $e) {
            throw new ApiException(400, 'invalid_request', $e->getMessage());
        }

        $row = $this->registrars->findByDomain($domain);
        if ($row === null) {
            throw new ApiException(404, 'not_found', 'The domain ' . $domain . ' is not in the inventory.');
        }

        return new ApiResult(200, ['data' => $this->domainPayload($row)]);
    }

    private function ddns(string $method, ?string $identifier): ApiResult
    {
        $this->requireGet($method);

        if ($identifier !== null) {
            $id = (int) $identifier;
            if ($id <= 0) {
                throw new ApiException(400, 'invalid_request', 'The DDNS entry id must be a positive integer.');
            }
            $entry = $this->ddns->find($id);
            if ($entry === null) {
                throw new ApiException(404, 'not_found', 'The DDNS entry ' . $id . ' was not found.');
            }

            return new ApiResult(200, ['data' => $this->ddnsPayload($entry)]);
        }

        $search = trim((string) ($_GET['search'] ?? ''));
        $entries = $this->ddns->all($search);
        $enabled = array_key_exists('enabled', $_GET)
            ? filter_var((string) $_GET['enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            : null;
        if ($enabled !== null) {
            $entries = array_values(array_filter(
                $entries,
                static fn (array $entry): bool => ((int) ($entry['enabled'] ?? 0) === 1) === $enabled
            ));
        }

        return new ApiResult(200, [
            'data' => array_map(fn (array $entry): array => $this->ddnsPayload($entry), $entries),
            'meta' => [
                'total' => count($entries),
                'counts' => $this->ddns->counts($this->settings->int('alert_ddns_silent_hours', 48)),
                'search' => $search,
            ],
        ]);
    }

    private function tools(string $method, ?string $identifier): ApiResult
    {
        if ($identifier === null) {
            $this->requireGet($method);

            return new ApiResult(200, [
                'data' => array_map(
                    static fn (ToolDescriptor $descriptor): array => $descriptor->toArray(),
                    $this->toolbox->descriptors()
                ),
                'meta' => [
                    'base_path' => '/api/v1/tools',
                    'usage' => 'GET /api/v1/tools/{tool}?target=example.com or POST a JSON body with the same fields.',
                ],
            ]);
        }

        if (!$this->toolbox->has($identifier)) {
            throw new ApiException(404, 'unknown_tool', 'Unknown tool "' . $identifier . '". See GET /api/v1/tools.');
        }

        $params = $method === 'POST' ? $this->jsonBody() : $_GET;
        $result = $this->toolbox->run($identifier, $params);

        if (!$result->ok()) {
            $error = $result->error ?? ['code' => 'tool_failed', 'message' => 'The tool failed.'];
            $status = match ($error['code'] ?? '') {
                'invalid_target', 'invalid_request' => 400,
                'rate_limited' => 429,
                default => 502,
            };
            $headers = $status === 429 ? ['Retry-After' => '1'] : [];

            return new ApiResult($status, [
                'error' => $error,
                'tool' => $identifier,
                'target' => $result->target,
                'duration_ms' => $result->durationMs,
            ], $headers);
        }

        return new ApiResult(200, ['data' => $result->toArray()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        if (strlen($raw) > 8192) {
            throw new ApiException(413, 'payload_too_large', 'The JSON body is limited to 8 KB.');
        }

        try {
            $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ApiException(400, 'invalid_json', 'The request body must be valid JSON.');
        }
        if (!is_array($data)) {
            throw new ApiException(400, 'invalid_json', 'The request body must be a JSON object.');
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function domainPayload(array $row): array
    {
        return [
            'domain' => (string) ($row['domain'] ?? ''),
            'provider' => (string) ($row['provider'] ?? ''),
            'account' => (string) ($row['account'] ?? ''),
            'provider_domain_id' => isset($row['provider_domain_id']) ? (string) $row['provider_domain_id'] : null,
            'status' => (string) ($row['status'] ?? 'unknown'),
            'provider_status' => isset($row['provider_status']) ? (string) $row['provider_status'] : null,
            'registry_statuses' => $this->csv($row['registry_statuses'] ?? null),
            'renewal_mode' => isset($row['renewal_mode']) ? (string) $row['renewal_mode'] : null,
            'auto_renew' => $this->nullableBool($row['auto_renew'] ?? null),
            'locked' => $this->nullableBool($row['locked'] ?? null),
            'expires_at' => $this->iso($row['expires_at'] ?? null),
            'renewal_at' => $this->iso($row['renewal_at'] ?? null),
            'days_until_expiry' => $this->daysUntil($row['expires_at'] ?? null),
            'nameservers' => $this->csv($row['nameservers'] ?? null),
            'last_synced_at' => $this->iso($row['last_synced_at'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function ddnsPayload(array $row): array
    {
        return [
            'id' => (int) ($row['id'] ?? 0),
            'hostname' => (string) ($row['ddns_fqdn'] ?? ''),
            'record_type' => (string) ($row['record_type'] ?? 'A'),
            'last_ip' => isset($row['last_ip']) ? (string) $row['last_ip'] : null,
            'last_ipv4' => isset($row['last_ipv4']) ? (string) $row['last_ipv4'] : null,
            'ttl' => isset($row['ttl']) ? (int) $row['ttl'] : null,
            'description' => (string) ($row['description'] ?? ''),
            'enabled' => (int) ($row['enabled'] ?? 0) === 1,
            'last_seen_at' => $this->iso($row['last_seen_at'] ?? null),
            'last_update' => $this->iso($row['last_update'] ?? null),
            'created_at' => $this->iso($row['created_at'] ?? null),
        ];
    }

    private function iso(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $timestamp = strtotime($value);

        return $timestamp === false ? null : gmdate('c', $timestamp);
    }

    private function daysUntil(mixed $value): ?int
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $timestamp = strtotime($value);

        return $timestamp === false ? null : (int) floor(($timestamp - time()) / 86400);
    }

    /**
     * @return list<string>
     */
    private function csv(mixed $value): array
    {
        if (!is_string($value) || trim($value) === '') {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $value)),
            static fn (string $item): bool => $item !== ''
        ));
    }

    private function nullableBool(mixed $value): ?bool
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (bool) (int) $value;
    }
}
