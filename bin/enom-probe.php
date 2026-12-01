<?php

declare(strict_types=1);

/**
 * ENOM (interface.asp) diagnostics.
 *
 * ENOM authenticates with uid + pw, and an API token replaces the password, so
 * a token belongs in the `pw` parameter. This probe prints which credential the
 * app would send (masked), calls CheckLogin, calls GetDomains once, then runs
 * the adapter, so "0 domains" can be attributed to authentication, to the
 * response shape, or to an account that really has no domains.
 *
 * Usage:
 *   php bin/enom-probe.php
 *   php bin/enom-probe.php --test          # resellertest endpoint
 *   php bin/enom-probe.php --raw           # print the raw replies
 *   php bin/enom-probe.php --endpoint=https://resellertest.enom.com/interface.asp
 *   php bin/enom-probe.php --check-ip
 *
 * Neither the password nor the token is printed; only its length.
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/dbconfig.php';

use DomainSolutions\Http\CurlHttpClient;
use DomainSolutions\Registrar\EnomRegistrar;
use DomainSolutions\Registrar\RegistrarException;

const PROBE_TEST_ENDPOINT = 'https://resellertest.enom.com/interface.asp';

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

function probe_xml(string $body): ?SimpleXMLElement
{
    $previous = libxml_use_internal_errors(true);
    $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    return $xml === false ? null : $xml;
}

/**
 * @param list<string> $paths
 */
function probe_field(SimpleXMLElement $xml, array $paths): ?string
{
    foreach ($paths as $path) {
        $found = $xml->xpath($path);
        if (is_array($found) && isset($found[0])) {
            $value = trim((string) $found[0]);
            if ($value !== '') {
                return $value;
            }
        }
    }

    return null;
}

$options = getopt('', ['help', 'endpoint::', 'test', 'raw', 'check-ip']);
if (isset($options['help'])) {
    probe_out([
        'Usage: php bin/enom-probe.php [--test] [--raw] [--endpoint=url] [--check-ip]',
        '',
        '  (no flags)      use ENOM_API_URL (live reseller endpoint)',
        '  --test          use ' . PROBE_TEST_ENDPOINT,
        '  --raw           print the raw CheckLogin and GetDomains replies',
        '  --endpoint=url  override ENOM_API_URL for the probe',
        '  --check-ip      print the public egress IP (ENOM may require it to be allowed)',
        '',
        'Reads ENOM_UID + ENOM_API_TOKEN (fallback ENOM_PW). An API token replaces the',
        'password in the `pw` parameter; create one at https://cp.enom.com/apitokens/.',
    ]);

    exit(0);
}

$endpoint = isset($options['endpoint']) && is_string($options['endpoint']) && $options['endpoint'] !== ''
    ? $options['endpoint']
    : (array_key_exists('test', $options) ? PROBE_TEST_ENDPOINT : ENOM_API_URL);

$uid = trim(ENOM_UID);
$token = trim(ENOM_API_TOKEN);
$password = trim(ENOM_PW);
$credential = $token !== '' ? $token : $password;
$source = $token !== '' ? 'ENOM_API_TOKEN' : 'ENOM_PW';

if ($uid === '' || $credential === '') {
    probe_out([
        'ENOM_UID and one of ENOM_API_TOKEN / ENOM_PW must be set.',
        'ENOM_UID is the account login ID used at cp.enom.com (not the e-mail address).',
        'Create an API token at https://cp.enom.com/apitokens/ and store it in ENOM_API_TOKEN;',
        'it replaces the password in the `pw` parameter.',
    ], true);
    exit(2);
}

$warnings = array_merge(
    probe_value_warnings(ENOM_UID, 'ENOM_UID'),
    probe_value_warnings(ENOM_API_TOKEN, 'ENOM_API_TOKEN'),
    probe_value_warnings(ENOM_PW, 'ENOM_PW')
);
if ($token !== '' && $password !== '') {
    $warnings[] = 'Both ENOM_API_TOKEN and ENOM_PW are set; the app sends ENOM_API_TOKEN. Remove the stale ENOM_PW.';
}
if (str_contains($uid, '@')) {
    $warnings[] = 'ENOM_UID looks like an e-mail address; ENOM expects the account login ID.';
}

