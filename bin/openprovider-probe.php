<?php

declare(strict_types=1);

/**
 * OpenProvider (REST v1) diagnostics.
 *
 * The API answers {code, data, desc}. GET /v1/domains puts the list in
 * data.results and the count in data.total, so reading `data` as the list
 * returns zero domains even though the account has some. This probe prints the
 * login result, one page of the domain list and the adapter count, so "0
 * domains" can be attributed to authentication, to the envelope, or to an
 * account that really has no domains.
 *
 * Usage:
 *   php bin/openprovider-probe.php
 *   php bin/openprovider-probe.php --raw
 *   php bin/openprovider-probe.php --endpoint=https://api.openprovider.eu
 *
 * The password and the token are never printed.
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/dbconfig.php';

use DomainSolutions\Http\CurlHttpClient;
use DomainSolutions\Registrar\OpenProviderRegistrar;
use DomainSolutions\Registrar\RegistrarException;

/**
 * @param list<string> $lines
 */
function probe_out(array $lines, bool $error = false): void
{
    $stream = $error ? STDERR : STDOUT;
    foreach ($lines as $line) {
        fwrite($stream, $line . PHP_EOL);
    }
}

function probe_mask(string $value): string
{
    $length = strlen($value);
    if ($length === 0) {
        return '(empty)';
    }
    if ($length <= 6) {
        return str_repeat('*', $length);
    }

    return substr($value, 0, 2) . str_repeat('*', max(1, $length - 4)) . substr($value, -2);
}

/**
 * @return list<string>
 */
function probe_value_warnings(string $raw, string $label): array
{
    $warnings = [];
    if ($raw !== trim($raw)) {
        $warnings[] = $label . ' has leading/trailing whitespace in the environment; the app trims it, but fix the .env entry.';
    }
    if (str_contains($raw, "\r") || str_contains($raw, "\n")) {
        $warnings[] = $label . ' contains CR/LF characters (Windows line ending in .env?).';
    }
    if (preg_match('/^["\']|["\']$/', $raw) === 1) {
        $warnings[] = $label . ' looks quoted; remove the quotes in .env, they become part of the value.';
    }

    return $warnings;
}

/**
 * @return array<string, mixed>|list<mixed>|null
 */
function probe_json(string $body): ?array
{
    $json = json_decode($body, true);

    return is_array($json) ? $json : null;
}

/**
 * @param array<string, mixed>|list<mixed>|null $json
 */
function probe_code(?array $json): ?int
{
    if ($json === null || !isset($json['code']) || !is_numeric($json['code'])) {
        return null;
    }

    return (int) $json['code'];
}

/**
 * @param array<string, mixed>|list<mixed>|null $json
 */
function probe_desc(?array $json): string
{
    if ($json === null || !isset($json['desc']) || !is_string($json['desc'])) {
        return '(none)';
    }

    $desc = trim($json['desc']);

    return $desc === '' ? '(empty)' : $desc;
}

$options = getopt('', ['help', 'endpoint::', 'raw']);
if (isset($options['help'])) {
    probe_out([
        'Usage: php bin/openprovider-probe.php [--raw] [--endpoint=url]',
        '',
        '  (no flags)      use OPENPROVIDER_API_URL (https://api.openprovider.eu)',
        '  --raw           print the raw login and domain-list replies',
        '  --endpoint=url  override OPENPROVIDER_API_URL for the probe',
        '',
        'Reads OPENPROVIDER_USERNAME + OPENPROVIDER_PASSWORD from the environment.',
        'The domain list lives at data.results with the count at data.total.',
    ]);

    exit(0);
}

$endpoint = isset($options['endpoint']) && is_string($options['endpoint']) && $options['endpoint'] !== ''
    ? rtrim($options['endpoint'], '/')
    : rtrim(OPENPROVIDER_API_URL, '/');

$username = trim(OPENPROVIDER_USERNAME);
$password = trim(OPENPROVIDER_PASSWORD);

if ($username === '' || $password === '') {
    probe_out([
        'OPENPROVIDER_USERNAME and OPENPROVIDER_PASSWORD must both be set.',
        'Use the API user created under Tools > API users, not the panel login.',
    ], true);
    exit(2);
}

$warnings = array_merge(
    probe_value_warnings(OPENPROVIDER_USERNAME, 'OPENPROVIDER_USERNAME'),
    probe_value_warnings(OPENPROVIDER_PASSWORD, 'OPENPROVIDER_PASSWORD')
);

$client = new CurlHttpClient(REGISTRAR_TIMEOUT);
$raw = array_key_exists('raw', $options);
$report = [
    '== OpenProvider probe ==',
    'endpoint      : ' . $endpoint,
    'username      : ' . probe_mask($username) . ' (length ' . strlen($username) . ')',
    'password      : ' . str_repeat('*', 8) . ' (length ' . strlen($password) . ', no characters printed)',
];
foreach ($warnings as $warning) {
    $report[] = 'WARNING       : ' . $warning;
}
probe_out($report);

probe_out(['', '-- 1/3 POST /v1/auth/login --']);
$login = $client->request('POST', $endpoint . '/v1/auth/login', [
    'json' => ['username' => $username, 'password' => $password],
    'retries' => 0,
]);
$loginJson = probe_json($login->body);
$loginCode = probe_code($loginJson);
$token = $loginJson['data']['token'] ?? $loginJson['token'] ?? null;
$token = is_string($token) ? trim($token) : null;
probe_out([
    'HTTP status   : ' . $login->status,
    'code          : ' . ($loginCode ?? '(none)'),
    'desc          : ' . probe_desc($loginJson),
    'token         : ' . ($token !== null && $token !== '' ? probe_mask($token) . ' (length ' . strlen($token) . ')' : '(none)'),
]);
if ($raw) {
    probe_out(['', '-- login raw body --', $login->body]);
}

