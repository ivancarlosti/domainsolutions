<?php

declare(strict_types=1);

namespace DomainSolutions\Tools;

use DomainSolutions\Http\HttpClientInterface;
use DomainSolutions\Http\HttpResponse;

/**
 * Minimal RDAP client.
 *
 * RDAP has a bootstrap redirector (rdap.org) that points a query at the
 * authoritative registry. Redirects are followed manually so every hop can be
 * checked: HTTPS only, no loopback/link-local targets and a hard hop limit.
 */
final class RdapClient
{
    private const BOOTSTRAP = 'https://rdap.org';

    public function __construct(private HttpClientInterface $http)
    {
    }

    /**
     * @return array{data: array<string, mixed>, url: string, raw: string}
     */
    public function lookup(string $target): array
    {
        [$response, $url] = $this->follow($this->bootstrapUrl($target));
        $data = $response->json();
        if ($data === null) {
            throw new ToolException('upstream_error', 'The RDAP service returned a non-JSON response (HTTP ' . $response->status . ').');
        }

        return ['data' => $data, 'url' => $url, 'raw' => $response->body];
    }

    private function bootstrapUrl(string $target): string
    {
        if (str_starts_with($target, 'ip:')) {
            return self::BOOTSTRAP . '/ip/' . rawurlencode(substr($target, 3));
        }
        if (str_starts_with($target, 'autnum:')) {
            return self::BOOTSTRAP . '/autnum/' . rawurlencode(substr($target, 7));
        }

        return self::BOOTSTRAP . '/domain/' . rawurlencode(substr($target, 7));
    }

    /**
     * @return array{0: HttpResponse, 1: string}
     */
    private function follow(string $url): array
    {
        for ($hop = 0; $hop < 4; $hop++) {
            $this->assertAllowedUrl($url);
            $response = $this->http->request('GET', $url, [
                'headers' => ['accept: application/rdap+json'],
                'timeout' => 15,
                'retries' => 1,
            ]);

            if ($response->status === 0) {
                throw new ToolException('upstream_error', 'RDAP is unreachable: ' . trim($response->body));
            }

            $location = $response->header('location');
            if (in_array($response->status, [301, 302, 303, 307, 308], true) && is_string($location) && $location !== '') {
                $url = $this->resolveLocation($url, $location);
                continue;
            }

            if (!$response->successful()) {
                throw new ToolException('upstream_error', 'RDAP returned HTTP ' . $response->status . ' for ' . $url . '.');
            }

            return [$response, $url];
        }

        throw new ToolException('upstream_error', 'RDAP returned too many redirects.');
    }

    private function assertAllowedUrl(string $url): void
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if ($scheme !== 'https' || $host === '') {
            throw new ToolException('upstream_error', 'RDAP redirects must stay on HTTPS.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false && ToolTarget::isForbiddenAddress($host)) {
            throw new ToolException('upstream_error', 'RDAP redirected to a blocked address.');
        }
    }

    private function resolveLocation(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }

        $parts = parse_url($base);
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '')
            . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }

        $path = (string) ($parts['path'] ?? '/');
        $position = strrpos($path, '/');
        $directory = $position === false ? '/' : substr($path, 0, $position + 1);

        return $origin . $directory . $location;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function summarize(array $data): array
    {
        $events = [];
        foreach ((array) ($data['events'] ?? []) as $event) {
            if (is_array($event) && isset($event['eventAction'], $event['eventDate'])) {
                $events[(string) $event['eventAction']] = (string) $event['eventDate'];
            }
        }

        $registrar = null;
        $entities = [];
        foreach ((array) ($data['entities'] ?? []) as $entity) {
            if (!is_array($entity)) {
                continue;
            }
            $summary = self::entity($entity);
            $roles = array_values(array_map('strval', (array) ($entity['roles'] ?? [])));
            $summary['roles'] = $roles;
            $entities[] = $summary;
            if ($registrar === null && in_array('registrar', $roles, true)) {
                $registrar = $summary;
            }
        }

        $nameservers = [];
        foreach ((array) ($data['nameservers'] ?? []) as $nameserver) {
            if (!is_array($nameserver)) {
                continue;
            }
            $name = (string) ($nameserver['ldhName'] ?? $nameserver['unicodeName'] ?? '');
            if ($name !== '') {
                $nameservers[] = strtolower(rtrim($name, '.'));
            }
        }

        $secureDns = is_array($data['secureDNS'] ?? null) ? $data['secureDNS'] : [];
        $notices = [];
        foreach ((array) ($data['notices'] ?? []) as $notice) {
            if (is_array($notice)) {
                $title = trim((string) ($notice['title'] ?? ''));
                if ($title !== '') {
                    $notices[] = $title;
                }
            }
        }

        return [
            'handle' => (string) ($data['handle'] ?? ''),
            'name' => (string) ($data['ldhName'] ?? $data['unicodeName'] ?? $data['name'] ?? ''),
            'object_class' => (string) ($data['objectClassName'] ?? ''),
            'status' => array_values(array_map('strval', (array) ($data['status'] ?? []))),
            'events' => $events,
            'registrar' => $registrar,
            'entities' => $entities,
            'nameservers' => $nameservers,
            'dnssec' => [
                'signed' => (bool) ($secureDns['delegationSigned'] ?? false),
                'ds_count' => is_array($secureDns['dsData'] ?? null) ? count($secureDns['dsData']) : 0,
            ],
            'notices' => $notices,
        ];
    }

    /**
     * @param array<string, mixed> $entity
     * @return array{handle: string, name: string, organization: string, emails: list<string>}
     */
    private static function entity(array $entity): array
    {
        $out = ['handle' => (string) ($entity['handle'] ?? ''), 'name' => '', 'organization' => '', 'emails' => []];
        $vcard = (array) ($entity['vcardArray'] ?? []);
        $properties = is_array($vcard[1] ?? null) ? $vcard[1] : [];
        foreach ($properties as $property) {
            if (!is_array($property) || !isset($property[0])) {
                continue;
            }
            $key = strtolower((string) $property[0]);
            $value = $property[3] ?? '';
            if (is_array($value)) {
                $value = implode(', ', array_map('strval', $value));
            }
            if (!is_string($value) || $value === '') {
                continue;
            }
            if ($key === 'fn' && $out['name'] === '') {
                $out['name'] = $value;
            } elseif ($key === 'org' && $out['organization'] === '') {
                $out['organization'] = $value;
            } elseif ($key === 'email') {
                $out['emails'][] = $value;
            }
        }

        return $out;
    }
}
