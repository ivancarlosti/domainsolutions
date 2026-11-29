<?php

declare(strict_types=1);

namespace DomainSolutions\Registrar;

use DateTimeImmutable;
use DateTimeZone;
use DomainSolutions\Http\HttpClientInterface;
use DomainSolutions\Http\HttpResponse;
use SimpleXMLElement;

abstract class AbstractRegistrar implements RegistrarInterface
{
    public function __construct(protected HttpClientInterface $http)
    {
    }

    protected function send(string $method, string $url, array $options = []): HttpResponse
    {
        $response = $this->http->request($method, $url, $options);
        if ($response->status === 0) {
            throw new RegistrarException('Network error while contacting ' . ucfirst($this->id()) . '.');
        }
        if ($response->status === 429) {
            throw new RegistrarException(ucfirst($this->id()) . ' rate-limited the request. Try again later.');
        }
        if ($response->status >= 400) {
            throw new RegistrarException(ucfirst($this->id()) . ' returned HTTP ' . $response->status . '.');
        }

        return $response;
    }

    protected function xml(HttpResponse $response): SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($response->body, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($xml === false) {
            throw new RegistrarException(ucfirst($this->id()) . ' returned an invalid XML response.');
        }

        return $xml;
    }

    /**
     * @return array<string, mixed>|list<mixed>
     */
    protected function json(HttpResponse $response): array
    {
        $json = $response->json();
        if ($json === null) {
            throw new RegistrarException(ucfirst($this->id()) . ' returned an invalid JSON response.');
        }

        return $json;
    }

    protected function date(?string $value): ?DateTimeImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        if (ctype_digit(trim($value)) && strlen(trim($value)) >= 9) {
            return (new DateTimeImmutable('@' . trim($value)))->setTimezone(new DateTimeZone('UTC'));
        }

        try {
            return new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (\Throwable) {
            $timestamp = strtotime($value);

            return $timestamp === false ? null : (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('UTC'));
        }
    }

    protected function boolOrNull(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value === 1;
        }

        return match (strtolower(trim((string) $value))) {
            '1', 'true', 'yes', 'on', 'enabled', 'y' => true,
            '0', 'false', 'no', 'off', 'disabled', 'n' => false,
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    protected function strings(mixed $value): array
    {
        if (is_string($value)) {
            return [trim($value)];
        }
        if (!is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $item) {
            if (is_string($item) || is_numeric($item)) {
                $result[] = trim((string) $item);
            } elseif (is_array($item)) {
                $candidate = $item['name'] ?? $item['nameserver'] ?? $item['host'] ?? null;
                if (is_string($candidate)) {
                    $result[] = trim($candidate);
                }
            }
        }

        return array_values(array_filter($result, static fn (string $v): bool => $v !== ''));
    }

    protected function text(SimpleXMLElement $node, array $paths): ?string
    {
        foreach ($paths as $path) {
            $found = $node->xpath($path);
            if (is_array($found) && isset($found[0])) {
                $value = trim((string) $found[0]);
                if ($value !== '') {
                    return $value;
                }
            }
        }

        return null;
    }

    protected function errorMessage(\Throwable $e): string
    {
        $message = preg_replace('#https?://\S+#', '[endpoint]', $e->getMessage()) ?? 'Provider request failed';
        $message = preg_replace('/(password|token|api[_-]?key)\s*[=:]\s*\S+/i', '$1=[redacted]', $message) ?? $message;

        return mb_substr($message, 0, 300);
    }
}
