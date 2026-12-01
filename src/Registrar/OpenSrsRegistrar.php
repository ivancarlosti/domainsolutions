<?php

declare(strict_types=1);

namespace DomainSolutions\Registrar;

use DomainSolutions\Http\HttpClientInterface;
use SimpleXMLElement;

final class OpenSrsRegistrar extends AbstractRegistrar
{
    /** Page size we ask for; `limit` only caps rows per page (no documented maximum). */
    private const PAGE_SIZE = 100;

    /** Hard stop so a broken remainder flag cannot loop forever (100 x 100 domains). */
    private const MAX_PAGES = 100;

    /**
     * `type=list` requires min_to_expiry/max_to_expiry: the range, in days, around
     * the expiry date. Negative values mean days past expiry (min defaults to 0),
     * so a wide window is used to include domains already in their grace period.
     */
    private const MIN_DAYS_TO_EXPIRY = -3650;
    private const MAX_DAYS_TO_EXPIRY = 36500;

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
        return $this->username() !== '' ? $this->username() : 'default';
    }

    public function capabilities(): RegistrarCapabilities
    {
        // `type=list` returns no nameserver records; status is derived from expiry.
        return new RegistrarCapabilities(true, true, true, true, false, true);
    }

    public function configured(): bool
    {
        return $this->username() !== '' && $this->apiKey() !== '';
    }

    /**
     * Credentials pasted into `.env` (or a Docker secret) often carry a trailing
     * space or CRLF, which silently breaks the signature and yields
     * "Authentication Error" (410/415) from OpenSRS.
     */
    private function username(): string
    {
        return trim(OPENSRS_USERNAME);
    }

    private function apiKey(): string
    {
        return trim(OPENSRS_API_KEY);
    }

    public function fetchDomains(): array
    {
        if (!$this->configured()) {
            throw new RegistrarException('OpenSRS credentials are not configured.');
        }

        try {
            return $this->fetchDomainsByTypeList();
        } catch (RegistrarException $e) {
            // A reseller account can still get 415 for the legacy `type=list`
            // command when OpenSRS resolves it through the end-user/cookie path.
            // GET_DOMAINS_BY_EXPIREDATE is the reseller-level listing command.
            if (!str_contains($e->getMessage(), '(code 415)')) {
                throw $e;
            }

            return $this->fetchDomainsByExpiry();
        }
    }

    /**
     * Legacy `GET DOMAIN type=list`; kept first for accounts where it works.
     *
     * @return list<RegistrarDomain>
     */
    private function fetchDomainsByTypeList(): array
    {
        $domains = [];
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $data = $this->request([
                'type' => 'list',
                'limit' => self::PAGE_SIZE,
                'page' => $page,
                'min_to_expiry' => self::MIN_DAYS_TO_EXPIRY,
                'max_to_expiry' => self::MAX_DAYS_TO_EXPIRY,
            ]);

            $attributes = $data['attributes'] ?? null;
            if (!is_array($attributes)) {
                break;
            }

            $details = $this->extendedResults($attributes['ext_results'] ?? null);
            $names = $this->domainNames($attributes['domain_list'] ?? null, $details);
            if ($names === []) {
                break;
            }

            foreach ($names as $name) {
                $domains[] = $this->domain($name, $details[$name] ?? []);
            }

            // `remainder` is 1 while OpenSRS still has pages left.
            if ($this->boolOrNull($attributes['remainder'] ?? null) !== true) {
                break;
            }
        }

        return $domains;
    }

    /**
     * Reseller-level listing: domains expiring in the range, with expiry flags.
     *
     * @return list<RegistrarDomain>
     */
    private function fetchDomainsByExpiry(): array
    {
        $expFrom = date('Y-m-d', strtotime(self::MIN_DAYS_TO_EXPIRY . ' days'));
        $expTo = date('Y-m-d', strtotime(self::MAX_DAYS_TO_EXPIRY . ' days'));
        $domains = [];

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $data = $this->request([
                'exp_from' => $expFrom,
                'exp_to' => $expTo,
                'limit' => self::PAGE_SIZE,
                'page' => $page,
            ], 'GET_DOMAINS_BY_EXPIREDATE');

            $attributes = $data['attributes'] ?? null;
            if (!is_array($attributes)) {
                break;
            }

            $entries = $attributes['exp_domains'] ?? null;
            if (!is_array($entries)) {
                break;
            }

            $details = [];
            $names = [];
            foreach ($entries as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $name = $entry['name'] ?? null;
                if (!is_string($name) || trim($name) === '') {
                    continue;
                }
                $name = strtolower(trim($name));
                $names[] = $name;
                $details[$name] = $entry;
            }
            if ($names === []) {
                break;
            }

            foreach ($names as $name) {
                $domains[] = $this->domain($name, $details[$name] ?? []);
            }

            if ($this->boolOrNull($attributes['remainder'] ?? null) !== true) {
                break;
            }
        }

        return $domains;
    }

    /**
     * Sends an `object=DOMAIN` command and returns the data_block map.
     *
     * @param array<string, scalar> $attributes
     * @return array<string, mixed>
     */
    private function request(array $attributes, string $action = 'GET'): array
    {
        // OpenSRS authenticates with md5(md5(body . key) . key) over the exact bytes POSTed.
        $xml = OpenSrsEnvelope::compact($action, $attributes);
        $apiKey = $this->apiKey();
        $signature = md5(md5($xml . $apiKey) . $apiKey);

        $response = $this->send('POST', rtrim(OPENSRS_API_URL, '/'), [
            'headers' => [
                'Content-Type: text/xml',
                'Accept: text/xml',
                'X-Username: ' . $this->username(),
                'X-Signature: ' . $signature,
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

        $this->assertSuccess($value);

        return $value;
    }

    /**
     * OpenSRS reports failures in the payload (HTTP 200) via is_success/response_code.
     *
     * @param array<string, mixed> $data
     */
    private function assertSuccess(array $data): void
    {
        $success = $data['is_success'] ?? null;
        $code = isset($data['response_code']) && is_scalar($data['response_code']) ? (int) $data['response_code'] : null;
        $legacy = $data['response'] ?? null;
        $legacyError = is_array($legacy) && strtolower((string) ($legacy['stat'] ?? '')) === 'error';

        $failed = $legacyError
            || ($success !== null && trim((string) $success) !== '1')
            || ($success === null && $code !== null && $code >= 400);
        if (!$failed) {
            return;
        }

        $text = $data['response_text'] ?? (is_array($legacy) ? ($legacy['text'] ?? null) : null);
        $detail = is_scalar($text) && trim((string) $text) !== '' ? trim((string) $text) : 'request failed';
        if ($code !== null && $code >= 400) {
            $detail .= ' (code ' . $code . ')';
        }

        throw new RegistrarException('OpenSRS: ' . $detail . $this->authenticationHint($code, $detail));
    }

    /**
     * Codes below were measured against both XCP hosts (live and horizon):
     * 400 = unknown reseller username, 401 = bad signature, 415 = credential
     * resolved to an end-user, 460 = credential headers missing.
     */
    private function authenticationHint(?int $code, string $detail): string
    {
        $probe = ' Run `php bin/opensrs-probe.php` (or `docker exec domainsolutions php'
            . ' /var/www/html/bin/opensrs-probe.php`) to inspect the signed request.';
        if ($code === 401) {
            return ' - OpenSRS found the reseller but rejected the signature: re-copy OPENSRS_API_KEY'
                . ' from Account Settings > API on that profile (test and live keys differ, and'
                . ' generating a new key invalidates the previous one).' . $probe;
        }
        if ($code === 400 && stripos($detail, 'credentials for reseller') !== false) {
            return ' - OpenSRS does not know this reseller username: use the login shown in the panel'
                . ' (e.g. `reseller-user`), not the account email, and remove trailing spaces.' . $probe;
        }
        if ($code === 400 && stripos($detail, 'ip') !== false) {
            return ' - the request arrived from an IP that is not allowed: add the address printed by'
                . ' `--check-ip` to Account Settings > IP Access Rules (live host only).' . $probe;
        }
        if ($code === 415) {
            return ' - OpenSRS resolved the credential to an end-user instead of a reseller:'
                . ' OPENSRS_USERNAME must be the reseller login that owns OPENSRS_API_KEY.' . $probe;
        }
        if ($code === 410) {
            return ' - reseller authentication failed: check OPENSRS_USERNAME, OPENSRS_API_KEY and'
                . ' the IP allow-list in the OpenSRS panel.' . $probe;
        }
        if ($code === 460 && stripos($detail, 'header') !== false) {
            return ' - OpenSRS did not receive the credential headers: OPENSRS_USERNAME and'
                . ' OPENSRS_API_KEY are empty or malformed.';
        }

        return '';
    }

    /**
     * Flattens ext_results ([0 => [domain => details]]) into [domain => details].
     *
     * @return array<string, array<string, mixed>>
     */
    private function extendedResults(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            foreach ($entry as $name => $info) {
                if (!is_string($name) || $name === '') {
                    continue;
                }
                $result[strtolower($name)] = is_array($info) ? $info : [];
            }
        }

        return $result;
    }

    /**
     * @param array<string, array<string, mixed>> $details
     * @return list<string>
     */
    private function domainNames(mixed $raw, array $details): array
    {
        $names = [];
        if (is_array($raw)) {
            foreach ($raw as $item) {
                if (is_array($item)) {
                    $item = $item['domain'] ?? $item['name'] ?? null;
                }
                if (is_string($item) && trim($item) !== '') {
                    $names[] = strtolower(trim($item));
                }
            }
        }

        // Some responses only carry ext_results; fall back to its keys.
        if ($names === [] && $details !== []) {
            $names = array_keys($details);
        }

        return array_values(array_unique($names));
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
     * @param array<string, mixed> $details
     */
    private function domain(string $name, array $details): RegistrarDomain
    {
        $expires = $this->date($this->scalar($details['expiredate'] ?? $details['expiry_date'] ?? null));
        // `type=list` uses 0/1; GET_DOMAINS_BY_EXPIREDATE uses N/Y.
        $autoRenew = $this->boolOrNull($details['auto_renew'] ?? $details['f_auto_renew'] ?? null);
        $letExpire = $this->boolOrNull($details['let_expire'] ?? $details['f_let_expire'] ?? null);
        $locked = $this->boolOrNull($details['lock_state'] ?? $details['locked'] ?? null);
        $providerStatus = $this->scalar($details['status'] ?? $details['domain_status'] ?? null);

        // type=list returns no status, so a domain in the profile is active
        // unless the returned expiry date has already passed.
        $status = DomainStatus::fromProvider($providerStatus ?? 'active', $expires);

        return new RegistrarDomain(
            $this->id(),
            $this->account(),
            $name,
            $this->scalar($details['domain_id'] ?? $details['id'] ?? null),
            $status,
            $providerStatus,
            [],
            $letExpire === null ? null : ($letExpire ? 'let_expire' : 'auto_renew'),
            $expires,
            null,
            $autoRenew,
            $locked,
            $this->strings($details['nameservers'] ?? $details['nameserver_list'] ?? [])
        );
    }

    private function scalar(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }
}

