<?php

declare(strict_types=1);

namespace DomainSolutions\Registrar;

use DomainSolutions\Http\HttpClientInterface;
use SimpleXMLElement;

final class OpenSrsRegistrar extends AbstractRegistrar
{
    public function __construct(HttpClientInterface $http)
    {
        parent::__construct($http);
    }

    public function id(): string
    {
        return 'opensrs';
    }

    public function account(): string
    {
        return OPENSRS_USERNAME !== '' ? OPENSRS_USERNAME : 'default';
    }

    public function capabilities(): RegistrarCapabilities
    {
        return new RegistrarCapabilities(true, true, true, true, true, true);
    }

    public function configured(): bool
    {
        return OPENSRS_USERNAME !== '' && OPENSRS_API_KEY !== '';
    }

    public function fetchDomains(): array
    {
        if (!$this->configured()) {
            throw new RegistrarException('OpenSRS credentials are not configured.');
        }

        $domains = [];
        for ($page = 1; $page <= 50; $page++) {
            $data = $this->call('GET_DOMAINS_LIST', ['page' => $page, 'limit' => 100]);
            $response = $data['response'] ?? null;
            if (is_array($response) && strtolower((string) ($response['stat'] ?? 'ok')) === 'error') {
                throw new RegistrarException('OpenSRS: ' . (string) ($response['text'] ?? $response['code'] ?? 'request failed'));
            }

            $attributes = $data['attributes'] ?? $data;
            $list = $attributes['domains'] ?? $attributes['domain_list'] ?? $attributes['results'] ?? null;
            if (!is_array($list)) {
                break;
            }
            if (isset($list['domain']) || isset($list['name'])) {
                $list = [$list];
            }
            foreach ($list as $item) {
                if (is_array($item)) {
                    $domain = $this->domain($item);
                    if ($domain !== null) {
                        $domains[] = $domain;
                    }
                }
            }
            if (count($list) < 100) {
                break;
            }
        }

        return $domains;
    }

    /**
     * @param array<string, scalar> $attributes
     * @return array<string, mixed>
     */
    private function call(string $action, array $attributes): array
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' .
            '<!DOCTYPE OPS_envelope SYSTEM "ops.dtd">' .
            '<OPS_envelope><header><version>0.9</version></header><body><data_block><dt_assoc>' .
            '<item key="protocol">XCP</item>' .
            '<item key="action">' . htmlspecialchars($action, ENT_XML1) . '</item>' .
            '<item key="object">DOMAIN</item>' .
            '<item key="attributes"><dt_assoc>';
        foreach ($attributes as $key => $value) {
            $xml .= '<item key="' . htmlspecialchars((string) $key, ENT_XML1) . '">' . htmlspecialchars((string) $value, ENT_XML1) . '</item>';
        }
        $xml .= '</dt_assoc></item></dt_assoc></data_block></body></OPS_envelope>';

        $response = $this->send('POST', rtrim(OPENSRS_API_URL, '/'), [
            'headers' => [
                'Content-Type: text/xml',
                'Accept: text/xml',
                'X-Username: ' . OPENSRS_USERNAME,
                'X-API-Key: ' . OPENSRS_API_KEY,
            ],
            'body' => $xml,
        ]);
        $parsed = $this->xml($response);
        $dataBlock = $parsed->xpath('//data_block');
        if (!is_array($dataBlock) || !isset($dataBlock[0])) {
            throw new RegistrarException('OpenSRS returned an unexpected envelope.');
        }
        $value = $this->xmlValue($dataBlock[0]);
        if (!is_array($value)) {
            throw new RegistrarException('OpenSRS returned an empty response.');
        }

        return $value;
    }

    private function xmlValue(SimpleXMLElement $node): mixed
    {
        $name = $node->getName();
        if ($name === 'data_block' || $name === 'OPS_envelope' || $name === 'body') {
            $children = $node->children();
            return $children->count() > 0 ? $this->xmlValue($children[0]) : null;
        }

        if ($name === 'dt_assoc') {
            $result = [];
            foreach ($node->item as $item) {
                $key = (string) $item['key'];
                if ($key !== '') {
                    $result[$key] = $this->xmlValue($item);
                }
            }
            return $result;
        }

        if ($name === 'dt_array') {
            $result = [];
            foreach ($node->item as $item) {
                $result[] = $this->xmlValue($item);
            }
            return $result;
        }

        if ($name === 'item') {
            $children = $node->children();
            if ($children->count() > 0) {
                return $this->xmlValue($children[0]);
            }
            return trim((string) $node);
        }

        return trim((string) $node);
    }

    /**
     * @param array<string, mixed> $item
     */
    private function domain(array $item): ?RegistrarDomain
    {
        $name = $item['domain'] ?? $item['name'] ?? $item['domain_name'] ?? null;
        if (!is_string($name) || $name === '') {
            return null;
        }

        $providerStatus = $item['status'] ?? $item['domain_status'] ?? null;
        $expires = $this->date(isset($item['expiredate'])
            ? (string) $item['expiredate']
            : (isset($item['expiry_date']) ? (string) $item['expiry_date'] : null));
        $registry = $item['registry_status'] ?? $item['registry_statuses'] ?? [];

        return new RegistrarDomain(
            $this->id(),
            $this->account(),
            strtolower($name),
            isset($item['domain_id']) ? (string) $item['domain_id'] : (isset($item['id']) ? (string) $item['id'] : null),
            DomainStatus::fromProvider(is_scalar($providerStatus) ? (string) $providerStatus : null, $expires),
            is_scalar($providerStatus) ? (string) $providerStatus : null,
            $this->strings($registry),
            isset($item['renewal_mode']) && is_scalar($item['renewal_mode']) ? (string) $item['renewal_mode'] : null,
            $expires,
            $this->date(isset($item['renewal_date']) ? (string) $item['renewal_date'] : null),
            $this->boolOrNull($item['auto_renew'] ?? $item['auto_renewal'] ?? null),
            $this->boolOrNull($item['lock'] ?? $item['locked'] ?? null),
            $this->strings($item['nameservers'] ?? $item['nameserver_list'] ?? [])
        );
    }
}

