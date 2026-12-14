<?php

declare(strict_types=1);

namespace DomainSolutions\Http;

/**
 * Small file-based HTTP response cache for GET lookups that are safe to reuse
 * (currently RDAP). Entries are written atomically and expired lazily.
 */
final class ResponseCache
{
    private const MAX_BODY_BYTES = 2_000_000;

    public function __construct(private string $directory)
    {
    }

    public function get(string $key): ?HttpResponse
    {
        $path = $this->path($key);
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }

        $data = json_decode($raw, true);
        if (
            !is_array($data)
            || !isset($data['expires_at'], $data['status'], $data['headers'], $data['body'])
            || !is_int($data['expires_at'])
            || !is_int($data['status'])
            || !is_array($data['headers'])
            || !is_string($data['body'])
        ) {
            @unlink($path);
            return null;
        }

        if ($data['expires_at'] <= time()) {
            @unlink($path);
            return null;
        }

        $body = base64_decode($data['body'], true);
        if ($body === false) {
            @unlink($path);
            return null;
        }

        $headers = [];
        foreach ($data['headers'] as $name => $value) {
            if (is_string($name) && is_scalar($value)) {
                $headers[$name] = (string) $value;
            }
        }

        return new HttpResponse($data['status'], $headers, $body);
    }

    public function put(string $key, HttpResponse $response, int $ttlSeconds): void
    {
        if ($ttlSeconds <= 0 || strlen($response->body) > self::MAX_BODY_BYTES) {
            return;
        }
        if (!$this->ensureDirectory()) {
            return;
        }

        $payload = json_encode([
            'expires_at' => time() + $ttlSeconds,
            'status' => $response->status,
            'headers' => $response->headers,
            'body' => base64_encode($response->body),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($payload === false) {
            return;
        }

        $path = $this->path($key);
        $tmp = $path . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $payload, LOCK_EX) === false) {
            @unlink($tmp);
            return;
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
        }
    }

    private function path(string $key): string
    {
        return rtrim($this->directory, '/') . '/response-' . hash('sha256', $key) . '.json';
    }

    private function ensureDirectory(): bool
    {
        if (is_dir($this->directory)) {
            return true;
        }
        if (@mkdir($this->directory, 0777, true) || is_dir($this->directory)) {
            return true;
        }
        error_log('[domain-solutions] Could not create HTTP cache directory: ' . $this->directory);

        return false;
    }
}
