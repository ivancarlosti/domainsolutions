<?php

declare(strict_types=1);

namespace DomainSolutions\Registrar;

use DomainSolutions\Http\HttpClientInterface;
use SimpleXMLElement;

final class EnomRegistrar extends AbstractRegistrar
{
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
        return ENOM_UID !== '' ? ENOM_UID : 'default';
    }

    public function capabilities(): RegistrarCapabilities
    {
        return new RegistrarCapabilities(true, true, false, false, false, true);
    }

    public function configured(): bool
    {
        return ENOM_UID !== '' && ENOM_PW !== '';
    }

    public function fetchDomains(): array
    {
        if (!$this->configured()) {
            throw new RegistrarException('ENOM credentials are not configured.');
        }

        $response = $this->send('POST', ENOM_API_URL, [
            'form' => [
                'command' => 'GetDomains',
                'uid' => ENOM_UID,
                'pw' => ENOM_PW,
                'responseType' => 'xml',
            ],
        ]);
        $xml = $this->xml($response);

        $errorCount = (int) ($this->text($xml, ['ErrCount', 'errors/ErrCount']) ?? 0);
        if ($errorCount > 0) {
            $error = $this->text($xml, ['Err1', 'errors/Err1', 'Error']) ?? 'Unknown ENOM error';
            throw new RegistrarException('ENOM: ' . $error);
        }

        $nodes = $xml->xpath('//Domain') ?: [];
        $domains = [];
        foreach ($nodes as $node) {
            $domain = $this->domain($node);
            if ($domain !== null) {
                $domains[] = $domain;
            }
        }

        return $domains;
    }

    private function domain(SimpleXMLElement $node): ?RegistrarDomain
    {
        $name = $this->text($node, ['DomainName', 'Name', 'Domain']);
        if ($name === null) {
            $sld = $this->text($node, ['SLD', 'sld']);
            $tld = $this->text($node, ['TLD', 'tld']);
            $name = ($sld !== null && $tld !== null) ? $sld . '.' . $tld : null;
        }
        if ($name === null) {
            return null;
        }

        $providerStatus = $this->text($node, ['Status', 'DomainStatus', 'RegistryStatus']);
        $expires = $this->date($this->text($node, ['ExpirationDate', 'Expiration', 'Expires', 'ExpirationDateUTC']));

        return new RegistrarDomain(
            $this->id(),
            $this->account(),
            strtolower(ltrim($name, '.')),
            $this->text($node, ['DomainID', 'DomainId', 'ID']),
            DomainStatus::fromProvider($providerStatus, $expires),
            $providerStatus,
            [],
            $this->text($node, ['RenewalMode', 'Renew']),
            $expires,
            null,
            $this->boolOrNull($this->text($node, ['AutoRenew', 'AutoRenewEnabled'])),
            $this->boolOrNull($this->text($node, ['Lock', 'IsLocked'])),
            []
        );
    }
}
