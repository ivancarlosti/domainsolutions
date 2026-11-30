<?php

declare(strict_types=1);

/**
 * OpenSRS XCP diagnostics: prints the exact request the adapter sends and the
 * raw response, then explains the usual authentication failures.
 *
 * Usage:
 *   php bin/opensrs-probe.php                          # same type=list call the sync makes
 *   php bin/opensrs-probe.php --lookup                 # official minimal LOOKUP payload
 *   php bin/opensrs-probe.php --domain=example.com     # add the `domain` attribute
 *   php bin/opensrs-probe.php --endpoint=https://horizon.opensrs.net:55443
 *
 * The API key is never printed; only its length and character class are shown.
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/dbconfig.php';

const PROBE_PAGE_SIZE = 100;
const PROBE_MIN_DAYS = -3650;
const PROBE_MAX_DAYS = 36500;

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
 * @param array<string, scalar> $attributes
 */
function probe_envelope(string $action, array $attributes): string
{
    $xml = '<?xml version="1.0" encoding="UTF-8"?>' .
        '<!DOCTYPE OPS_envelope SYSTEM "ops.dtd">' .
        '<OPS_envelope><header><version>0.9</version></header><body><data_block><dt_assoc>' .
        '<item key="protocol">XCP</item>' .
        '<item key="action">' . $action . '</item>' .
        '<item key="object">DOMAIN</item>' .
        '<item key="attributes"><dt_assoc>';
    foreach ($attributes as $key => $value) {
        $xml .= '<item key="' . htmlspecialchars((string) $key, ENT_XML1 | ENT_QUOTES) . '">'
            . htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES) . '</item>';
    }

    return $xml . '</dt_assoc></item></dt_assoc></data_block></body></OPS_envelope>';
}

/**
 * @return array{is_success: ?string, response_code: ?string, response_text: ?string, count: ?string, remainder: ?string, domains: list<string>}
 */
function probe_parse(string $body): array
{
    $previous = libxml_use_internal_errors(true);
    $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if ($xml === false) {
        return [
            'is_success' => null,
            'response_code' => null,
            'response_text' => null,
            'count' => null,
            'remainder' => null,
            'domains' => [],
        ];
    }

    $pick = static function (string $path) use ($xml): ?string {
        $found = $xml->xpath($path);
        if (!is_array($found) || !isset($found[0])) {
            return null;
        }
        $value = trim((string) $found[0]);

        return $value === '' ? null : $value;
    };

    $domains = [];
    $found = $xml->xpath('//attributes/dt_assoc/item[@key="domain_list"]/dt_array/item');
    if (is_array($found)) {
        foreach ($found as $item) {
            $value = trim((string) $item);
            if ($value !== '') {
                $domains[] = $value;
            }
        }
    }

    return [
        'is_success' => $pick('//data_block/dt_assoc/item[@key="is_success"]'),
        'response_code' => $pick('//data_block/dt_assoc/item[@key="response_code"]'),
        'response_text' => $pick('//data_block/dt_assoc/item[@key="response_text"]'),
        'count' => $pick('//attributes/dt_assoc/item[@key="count"]'),
        'remainder' => $pick('//attributes/dt_assoc/item[@key="remainder"]'),
        'domains' => $domains,
    ];
}

/**
 * @return list<string>
 */
function probe_hints(?string $code, string $text): array
{
    $hints = [
        '410' => 'Reseller authentication failed: the API key or X-Username was rejected. Test and live keys are different, so a key copied from the test panel fails on the live host.',
        '415' => 'OpenSRS treated the call as an end-user (registrant) request: it did not accept the reseller signature. Check for an API key from the other environment, a key with stray whitespace, or an end-user username in X-Username.',
        '400' => 'Generic error. Got: ' . ($text !== '' ? $text : 'no text'),
        '300' => 'Rate limited by OpenSRS; retry later.',
        '310' => 'Too many simultaneous connections from this account.',
        '465' => 'Invalid data in the request attributes (check the saved .env values).',
        '480' => 'The domain is not owned by this reseller profile.',
    ];

    $result = [];
    if ($code !== null && isset($hints[$code])) {
        $result[] = $hints[$code];
    }
    if (stripos($text, 'ip address') !== false) {
        $result[] = 'Whitelist this server public IP under manage.opensrs.com > Account Settings > IP Access Rules.';
    }

    return $result;
}

$options = getopt('', ['help', 'lookup::', 'domain::', 'endpoint::']);
if (isset($options['help'])) {
    probe_out([
        'Usage: php bin/opensrs-probe.php [--lookup[=domain]] [--domain=domain] [--endpoint=url]',
        '',
        '  (no flags)      send the same action=GET / type=list request the sync uses',
        '  --lookup[=d]    send the minimal LOOKUP payload from the OpenSRS quick-start',
        '  --domain=d      include an <item key="domain">d</item> attribute',
        '  --endpoint=url  override OPENSRS_API_URL (e.g. the horizon test host)',
    ]);

    exit(0);
}

$endpoint = isset($options['endpoint']) && is_string($options['endpoint']) && $options['endpoint'] !== ''
    ? rtrim($options['endpoint'], '/')
    : rtrim(OPENSRS_API_URL, '/');

