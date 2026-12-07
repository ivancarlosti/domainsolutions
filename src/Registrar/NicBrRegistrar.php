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
    public const DEFAULT_LOOKUP_DELAY_SECONDS = 5;

    /**
     * Registro.br RDAP is rate-limited; the delay between lookups defaults to
     * five seconds and can be changed from Settings.
     */
    private int $lookupDelayUs;

    public function __construct(
        private RegistrarRepository $repository,
        private RdapClient $rdap,
        int $lookupDelaySeconds = self::DEFAULT_LOOKUP_DELAY_SECONDS
    ) {
        $this->lookupDelayUs = max(1, $lookupDelaySeconds) * 1_000_000;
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
        $errors = [];
        $firstLookup = true;
        foreach ($this->repository->manualDomains(self::PROVIDER, self::ACCOUNT) as $row) {
            $domain = strtolower(trim((string) ($row['domain'] ?? '')));
            $handle = trim((string) ($row['expected_handle'] ?? ''));
            if ($domain === '' || $handle === '') {
                continue;
            }

            if (!$firstLookup) {
                usleep($this->lookupDelayUs);
            }
            $firstLookup = false;

            try {
                $verified = $this->verify($domain, $handle);
                if ($verified !== null) {
                    // Persist progress as we go: a later transient failure must
                    // not leave earlier domains looking unverified.
                    $this->repository->upsert($verified);
                    $domains[] = $verified;
                } else {
                    $this->repository->markMissing(self::PROVIDER, self::ACCOUNT, $domain);
                }
            } catch (\Throwable $e) {
                $errors[$domain] = $e->getMessage();
            }
        }

        if ($errors !== []) {
            throw new RegistrarException(
                'RDAP verification failed for ' . implode(', ', array_keys($errors)) . '. ' . reset($errors)
            );
        }

        return $domains;
    }

    /**
     * Verify a freshly added batch and persist each result immediately.
     *
     * @param list<string> $domains
     * @return array<string, array{status: 'owned'|'missing'|'error', error?: string}>
     */
    public function verifyMany(array $domains, string $expectedHandle): array
    {
        $results = [];
        $firstLookup = true;
        foreach ($domains as $domain) {
            $domain = strtolower(trim((string) $domain));
            if ($domain === '') {
                continue;
            }

            if (!$firstLookup) {
                usleep($this->lookupDelayUs);
            }
            $firstLookup = false;

            try {
                $verified = $this->verify($domain, $expectedHandle);
                if ($verified !== null) {
                    $this->repository->upsert($verified);
                    $results[$domain] = ['status' => 'owned'];
                } else {
                    $this->repository->markMissing(self::PROVIDER, self::ACCOUNT, $domain);
                    $results[$domain] = ['status' => 'missing'];
                }
            } catch (\Throwable $e) {
                $results[$domain] = ['status' => 'error', 'error' => $e->getMessage()];
            }
        }

        return $results;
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
            // has not been delegated. Transient/network failures must not be
            // mistaken for a domain that is no longer owned.
            $message = $e->getMessage();
            if (preg_match('/HTTP (404|410)\b/', $message) === 1) {
                return null;
            }
            if (preg_match('/HTTP 429\b/', $message) === 1) {
                throw new RegistrarException(
                    'Registro.br RDAP rate limit reached while checking ' . $domain . '. Try again later.'
                );
            }
            if (preg_match('/HTTP (\d{3})\b/', $message, $match) === 1) {
                throw new RegistrarException(
                    'Registro.br RDAP returned HTTP ' . $match[1] . ' for ' . $domain . '.'
                );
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