$client = new CurlHttpClient(REGISTRAR_TIMEOUT);
$raw = array_key_exists('raw', $options);
$report = [
    '== ENOM probe ==',
    'endpoint      : ' . $endpoint,
    'uid           : ' . probe_mask($uid) . ' (length ' . strlen($uid) . ')',
    'credential    : ' . probe_mask($credential) . ' (length ' . strlen($credential) . ', source ' . $source . ')',
    'contract      : uid + pw, where an API token replaces the password',
];
foreach ($warnings as $warning) {
    $report[] = 'WARNING       : ' . $warning;
}
if (array_key_exists('check-ip', $options)) {
    $ip = $client->request('GET', 'https://api.ipify.org', ['retries' => 0, 'timeout' => 10]);
    $report[] = 'egress IP     : ' . ($ip->status === 200 ? trim($ip->body) : 'unknown (' . trim($ip->body) . ')');
    $report[] = '                ENOM can require this IP to be allowed on the account.';
}
probe_out($report);

probe_out(['', '-- 1/3 CheckLogin (credential only) --']);
$login = $client->request('POST', $endpoint, [
    'form' => ['command' => 'CheckLogin', 'uid' => $uid, 'pw' => $credential, 'responseType' => 'xml'],
    'retries' => 0,
]);
$loginXml = probe_xml($login->body);
$loginErrors = $loginXml === null ? null : (int) (probe_field($loginXml, ['ErrCount', 'errors/ErrCount']) ?? 0);
$loginResult = $loginXml === null ? null : probe_field($loginXml, ['CheckLogin/Login', 'Login']);
$loginError = $loginXml === null ? null : probe_field($loginXml, ['Err1', 'errors/Err1', 'Error']);
$authOk = $loginXml !== null
    && ($loginResult !== null ? strtolower($loginResult) === 'true' : $loginErrors === 0);
probe_out([
    'HTTP status   : ' . $login->status,
    'ErrCount      : ' . ($loginErrors === null ? '(unparsed)' : (string) $loginErrors),
    'Err1          : ' . ($loginError ?? '(none)'),
    'Login         : ' . ($loginResult ?? '(none)'),
]);
if ($raw) {
    probe_out(['', '-- CheckLogin raw body --', $login->body]);
}

if (!$authOk) {
    probe_out([
        '',
        'VERDICT: authentication failed, so GetDomains cannot return domains.',
        '* ENOM_UID must be the account login ID; an e-mail address or a sub-account login is rejected.',
        '* An API token goes in the same `pw` parameter as a password. If this token was',
        '  truncated or revoked, create a new one at https://cp.enom.com/apitokens/.',
        '* The account may need this host IP allowed (see --check-ip).',
        '* --test reruns the same call against ' . PROBE_TEST_ENDPOINT . '; if production',
        '  credentials fail there too, the credential is wrong rather than the environment.',
    ], true);
    exit(1);
}