if ($login->status >= 400 || $loginCode !== 0 || $token === null || $token === '') {
    probe_out([
        '',
        'VERDICT: authentication failed, so the domain list cannot be read.',
        '* Use an API user (Tools > API users) with access to the domains, not the panel login.',
        '* IP access lists and 2FA settings on the account can reject a valid password.',
        '* A non-JSON body usually means a proxy, WAF or a wrong --endpoint/path.',
    ], true);
    exit(1);
}

probe_out(['', '-- 2/3 GET /v1/domains?limit=1&offset=0 (envelope) --']);
$list = $client->request('GET', $endpoint . '/v1/domains?limit=1&offset=0', [
    'headers' => ['Authorization: Bearer ' . $token, 'Accept: application/json'],
    'retries' => 0,
]);
$listJson = probe_json($list->body);
$listCode = probe_code($listJson);
$listDesc = probe_desc($listJson);
$data = is_array($listJson) && isset($listJson['data']) && is_array($listJson['data']) ? $listJson['data'] : null;
$results = $data !== null && isset($data['results']) && is_array($data['results']) ? $data['results'] : null;
$total = $data !== null && isset($data['total']) && is_numeric($data['total']) ? (int) $data['total'] : null;
$firstName = null;
if ($results !== null && isset($results[0]) && is_array($results[0])) {
    $name = $results[0]['domain'] ?? null;
    if (is_array($name) && isset($name['name'], $name['extension'])) {
        $firstName = $name['name'] . '.' . $name['extension'];
    }
}
probe_out([
    'HTTP status        : ' . $list->status,
    'code               : ' . ($listCode ?? '(none)'),
    'desc               : ' . $listDesc,
    'data.total         : ' . ($total ?? '(absent)'),
    'data.results       : ' . ($results === null ? '(absent)' : count($results) . ' row(s)'),
    'first domain       : ' . ($firstName ?? '(none)'),
]);
if ($raw || $listJson === null) {
    probe_out(['', '-- domain list raw body --', $list->body]);
}

if ($listJson === null) {
    probe_out(['', 'VERDICT: the reply is not JSON. A proxy, WAF or a wrong --endpoint/path answered instead.'], true);
    exit(1);
}
if ($list->status >= 400) {
    probe_out(['', 'VERDICT: the domain list returned HTTP ' . $list->status . ': ' . $listDesc], true);
    exit(1);
}
if ($listCode !== 0) {
    probe_out([
        '',
        'VERDICT: the domain list failed (code ' . ($listCode ?? '?') . '): ' . $listDesc,
        'code 392 is usually permission: the API user cannot read this domain set.',
    ], true);
    exit(1);
}
if ($results === null) {
    probe_out([
        '',
        'VERDICT: the reply has no data.results. The adapter reads data.results and',
        'data.total; if the provider changed the envelope, the sync reports 0 domains',
        'without an error. Capture the body with --raw and report the shape.',
    ], true);
    exit(1);
}


probe_out(['', '-- 3/3 Adapter (pagination + parsing) --']);
$adapterCount = null;
$adapterError = null;
if ($endpoint === rtrim(OPENPROVIDER_API_URL, '/')) {
    try {
        $adapterCount = count((new OpenProviderRegistrar($client))->fetchDomains());
    } catch (RegistrarException $e) {
        $adapterError = $e->getMessage();
    }
    probe_out([
        'OpenProviderRegistrar::fetchDomains(): ' . ($adapterError ?? $adapterCount . ' domain(s)'),
        'endpoint used by the adapter          : ' . rtrim(OPENPROVIDER_API_URL, '/'),
    ]);
} else {
    probe_out([
        'adapter run skipped: it reads OPENPROVIDER_API_URL (' . rtrim(OPENPROVIDER_API_URL, '/') . '),',
        'not --endpoint. Put the endpoint in OPENPROVIDER_API_URL to compare.',
    ]);
}
if ($adapterError !== null) {
    probe_out(['', 'VERDICT: the adapter threw: ' . $adapterError], true);
    exit(1);
}

$exit = 0;
if ($total !== null && $total > 0 && $results === []) {
    $exit = 1;
    $verdict = [
        'VERDICT: data.total is ' . $total . ' but data.results is empty: the paging parameters',
        '(limit/offset) or the envelope changed, and the sync would report 0 domains.',
    ];
} elseif ($total !== null && $total > 0 && $adapterCount === 0) {
    $exit = 1;
    $verdict = [
        'VERDICT: the reply contains domains but the adapter returned 0: the parser or the',
        'pagination changed. Capture the body with --raw and open an issue.',
    ];
} elseif ($total === 0) {
    $verdict = [
        'VERDICT: authentication works and data.total is 0: this API user cannot see any',
        'domains. Check the API user\'s permissions in the OpenProvider panel; this is not',
        'an envelope or parser problem.',
    ];
} else {
    $verdict = [
        'VERDICT: OK - authentication works and the reply exposes ' . count($results) . ' row(s)'
        . ($total !== null ? ' of ' . $total : '')
        . ($adapterCount !== null ? '; the adapter returned ' . $adapterCount . '.' : '.'),
    ];
}
probe_out(array_merge([''], $verdict));
exit($exit);

