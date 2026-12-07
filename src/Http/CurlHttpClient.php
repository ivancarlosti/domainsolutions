<?php

declare(strict_types=1);

namespace DomainSolutions\Http;

final class CurlHttpClient implements HttpClientInterface
{
    public function __construct(private int $defaultTimeout = 30)
    {
    }

    public function request(string $method, string $url, array $options = []): HttpResponse
    {
        $retries = max(0, (int) ($options['retries'] ?? 2));
        $response = null;

        for ($attempt = 0; $attempt <= $retries; $attempt++) {
            $response = $this->once($method, $url, $options);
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

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(10, (int) ($options['timeout'] ?? $this->defaultTimeout)),
            CURLOPT_TIMEOUT => (int) ($options['timeout'] ?? $this->defaultTimeout),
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