$rawUsername = OPENSRS_USERNAME;
$rawKey = OPENSRS_API_KEY;
$username = trim($rawUsername);
$apiKey = trim($rawKey);

if ($username === '' || $apiKey === '') {
    probe_out(['OPENSRS_USERNAME and OPENSRS_API_KEY must both be set (env or *_FILE secret).'], true);
    exit(2);
}

$warnings = array_merge(
    probe_value_warnings($rawUsername, 'OPENSRS_USERNAME'),
    probe_value_warnings($rawKey, 'OPENSRS_API_KEY')
);
if (preg_match('/^[A-Za-z0-9._-]{1,64}$/', $username) !== 1) {
    $warnings[] = 'OPENSRS_USERNAME contains characters outside [A-Za-z0-9._-]; use the reseller username shown in the panel.';
}
if (preg_match('/^[A-Za-z0-9]{16,64}$/', $apiKey) !== 1) {
    $warnings[] = 'OPENSRS_API_KEY is not a plain alphanumeric token; check for spaces, quotes or a truncated copy.';
}

$isLookup = array_key_exists('lookup', $options);
$domain = isset($options['domain']) && is_string($options['domain']) && $options['domain'] !== ''
    ? trim($options['domain'])
    : null;

if ($isLookup) {
    $lookupDomain = isset($options['lookup']) && is_string($options['lookup']) && $options['lookup'] !== ''
        ? trim($options['lookup'])
        : 'opensrs-probe-' . bin2hex(random_bytes(4)) . '.com';
    $action = 'LOOKUP';
    $attributes = ['domain' => $lookupDomain];
} else {
    $action = 'GET';
    $attributes = [
        'type' => 'list',
        'limit' => PROBE_PAGE_SIZE,
        'page' => 0,
        'min_to_expiry' => PROBE_MIN_DAYS,
        'max_to_expiry' => PROBE_MAX_DAYS,
    ];
    if ($domain !== null) {
        $attributes['domain'] = $domain;
    }
}

$body = probe_envelope($action, $attributes);
$signature = md5(md5($body . $apiKey) . $apiKey);
$headers = [
    'Content-Type: text/xml',
    'Accept: text/xml',
    'X-Username: ' . $username,
    'X-Signature: ' . $signature,
];

$report = [
    '== OpenSRS probe ==',
    'endpoint      : ' . $endpoint,
    'X-Username    : ' . probe_mask($username) . ' (length ' . strlen($username) . ')',
    'API key       : ' . str_repeat('*', 8) . ' (length ' . strlen($apiKey) . ', no characters printed)',
    'action        : ' . $action,
    'mode          : ' . ($isLookup ? 'LOOKUP (credential check)' : 'GET DOMAIN type=list (same as sync)'),
];
foreach ($warnings as $warning) {
    $report[] = 'WARNING       : ' . $warning;
}
$report[] = '';
$report[] = '-- request body --';
$report[] = $body;
$report[] = '';
$report[] = '-- request headers --';
foreach ($headers as $header) {
    $report[] = $header;
}
$report[] = '';
probe_out($report);

$client = new \DomainSolutions\Http\CurlHttpClient(REGISTRAR_TIMEOUT);
$response = $client->request('POST', $endpoint, [
    'headers' => $headers,
    'body' => $body,
    'retries' => 0,
]);

$result = probe_parse($response->body);
probe_out([
    '-- response --',
    'HTTP status   : ' . $response->status,
    'Content-Type  : ' . ($response->header('content-type') ?? '(none)'),
    'is_success    : ' . ($result['is_success'] ?? '(none)'),
    'response_code : ' . ($result['response_code'] ?? '(none)'),
    'response_text : ' . ($result['response_text'] ?? '(none)'),
    'count         : ' . ($result['count'] ?? '(none)'),
    'remainder     : ' . ($result['remainder'] ?? '(none)'),
    'domains       : ' . count($result['domains']),
]);
foreach ($result['domains'] as $name) {
    probe_out(['  - ' . $name]);
}
probe_out(['', '-- raw body --', $response->body]);

$hints = probe_hints($result['response_code'], (string) $result['response_text']);
if ($response->status === 0) {
    $hints[] = 'No HTTP response: this host cannot reach ' . $endpoint . '. Check outbound access to port 55443 (firewall/proxy/DNS).';
}
if ($hints !== []) {
    probe_out(['', '-- hints --']);
    foreach ($hints as $hint) {
        probe_out(['* ' . $hint]);
    }
    probe_out([
        '',
        'Next:',
        '1. php bin/opensrs-probe.php --lookup',
        '   200/210/211 proves username, signature, TLS and the IP allow-list are correct.',
        '2. php bin/opensrs-probe.php --endpoint=https://horizon.opensrs.net:55443',
        '   If this succeeds while the live host fails, OPENSRS_API_KEY is a test-environment key.',
    ]);
}

$ok = $result['is_success'] === '1' || in_array($result['response_code'], ['200', '210', '211'], true);
exit($ok ? 0 : 1);
