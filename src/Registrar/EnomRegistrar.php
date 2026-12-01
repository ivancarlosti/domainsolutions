<?php

declare(strict_types=1);

namespace DomainSolutions\Registrar;

use DomainSolutions\Http\HttpClientInterface;
use SimpleXMLElement;

final class EnomRegistrar extends AbstractRegistrar
{
    /**
     * Enom pages GetDomains with Display (default 25, max 100) and Start
     * (1-based). 50 pages cover 5000 domains, matching the other adapters.
     */
    private const MAX_PAGES = 50;
    private const PAGE_SIZE = 100;

    public function __construct(HttpClientInterface $http)
    {
        parent::__construct($http);
    }

    public function id(): string
    {
        return 'enom';
    }

    public function account(): string
    {
        $uid = $this->uid();

        return $uid !== '' ? $uid : 'default';
    }

    public function capabilities(): RegistrarCapabilities
    {
        // GetDomains returns expiry and auto-renew; it has no lock or nameserver
        // data, so those stay unavailable instead of being guessed.
        return new RegistrarCapabilities(true, true, true, false, false, true);
    }

    public function configured(): bool
    {
        return $this->uid() !== '' && $this->credential() !== '';
    }

    private function uid(): string
    {
        return trim(ENOM_UID);
    }

    /**
     * Enom authenticates with uid + pw. An API token replaces the password, so
     * ENOM_API_TOKEN wins and ENOM_PW (an account password) stays supported.
     */
    private function credential(): string
    {
        $token = trim(ENOM_API_TOKEN);
        if ($token !== '') {
            return $token;
        }

        return trim(ENOM_PW);
    }

    public function fetchDomains(): array
    {
        if (!$this->configured()) {
            throw new RegistrarException('ENOM credentials are not configured.');
        }

        $domains = [];
        $seen = [];
        $start = 1;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $xml = $this->xml($this->send('POST', ENOM_API_URL, [
                'form' => [
                    'command' => 'GetDomains',
                    'uid' => $this->uid(),
                    'pw' => $this->credential(),
                    'responseType' => 'xml',
                    'Tab' => 'IOwn',
                    'OrderBy' => 'SLD',
                    'Display' => (string) self::PAGE_SIZE,
                    'Start' => (string) $start,
                ],
            ]));

            $this->assertNoError($xml);

            // Enom documents <domain> (lowercase); the union keeps a response
            // that capitalizes the element from silently emptying the list.
            $nodes = $xml->xpath('//domain | //Domain') ?: [];
            if ($nodes === []) {
                break;
            }

            foreach ($nodes as $node) {
                $domain = $this->domain($node);
                if ($domain === null || isset($seen[$domain->domain])) {
                    continue;
                }
                $seen[$domain->domain] = true;
                $domains[] = $domain;
            }

            $total = $this->total($xml);
            $count = count($nodes);
            $start += $count;

            // NextRecords empty/absent means the response was the last page; it
            // can also be 0 when the server reports the end explicitly.
            $next = $this->text($xml, ['GetDomains/NextRecords', 'NextRecords', 'nextRecords']);
            if ($next !== null) {
                if ((int) $next <= 0) {
                    break;
                }
            } elseif ($count < self::PAGE_SIZE) {
                break;
            }

            if ($total !== null && $total > 0 && $start > $total) {
                break;
            }
        }

        return $domains;
    }

    private function assertNoError(SimpleXMLElement $xml): void
    {
        $errorCount = (int) ($this->text($xml, ['ErrCount', 'errors/ErrCount']) ?? 0);
        if ($errorCount <= 0) {
            return;
        }

        $error = $this->text($xml, ['Err1', 'errors/Err1', 'Error']) ?? 'Unknown ENOM error';
        $message = 'ENOM: ' . $error;
        if (preg_match('/(login|log in|password|token|auth|credential|invalid)/i', $error) === 1) {
            $message .= ' - check ENOM_UID (account login ID) and ENOM_API_TOKEN; the API token'
                . ' replaces the password. Tokens are created at https://cp.enom.com/apitokens/.';
        }

        throw new RegistrarException($message);
    }

    private function total(SimpleXMLElement $xml): ?int
    {
        $total = $this->text($xml, [
            'GetDomains/TotalDomainCount',
            'TotalDomainCount',
            'GetDomains/DomainCount',
            'DomainCount',
        ]);

        return $total === null || !is_numeric($total) ? null : (int) $total;
    }

    private function domain(SimpleXMLElement $node): ?RegistrarDomain
    {
        $name = $this->text($node, ['DomainName', 'name']);
        if ($name === null) {
            $sld = $this->text($node, ['sld', 'SLD']);
            $tld = $this->text($node, ['tld', 'TLD']);
            $name = ($sld !== null && $tld !== null) ? $sld . '.' . $tld : null;
        }
        if ($name === null) {
            return null;
        }

        $providerStatus = $this->text($node, ['status', 'Status', 'DomainStatus']);
        $expires = $this->date($this->text($node, [
            'expiration-date',
            'ExpirationDate',
            'expirationDate',
            'Expiration',
            'Expires',
        ]));

        return new RegistrarDomain(
            $this->id(),
            $this->account(),
            strtolower(ltrim(trim($name), '.')),
            $this->text($node, ['DomainNameID', 'DomainID', 'DomainId', 'ID', 'id']),
            // GetDomains has no status field: a future expiry is active, a past
            // one is expired (the same derivation OpenSRS uses for type=list).
            DomainStatus::fromProvider($providerStatus ?? 'active', $expires),
            $providerStatus,
            [],
            $this->text($node, ['renewalMode', 'RenewalMode', 'Renew']),
            $expires,
            null,
            $this->boolOrNull($this->text($node, ['auto-renew', 'AutoRenew', 'autoRenew', 'AutoRenewEnabled'])),
            $this->boolOrNull($this->text($node, ['lockstatus', 'LockStatus', 'lock', 'Lock', 'IsLocked'])),
            []
        );
    }
}
