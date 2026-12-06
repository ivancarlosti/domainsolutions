<?php

declare(strict_types=1);

namespace DomainSolutions\Registrar;

use DateTimeImmutable;
use DateTimeZone;
use DomainSolutions\Tools\RdapClient;
use DomainSolutions\Tools\ToolException;

/**
 * Manual Registro.br entries.
 *
 * Registro.br has no domain-list API, so the operator adds each domain with the
 * RDAP entity handle that identifies the registrant. RDAP is the source of
 * truth: a domain is present only while a returned entity handle matches.
 */
final class NicBrRegistrar implements RegistrarInterface
{
    public const PROVIDER = 'nicbr';
    public const ACCOUNT = 'default';

    /**
     * Registro.br RDAP is rate-limited; verify one domain every two seconds.
     */
    private const LOOKUP_DELAY_US = 2_000_000;

    public function __construct(
        private RegistrarRepository $repository,
        private RdapClient $rdap
    ) {
    }

    public function id(): string
    {
        return self::PROVIDER;
    }

    public function account(): string
    {
        return self::ACCOUNT;
    }

    public function capabilities(): RegistrarCapabilities
    {
        return new RegistrarCapabilities(true, true, false, false, true, true);
    }

    public function configured(): bool
    {
        return $this->repository->countManual(self::PROVIDER, self::ACCOUNT) > 0;
    }

    public function fetchDomains(): array
    {
        $domains = [];
        $firstLookup = true;
        foreach ($this->repository->manualDomains(self::PROVIDER, self::ACCOUNT) as $row) {
            $domain = strtolower(trim((string) ($row['domain'] ?? '')));
            $handle = trim((string) ($row['expected_handle'] ?? ''));
            if ($domain === '' || $handle === '') {
                continue;
            }

            if (!$firstLookup) {
                usleep(self::LOOKUP_DELAY_US);
            }
            $firstLookup = false;

            $verified = $this->verify($domain, $handle);
            if ($verified !== null) {
                $domains[] = $verified;
            }
        }

        return $domains;
    }

    /**
     * @return list<string>
     */
    public static function entityHandles(array $data): array
    {
        return self::collectHandles((array) ($data['entities'] ?? []));
    }

    public static function normalizeHandle(string $handle): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $handle));
    }

    /**
     * Split a free-form list of domains into unique, lower-case entries.
     *
     * The textarea asks for one domain per line, but commas, semicolons and
     * spaces are accepted too so a pasted list keeps working.
     *
     * @return list<string>
     */
    public static function parseDomainList(string $raw): array
    {
        $domains = [];
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $candidate) {
            $domain = strtolower(trim((string) $candidate));
            if ($domain !== '') {
                $domains[$domain] = $domain;
            }
        }

        return array_values($domains);
    }

    public static function isValidDomain(string $domain): bool
    {
        $domain = strtolower(trim($domain));
        if ($domain === '' || strlen($domain) > 253) {
            return false;
        }

        return preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+br$/', $domain) === 1;
    }

    public static function isValidHandle(string $handle): bool
    {
        $handle = trim($handle);

        return $handle !== '' && strlen($handle) <= 191 && self::normalizeHandle($handle) !== '';
    }

    private function verify(string $domain, string $expectedHandle): ?RegistrarDomain
    {
        try {
            $lookup = $this->rdap->lookup('domain:' . $domain);
        } catch (ToolException $e) {
            // A missing RDAP record means the domain is no longer registered or
            // has not been delegated. Transient/network failures must abort the
            // sync instead of marking every manual entry as missing.
            if (preg_match('/HTTP (404|410)\b/', $e->getMessage()) === 1) {
                return null;
            }
            throw new RegistrarException('Registro.br RDAP lookup failed for ' . $domain . '.');
        }

        $expected = self::normalizeHandle($expectedHandle);
        $matched = false;
        foreach (self::entityHandles($lookup['data']) as $handle) {
            if (self::normalizeHandle($handle) === $expected) {
                $matched = true;
                break;
            }
        }
        if (!$matched) {
            return null;
        }

        $data = $lookup['data'];
        $summary = RdapClient::summarize($data);
        $events = is_array($data['events'] ?? null) ? $data['events'] : [];
        $expires = null;
        foreach ($events as $event) {
            if (!is_array($event) || strtolower((string) ($event['eventAction'] ?? '')) !== 'expiration') {
                continue;
            }
            $date = (string) ($event['eventDate'] ?? '');
            if ($date !== '') {
                try {
                    $expires = (new DateTimeImmutable($date))->setTimezone(new DateTimeZone('UTC'));
                } catch (\Throwable) {
                    $expires = null;
                }
            }
            break;
        }

        $registryStatuses = array_values(array_map('strval', (array) ($data['status'] ?? [])));
        $providerStatus = $registryStatuses !== [] ? implode(', ', $registryStatuses) : 'active';

        return new RegistrarDomain(
            self::PROVIDER,
            self::ACCOUNT,
            $domain,
            (string) ($data['handle'] ?? $domain),
            DomainStatus::fromProvider($providerStatus, $expires),
            $providerStatus,
            $registryStatuses,
            null,
            $expires,
            null,
            null,
            null,
            $summary['nameservers']
        );
    }

    /**
     * @param list<mixed> $entities
     * @return list<string>
     */
    private static function collectHandles(array $entities): array
    {
        $handles = [];
        foreach ($entities as $entity) {
            if (!is_array($entity)) {
                continue;
            }
            $handle = trim((string) ($entity['handle'] ?? ''));
            if ($handle !== '') {
                $handles[] = $handle;
            }
            if (is_array($entity['entities'] ?? null)) {
                $handles = [...$handles, ...self::collectHandles((array) $entity['entities'])];
            }
        }

        return $handles;
    }
}
