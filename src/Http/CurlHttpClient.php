<?php

declare(strict_types=1);

namespace DomainSolutions\Http;

final class CurlHttpClient implements HttpClientInterface
{
    public function __construct(
        private int $defaultTimeout = 30,
        private ?RequestGate $gate = null,
        private ?ResponseCache $cache = null
    ) {
    }

    public function request(string $method, string $url, array $options = []): HttpResponse
    {
        $method = strtoupper($method);
        $gate = $this->gateOptions($options);
        $cache = $this->cacheOptions($method, $url, $options);

        if ($cache === null) {
            return $this->send($method, $url, $options, $gate);
        }

        $cacheKey = $cache['key'];
        $ttl = $cache['ttl'];
        if ($ttl <= 0) {
            return $this->send($method, $url, $options, $gate);
        }

        $cached = $this->cache()->get($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        // Single-flight: only one worker fetches a given cache key while the
        // others wait briefly and then read the shared cache entry.
        return $this->gate()->lock('cache:' . $cacheKey, $cache['wait_ms'], function () use (
            $method,
            $url,
            $options,
            $gate,
            $cacheKey,
            $ttl
        ): HttpResponse {
            $cached = $this->cache()->get($cacheKey);
            if ($cached !== null) {
                return $cached;
            }

            $response = $this->send($method, $url, $options, $gate);
            if ($this->cacheable($response)) {
                $this->cache()->put($cacheKey, $response, $ttl);
            }

            return $response;
        });
    }

    /**
     * @param array<string, mixed> $options
     * @param array{key: string, limit: int, wait_ms: int}|null $gate
     */
    private function send(string $method, string $url, array $options, ?array $gate): HttpResponse
    {
        $retries = max(0, (int) ($options['retries'] ?? 2));
        $response = null;

        for ($attempt = 0; $attempt <= $retries; $attempt++) {
            if ($gate === null) {
                $response = $this->once($method, $url, $options);
            } else {
                $response = $this->gate()->run(
                    $gate['key'],
                    $gate['limit'],
                    $gate['wait_ms'],
                    fn (): HttpResponse => $this->once($method, $url, $options)
                );
            }
            if (!$this->retryable($response) || $attempt === $retries) {
                return $response;
            }
            $retryAfter = (int) ($response->header('retry-after') ?? 0);
            // Registro.br and some registrars answer 429 with Retry-After; give
            // them room to recover instead of hammering the endpoint.
            $delay = $retryAfter > 0 ? min($retryAfter, 30) : min(2 ** ($attempt + 1), 10);
            usleep($delay * 1_000_000);
        }

        return $response ?? new HttpResponse(0, [], 'Request failed.');
    }

    /**
     * @param array<string, mixed> $options
     * @return array{key: string, limit: int, wait_ms: int}|null
     */
    private function gateOptions(array $options): ?array
    {
        $spec = $options['gate'] ?? null;
        if (!is_array($spec) || !isset($spec['key']) || !is_scalar($spec['key'])) {
            return null;
        }
        $key = trim((string) $spec['key']);
        if ($key === '') {
            return null;
        }

        return [
            'key' => $key,
            'limit' => max(1, (int) ($spec['limit'] ?? 1)),
            'wait_ms' => max(0, (int) ($spec['wait_ms'] ?? 0)),
        ];
    }

    /**
     * @param array<string, mixed> $options
     * @return array{key: string, ttl: int, wait_ms: int}|null
     */
    private function cacheOptions(string $method, string $url, array $options): ?array
    {
        $spec = $options['cache'] ?? null;
        if ($method !== 'GET' || !is_array($spec)) {
            return null;
        }
        $ttl = max(0, (int) ($spec['ttl'] ?? 0));
        $key = isset($spec['key']) && is_scalar($spec['key']) ? trim((string) $spec['key']) : '';
        if ($key === '') {
            $key = $method . ' ' . $url;
        }

        return [
            'key' => $key,
            'ttl' => $ttl,
            'wait_ms' => max(0, (int) ($spec['wait_ms'] ?? 0)),
        ];
    }

    private function cacheable(HttpResponse $response): bool
    {
        if ($response->status < 200 || $response->status >= 400) {
            return false;
        }
        $cacheControl = strtolower((string) ($response->header('cache-control') ?? ''));

        return !str_contains($cacheControl, 'no-store') && !str_contains($cacheControl, 'private');
    }

    private function gate(): RequestGate
    {
        return $this->gate ??= new RequestGate($this->stateDirectory() . '/gate');
    }

    private function cache(): ResponseCache
    {
        return $this->cache ??= new ResponseCache($this->stateDirectory() . '/cache');
    }

    private function stateDirectory(): string
    {
        return rtrim(dirname(__DIR__, 2), '/') . '/var/http';
    }

    /**
     * @param array<string, mixed> $options
     */
    private function once(string $method, string $url, array $options): HttpResponse
    {
        $headers = $options['headers'] ?? [];
        $responseHeaders = [];
        $ch = curl_init($url);
        if ($ch === false) {
            return new HttpResponse(0, [], 'Could not initialize HTTP client.');
        }

        $body = $options['body'] ?? null;
        if (isset($options['json'])) {
            $body = json_encode($options['json'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Type: application/json';
            $headers[] = 'Accept: application/json';
        } elseif (isset($options['form'])) {
            $body = http_build_query($options['form']);
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }

        $timeout = max(1, (int) ($options['timeout'] ?? $this->defaultTimeout));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(10, max(1, (int) ($options['connect_timeout'] ?? $timeout))),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_USERAGENT => 'DomainSolutions/' . APP_VERSION,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => array_values($headers),
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $length = strlen($line);
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $length;
            },
        ]);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        if (isset($options['basic']) && is_array($options['basic'])) {
            curl_setopt($ch, CURLOPT_USERPWD, $options['basic'][0] . ':' . $options['basic'][1]);
        }

        $result = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        // Deprecated in PHP 8.5: the CurlHandle is freed when $ch goes out of scope.

        if ($result === false) {
            return new HttpResponse(0, $responseHeaders, 'Network error: ' . $error);
        }

        return new HttpResponse($status, $responseHeaders, (string) $result);
    }

    private function retryable(HttpResponse $response): bool
    {
        return $response->status === 0
            || $response->status === 429
            || in_array($response->status, [500, 502, 503, 504], true);
    }
}
