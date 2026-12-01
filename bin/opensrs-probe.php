<?php

declare(strict_types=1);

/**
 * OpenSRS XCP diagnostics: prints the exact request the adapter sends and the
 * raw response, then explains the usual authentication failures.
 *
 * Usage:
 *   php bin/opensrs-probe.php                          # same type=list call the sync makes
 *   php bin/opensrs-probe.php --lookup                 # official minimal LOOKUP payload
 *   php bin/opensrs-probe.php --lookup=a.nu --pretty   # LOOKUP in the reference client's layout
 *   php bin/opensrs-probe.php --domain=example.com     # add the `domain` attribute
 *   php bin/opensrs-probe.php --endpoint=https://horizon.opensrs.net:55443
 *   php bin/opensrs-probe.php --sign-only              # print the signature, send nothing
 *   php bin/opensrs-probe.php --sign-only --body-file=body.xml
 *   php bin/opensrs-probe.php --sign-only --body-file=body.xml --expect=<hex>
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
 * libcurl honours these by default, so a forward proxy silently changes the
 * source IP OpenSRS sees and can rewrite or drop the X-* headers.
 *
 * @return list<string>
 */
function probe_proxy_env(): array
{
    $keys = ['HTTPS_PROXY', 'https_proxy', 'HTTP_PROXY', 'http_proxy', 'ALL_PROXY', 'all_proxy', 'NO_PROXY', 'no_proxy'];
    $found = [];
    foreach ($keys as $key) {
        $value = getenv($key);
        if (!is_string($value) || $value === '') {
            continue;
        }
        $found[] = $key . '=' . (string) preg_replace('#//[^/@]+@#', '//***@', $value);
    }

    return $found;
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
function probe_envelope(string $action, array $attributes, bool $pretty = false): string
{
    return $pretty
        ? \DomainSolutions\Registrar\OpenSrsEnvelope::pretty($action, $attributes)
        : \DomainSolutions\Registrar\OpenSrsEnvelope::compact($action, $attributes);
}

/**
 * @return array{is_success: ?string, response_code: ?string, response_text: ?string, object: ?string, action: ?string, count: ?string, remainder: ?string, domains: list<string>}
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
            'object' => null,
            'action' => null,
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
        'object' => $pick('//data_block/dt_assoc/item[@key="object"]'),
        'action' => $pick('//data_block/dt_assoc/item[@key="action"]'),
        'count' => $pick('//attributes/dt_assoc/item[@key="count"]'),
        'remainder' => $pick('//attributes/dt_assoc/item[@key="remainder"]'),
        'domains' => $domains,
    ];
}

/**
 * Codes below were measured against both XCP hosts; OpenSRS answers HTTP 200
 * even when it rejects the call.
 *
 * @return list<string>
 */
function probe_hints(?string $code, string $text): array
{
    $measured = [
        '400' => 'OpenSRS does not know this reseller username ("Could not get credentials for reseller X"): use the panel login exactly; a trailing space shows up as "reseller ivancarlos .".',
        '401' => 'The reseller exists but the signature did not verify: the API key does not belong to this username. Test and live keys differ, and re-generating a key invalidates the previous one.',
        '410' => 'Reseller authentication error: the credential was rejected as a reseller login.',
        '415' => 'OpenSRS resolved the credential to an end-user (registrant) instead of a reseller: X-Username must be the reseller login that owns the API key, not the account email, a sub-user or a domain customer login. A LOOKUP that answers 210 with the same credential does not contradict this: LOOKUP is open to end-user logins too, so only a reseller credential can list domains (docs/registrars.md#lookup-succeeds-but-typelist-returns-415).',
        '460' => 'The credential headers never arrived: OPENSRS_USERNAME/OPENSRS_API_KEY are empty, or a proxy stripped X-Username/X-Signature.',
        '300' => 'Rate limited by OpenSRS; retry later.',
        '310' => 'Too many simultaneous connections from this account.',
        '465' => 'Invalid data in the request attributes (check the saved .env values).',
        '480' => 'The domain is not owned by this reseller profile.',
    ];

    $result = [];
    if ($code !== null && isset($measured[$code])) {
        $result[] = $measured[$code];
    }
    $lower = strtolower($text);
    if (str_contains($lower, 'ip address')) {
        $result[] = 'This host egress IP is not allowed: add it under Account Settings > IP Access Rules (--check-ip prints it).';
    }
    if ($code === '400' && !str_contains($lower, 'credentials for reseller') && !str_contains($lower, 'ip address')) {
        $result[] = 'Unmapped 400 text: ' . ($text !== '' ? $text : 'no text');
    }

    return $result;
}

/**
 * OpenSRS authenticates with two MD5 rounds over the exact body that is POSTed:
 * md5(md5(body . api_key) . api_key), lowercase hex. Printing both digests lets
 * a signature produced by another client be compared byte for byte, while the
 * key itself stays hidden. `--expect` turns that comparison into an exit code so
 * a script can assert a known-good signature instead of eyeballing hex.
 *
 * @param list<string> $warnings
 * @return list<string>
 */
function probe_signature_report(
    string $body,
    string $apiKey,
    string $mode,
    string $username,
    array $warnings,
    ?string $bodyOut = null,
    ?string $expect = null
): array
{
    $first = md5($body . $apiKey);
    $signature = md5($first . $apiKey);
    $lines = [
        '== OpenSRS signature (nothing sent) ==',
        'algorithm     : md5(md5(body . api_key) . api_key), lowercase hex, 32 chars',
        'X-Username    : ' . probe_mask($username) . ' (length ' . strlen($username) . ')',
        'API key       : ' . str_repeat('*', 8) . ' (length ' . strlen($apiKey) . ', no characters printed)',
        'mode          : ' . $mode,
        'body bytes    : ' . strlen($body),
        'body md5      : ' . md5($body),
        'first md5     : ' . $first,
        'X-Signature   : ' . $signature,
    ];
    if ($expect !== null) {
        $lines[] = 'expected      : ' . $expect . ' (' . ($expect === $signature ? 'MATCH' : 'MISMATCH') . ')';
    }
    if ($bodyOut !== null) {
        $lines[] = 'body file     : ' . $bodyOut . ' (exact bytes, no trailing newline)';
    }
    foreach ($warnings as $warning) {
        $lines[] = 'WARNING       : ' . $warning;
    }
    $lines[] = '';
    $lines[] = 'These are the only two intermediates: md5 over the exact bytes that are POSTed';
    $lines[] = 'plus the key, then md5 over that hex digest plus the key again. An appended';
    $lines[] = 'NULL/CRLF, re-indented XML or a quoted .env value changes all three values.';
    $lines[] = 'A reference client that posts a differently formatted envelope produces different';
    $lines[] = 'values and is still correct: only the same bytes can be compared, so re-sign';
    $lines[] = 'captured bytes with --body-file= instead of comparing two layouts.';
    if ($expect !== null) {
        $lines[] = '';
        $lines[] = $expect === $signature
            ? 'MATCH: these bytes and this key reproduce the expected signature.'
            : 'MISMATCH: the algorithm ran, but over different bytes or a different key.';
        if ($expect !== $signature) {
            $lines[] = 'Compare `body md5` and `body bytes` with the client that computed the expected';
            $lines[] = 'value: if they differ, the request differs (layout or content), not the formula.';
        }
    }
    $lines[] = '';
    $lines[] = 'Compare with a client that works. Use --body-out=body.xml to store the exact';
    $lines[] = 'bytes (copying the body below through a shell adds a trailing newline):';
    $lines[] = '  node -e \'const c=require("crypto"),fs=require("fs"),k=process.env.OPENSRS_API_KEY,'
        . 'h=x=>c.createHash("md5").update(x).digest("hex"),b=fs.readFileSync(process.argv[1]),'
        . 'm=Buffer.concat([b,Buffer.from(k)]);console.log("first",h(m));console.log("signature",h(h(m)+k))\' body.xml';
    $lines[] = '';
    $lines[] = '-- signed body --';
    $lines[] = $body;

    return $lines;
}

$options = getopt('', ['help', 'lookup::', 'domain::', 'endpoint::', 'check-ip', 'sign-only', 'pretty', 'body-file::', 'body-out::', 'expect::']);
if (isset($options['help'])) {
    probe_out([
        'Usage: php bin/opensrs-probe.php [--lookup[=domain]] [--domain=domain] [--endpoint=url]',
        '                                 [--pretty] [--check-ip] [--sign-only]',
        '                                 [--body-file=path] [--body-out=path] [--expect=hex]',
        '',
        '  (no flags)      send the same action=GET / type=list request the sync uses',
        '  --lookup[=d]    send the minimal LOOKUP payload from the OpenSRS quick-start',
        '  --domain=d      include an <item key="domain">d</item> attribute',
        '  --endpoint=url  override OPENSRS_API_URL (e.g. the horizon test host)',
        '  --pretty        indent the envelope like the reference clients do (changes the bytes,',
        '                  so the signature changes too); use it to reproduce their signature',
        '  --check-ip      also print the public egress IP to compare with IP Access Rules',
        '  --sign-only     print md5(body+key) and X-Signature for the payload and exit',
        '  --body-file=p   sign (and send, unless --sign-only) the bytes of file p verbatim',
        '  --body-out=p    write the signed bytes to p verbatim, to feed --body-file or node',
        '  --expect=hex    assert the computed signature equals hex; MATCH exits 0, MISMATCH 1,',
        '                  and a mismatching run sends nothing',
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

$expect = null;
if (isset($options['expect']) && is_string($options['expect'])) {
    $expectRaw = trim($options['expect']);
    if (preg_match('/^[0-9a-fA-F]{32}$/', $expectRaw) !== 1) {
        probe_out(['--expect: the expected signature must be 32 hex characters, got "' . $expectRaw . '".'], true);
        exit(2);
    }
    $expect = strtolower($expectRaw);
}

$warnings = array_merge(
    probe_value_warnings($rawUsername, 'OPENSRS_USERNAME'),
    probe_value_warnings($rawKey, 'OPENSRS_API_KEY')
);
if (preg_match('/^[A-Za-z0-9._-]{1,64}$/', $username) !== 1) {
    $warnings[] = 'OPENSRS_USERNAME contains characters outside [A-Za-z0-9._-]; use the reseller username shown in the panel.';
}
if (preg_match('/^[A-Za-z0-9]{16,256}$/', $apiKey) !== 1) {
    $warnings[] = 'OPENSRS_API_KEY is not a plain alphanumeric token; check for spaces, quotes or a truncated copy.';
}
if (str_contains($username, '@')) {
    $warnings[] = 'OPENSRS_USERNAME looks like an email address; OpenSRS expects the reseller username (the login shown next to the profile icon, e.g. "ivancarlos").';
}

$isLookup = array_key_exists('lookup', $options);
$signOnly = array_key_exists('sign-only', $options);
$pretty = array_key_exists('pretty', $options);
$bodyFile = isset($options['body-file']) && is_string($options['body-file']) && $options['body-file'] !== ''
    ? $options['body-file']
    : null;
$domain = isset($options['domain']) && is_string($options['domain']) && $options['domain'] !== ''
    ? trim($options['domain'])
    : null;

if ($bodyFile !== null) {
    if (!is_file($bodyFile) || !is_readable($bodyFile)) {
        probe_out(['--body-file: cannot read ' . $bodyFile], true);
        exit(2);
    }
    $body = (string) file_get_contents($bodyFile);
    if ($body === '') {
        probe_out(['--body-file: ' . $bodyFile . ' is empty'], true);
        exit(2);
    }
    $action = '(from --body-file)';
    $mode = 'custom body from ' . $bodyFile;
    if ($isLookup || $domain !== null || $pretty) {
        $warnings[] = '--body-file overrides --lookup, --domain and --pretty: only the bytes of ' . $bodyFile . ' are signed and sent.';
    }
} else {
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

    $body = probe_envelope($action, $attributes, $pretty);
    $layout = $pretty ? 'pretty layout' : 'compact layout';
    $mode = ($isLookup ? 'LOOKUP (credential check)' : 'GET DOMAIN type=list (same as sync)') . ', ' . $layout;
}

$signature = md5(md5($body . $apiKey) . $apiKey);

$bodyOut = isset($options['body-out']) && is_string($options['body-out']) && $options['body-out'] !== ''
    ? $options['body-out']
    : null;
if ($bodyOut !== null) {
    $written = @file_put_contents($bodyOut, $body);
    if ($written !== strlen($body)) {
        probe_out(['--body-out: cannot write ' . strlen($body) . ' bytes to ' . $bodyOut], true);
        exit(2);
    }
}

if ($signOnly) {
    probe_out(probe_signature_report($body, $apiKey, $mode, $username, $warnings, $bodyOut, $expect));
    exit($expect === null || $expect === $signature ? 0 : 1);
}

if ($expect !== null && $expect !== $signature) {
    probe_out([
        '',
        '--expect: MISMATCH, nothing was sent --',
        'expected      : ' . $expect,
        'computed      : ' . $signature,
        'The formula ran; the body or the key differs from the run that produced the expected',
        'value. Re-sign its exact bytes with --sign-only --body-file= and compare `body md5`.',
    ], true);
    exit(1);
}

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
    'mode          : ' . $mode,
    'signed body   : ' . strlen($body) . ' bytes, md5 ' . md5($body) . ' (--sign-only prints both md5 rounds)',
];
if ($bodyOut !== null) {
    $report[] = 'body file     : ' . $bodyOut . ' (exact bytes, no trailing newline)';
}
$proxies = probe_proxy_env();
$report[] = 'proxy env     : ' . ($proxies === [] ? '(none)' : implode(' ', $proxies));
if ($proxies !== []) {
    $report[] = 'NOTE          : libcurl uses these by default. A forward proxy changes the source IP';
    $report[] = '                OpenSRS sees and can rewrite or drop the X-Username/X-Signature headers.';
}
if (array_key_exists('check-ip', $options)) {
    $ipResponse = (new \DomainSolutions\Http\CurlHttpClient(10))->request('GET', 'https://api.ipify.org', [
        'retries' => 0,
        'timeout' => 10,
    ]);
    $report[] = 'egress IP     : ' . ($ipResponse->status === 200 ? trim($ipResponse->body) : 'unknown (' . trim($ipResponse->body) . ')');
    $report[] = '                must be covered by Account Settings > IP Access Rules (live host only).';
}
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
$summary = [
    '-- response --',
    'HTTP status   : ' . $response->status,
    'Content-Type  : ' . ($response->header('content-type') ?? '(none)'),
    'reply object  : ' . ($result['object'] ?? '(none)'),
    'reply action  : ' . ($result['action'] ?? '(none)'),
    'is_success    : ' . ($result['is_success'] ?? '(none)'),
    'response_code : ' . ($result['response_code'] ?? '(none)'),
    'response_text : ' . ($result['response_text'] ?? '(none)'),
    'count         : ' . ($result['count'] ?? '(none)'),
    'remainder     : ' . ($result['remainder'] ?? '(none)'),
    'domains       : ' . count($result['domains']),
];
foreach ($result['domains'] as $name) {
    $summary[] = '  - ' . $name;
}
if ($response->headers !== []) {
    $summary[] = '-- response headers --';
    foreach ($response->headers as $name => $value) {
        $summary[] = '  ' . $name . ': ' . $value;
    }
}
$summary[] = '';
$summary[] = '-- raw body --';
$summary[] = $response->body;
probe_out($summary);

$hints = probe_hints($result['response_code'], (string) $result['response_text']);
if ($response->status === 0) {
    $hints[] = 'No HTTP response: this host cannot reach ' . $endpoint . '. Check outbound access to port 55443 (firewall/proxy/DNS).';
}
if ($response->status !== 0 && $result['is_success'] === null && !str_starts_with(ltrim($response->body), '<?xml')) {
    $hints[] = 'The reply is not an XCP envelope: a proxy, WAF or captive portal answered instead of OpenSRS.';
}
if ($hints !== []) {
    probe_out(['', '-- hints --']);
    foreach ($hints as $hint) {
        probe_out(['* ' . $hint]);
    }
    probe_out([
        '',
        'Next:',
        '1. php bin/opensrs-probe.php --lookup --check-ip',
        '   is_success 1 proves username, signature and TLS are correct, and a rejected IP',
        '   answers 400 (invalid IP address) or 555 instead. It does NOT prove the credential',
        '   is a reseller one: LOOKUP answers for end-user logins too, so 210 here plus 415',
        '   for type=list means the credential is an end-user (registrant) one.',
        '2. php bin/opensrs-probe.php --lookup --endpoint=https://horizon.opensrs.net:55443',
        '   If this succeeds while the live host fails, OPENSRS_API_KEY is a test-environment key.',
        '   If it answers 415 too, the credential *type* is the problem (see the hint above), not',
        '   the environment: both hosts resolve an end-user login the same way.',
        '3. php bin/opensrs-probe.php --sign-only --body-out=/tmp/body.xml',
        '   Prints body bytes, md5(body + key) and X-Signature without sending anything, and',
        '   writes the exact signed bytes: compare those three values with the client that',
        '   works, or re-sign bytes captured from it with --sign-only --body-file=/tmp/body.xml.',
        '   Add --lookup=<domain> --pretty to reproduce a reference client\'s indented layout;',
        '   hashes from different layouts never match, even when both are correct.',
        '   Add --expect=<signature> to turn the comparison into an exit code (MATCH 0, MISMATCH 1).',
        '4. After editing .env run `docker compose up -d` (a restart keeps the old environment),',
        '   then repeat step 1 inside the container:',
        '   docker exec domainsolutions php /var/www/html/bin/opensrs-probe.php --lookup --check-ip',
    ]);
}

$ok = $result['is_success'] === '1' || in_array($result['response_code'], ['200', '210', '211'], true);
exit($ok ? 0 : 1);