probe_out(['', '-- 2/3 GetDomains (response shape) --']);
$list = $client->request('POST', $endpoint, [
    'form' => [
        'command' => 'GetDomains',
        'uid' => $uid,
        'pw' => $credential,
        'responseType' => 'xml',
        'Tab' => 'IOwn',
        'OrderBy' => 'SLD',
        'Display' => '1',
        'Start' => '1',
    ],
    'retries' => 0,
]);
$listXml = probe_xml($list->body);
$errCount = $listXml === null ? null : (int) (probe_field($listXml, ['ErrCount', 'errors/ErrCount']) ?? 0);
$err1 = $listXml === null ? null : probe_field($listXml, ['Err1', 'errors/Err1', 'Error']);
$total = $listXml === null ? null : probe_field($listXml, [
    'GetDomains/TotalDomainCount',
    'TotalDomainCount',
    'GetDomains/DomainCount',
    'DomainCount',
]);
$next = $listXml === null ? null : probe_field($listXml, ['GetDomains/NextRecords', 'NextRecords']);
$nodes = $listXml === null ? [] : ($listXml->xpath('//domain | //Domain') ?: []);
$firstName = null;
if (isset($nodes[0])) {
    $sld = probe_field($nodes[0], ['sld', 'SLD']);
    $tld = probe_field($nodes[0], ['tld', 'TLD']);
    $firstName = probe_field($nodes[0], ['DomainName', 'name'])
        ?? ($sld !== null && $tld !== null ? $sld . '.' . $tld : null);
}
probe_out([
    'HTTP status      : ' . $list->status,
    'ErrCount         : ' . ($errCount === null ? '(unparsed)' : (string) $errCount),
    'Err1             : ' . ($err1 ?? '(none)'),
    'TotalDomainCount : ' . ($total ?? '(absent)'),
    'DomainCount      : ' . ($listXml === null ? '(unparsed)' : (probe_field($listXml, ['GetDomains/DomainCount', 'DomainCount']) ?? '(absent)')),
    'NextRecords      : ' . ($next ?? '(empty)'),
    '<domain> nodes   : ' . count($nodes) . (isset($nodes[0]) ? ' (' . $nodes[0]->getName() . ')' : ''),
    'first domain     : ' . ($firstName ?? '(none)'),
]);
if ($raw || $listXml === null) {
    probe_out(['', '-- GetDomains raw body --', $list->body]);
}

if ($listXml === null) {
    probe_out(['', 'VERDICT: the reply is not XML. A proxy, WAF or captive portal answered instead of ENOM.'], true);
    exit(1);
}
if ($errCount !== null && $errCount > 0) {
    probe_out([
        '',
        'VERDICT: GetDomains failed: ' . ($err1 ?? 'unknown error'),
        'CheckLogin passed, so the credential is accepted but the command was rejected.',
    ], true);
    exit(1);
}

probe_out(['', '-- 3/3 Adapter (pagination + parsing) --']);
$adapterCount = null;
$adapterError = null;
if ($endpoint === ENOM_API_URL) {
    try {
        $adapterCount = count((new EnomRegistrar($client))->fetchDomains());
    } catch (RegistrarException $e) {
        $adapterError = $e->getMessage();
    }
    probe_out([
        'EnomRegistrar::fetchDomains(): ' . ($adapterError ?? $adapterCount . ' domain(s)'),
        'endpoint used by the adapter  : ' . ENOM_API_URL,
    ]);
} else {
    probe_out([
        'adapter run skipped: it reads ENOM_API_URL (' . ENOM_API_URL . '), not --endpoint.',
        'Put the endpoint in ENOM_API_URL to compare, or read the shape report above.',
    ]);
}
if ($adapterError !== null) {
    probe_out(['', 'VERDICT: the adapter threw: ' . $adapterError], true);
    exit(1);
}

$exit = 0;
if ($total !== null && (int) $total > 0 && $nodes === []) {
    $exit = 1;
    $verdict = [
        'VERDICT: authentication is fine and the account has ' . $total . ' domain(s), but no <domain>',
        'nodes were found. That is a response-shape problem, and the adapter would report 0',
        'domains without an error. Capture the reply with --raw and report the shape.',
    ];
} elseif ($total !== null && (int) $total > 0 && $adapterCount === 0) {
    $exit = 1;
    $verdict = [
        'VERDICT: the reply contains domains but the adapter returned 0: the parser or the',
        'pagination changed. Capture the reply with --raw and open an issue.',
    ];
} elseif ($total !== null && (int) $total === 0) {
    $verdict = [
        'VERDICT: authentication works and TotalDomainCount is 0: this ENOM account has no',
        'domains under the "I own" tab. This is not an authentication or parser problem.',
    ];
} else {
    $verdict = [
        'VERDICT: OK - authentication works and the reply exposes ' . count($nodes) . ' domain node(s)'
        . ($adapterCount !== null ? '; the adapter returned ' . $adapterCount . '.' : '.'),
    ];
}
probe_out(array_merge([''], $verdict));
exit($exit);

