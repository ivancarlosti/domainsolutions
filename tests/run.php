<?php

declare(strict_types=1);

putenv('APP_SECRET=unit-test-secret-do-not-use-in-production');
// The trailing spaces are intentional: .env values often carry one, and every
// adapter must trim credentials before sending them (the OpenSRS signature test
// signs the trimmed key).
putenv('ENOM_UID=enom-test ');
// ENOM authenticates with uid + pw; an API token replaces the password, so both
// are set here to prove ENOM_API_TOKEN wins.
putenv('ENOM_API_TOKEN=enom-api-token ');
putenv('ENOM_PW=enom-secret ');
putenv('OPENSRS_USERNAME=opensrs-test ');
putenv('OPENSRS_API_KEY=opensrs-secret ');
putenv('OPENPROVIDER_USERNAME=openprovider-test ');
putenv('OPENPROVIDER_PASSWORD=openprovider-secret ');
putenv('DOMAIN101_API_TOKEN=101-test-token');

require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/dbconfig.php';

use Aws\Command;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Aws\Route53Domains\Route53DomainsClient;
use DomainSolutions\Api\ApiKeyRepository;
use DomainSolutions\Auth\Recaptcha;
use DomainSolutions\Ddns\ApprovedFqdn;
use DomainSolutions\Http\CurlHttpClient;
use DomainSolutions\Http\HttpClientInterface;
use DomainSolutions\Http\HttpResponse;
use DomainSolutions\Http\RequestBusyException;
use DomainSolutions\Http\RequestGate;
use DomainSolutions\Http\ResponseCache;
use DomainSolutions\I18n\Translator;
use DomainSolutions\Net\IpMatcher;
use DomainSolutions\Registrar\AwsRoute53DomainsRegistrar;
use DomainSolutions\Registrar\Domain101Registrar;
use DomainSolutions\Registrar\DomainStatus;
use DomainSolutions\Registrar\EnomRegistrar;
use DomainSolutions\Registrar\NicBrRegistrar;
use DomainSolutions\Registrar\OpenProviderRegistrar;
use DomainSolutions\Registrar\OpenSrsEnvelope;
use DomainSolutions\Registrar\OpenSrsRegistrar;
use DomainSolutions\Security\Crypto;
use DomainSolutions\Security\Security;
use DomainSolutions\Tools\DelvTool;
use DomainSolutions\Tools\DnsAnswer;
use DomainSolutions\Tools\DnsRecord;
use DomainSolutions\Tools\DnsResolverInterface;
use DomainSolutions\Tools\NetcatClient;
use DomainSolutions\Tools\RdapClient;
use DomainSolutions\Tools\SystemDnsResolver;
use DomainSolutions\Tools\Toolbox;
use DomainSolutions\Tools\ToolException;
use DomainSolutions\Tools\ToolResult;
use DomainSolutions\Tools\ToolTarget;

final class FakeHttpClient implements HttpClientInterface
{
    /** @var list<array{0: string, 1: string, 2: array}> */
    public array $requests = [];

    /** @param list<HttpResponse> $responses */
    public function __construct(private array $responses)
    {
    }

    public function request(string $method, string $url, array $options = []): HttpResponse
    {
        $this->requests[] = [$method, $url, $options];

        return array_shift($this->responses) ?? new HttpResponse(500, [], 'No fake response queued.');
    }
}

$checks = 0;
$failures = 0;

function test(string $name, callable $callback): void
{
    global $checks, $failures;
    $checks++;
    try {
        $callback();
        echo "PASS  {$name}\n";
    } catch (Throwable $e) {
        $failures++;
        echo "FAIL  {$name}\n      {$e->getMessage()}\n";
    }
}

function checkSame(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            ($message !== '' ? $message . ': ' : '') .
            'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)
        );
    }
}

function checkTrue(bool $value, string $message = 'expected true'): void
{
    if (!$value) {
        throw new RuntimeException($message);
    }
}

function fixture(string $name): string
{
    return (string) file_get_contents(__DIR__ . '/fixtures/' . $name);
}

test('approved FQDN exact match and wildcard', function (): void {
    checkTrue(ApprovedFqdn::matches('host.example.com', 'host.example.com'));
    checkTrue(ApprovedFqdn::matches('a.b.example.com', '*.example.com'));
    checkSame(false, ApprovedFqdn::matches('example.com', '*.example.com'));
    checkSame(false, ApprovedFqdn::matches('evil-example.com', 'example.com'));
    checkSame(false, ApprovedFqdn::matches('teste.dns.icc.gg', 'dns.icc.gg'));
    checkTrue(ApprovedFqdn::matches('teste.dns.icc.gg', '*.dns.icc.gg'));
    checkTrue(ApprovedFqdn::matches('teste.dns.icc.gg', 'dns.icc.gg, *.dns.icc.gg'));
    checkSame(false, ApprovedFqdn::matches('dns.icc.gg', '*.dns.icc.gg'));
    checkSame('host.dns.icc.gg', ApprovedFqdn::exampleHostname('*.dns.icc.gg'));
    checkSame('host.dns.icc.gg', ApprovedFqdn::exampleHostname('dns.icc.gg, *.dns.icc.gg'));
    checkSame('dns.icc.gg', ApprovedFqdn::exampleHostname('dns.icc.gg'));
    checkSame(null, ApprovedFqdn::exampleHostname(''));
    checkSame('host.example.com', ApprovedFqdn::normalizeHostname(' Host.Example.COM. '));
    checkSame(null, ApprovedFqdn::normalizeHostname('bad_host.example'));
});

test('domain status normalization and expiry override', function (): void {
    checkSame(DomainStatus::Active, DomainStatus::fromProvider('Active'));
    checkSame(DomainStatus::Redemption, DomainStatus::fromProvider('redemptionPeriod'));
    checkSame(DomainStatus::Pending, DomainStatus::fromProvider('pendingDelete'));
    checkSame(DomainStatus::Expired, DomainStatus::fromProvider('active', new DateTimeImmutable('2020-01-01')));
    checkSame(DomainStatus::Unknown, DomainStatus::fromProvider('something-new'));
});

test('secret encryption round-trip', function (): void {
    checkTrue(Crypto::isConfigured());
    $encrypted = Crypto::encrypt('super-secret');
    checkTrue(str_starts_with($encrypted, 'enc:v1:'));
    checkSame('super-secret', Crypto::decrypt($encrypted));
    checkSame('legacy-plain', Crypto::decrypt('legacy-plain'));
    checkSame('••••••••cret', Crypto::mask('super-secret'));
});

test('all locales are valid and complete', function (): void {
    $path = dirname(__DIR__) . '/locales';
    $english = json_decode((string) file_get_contents($path . '/en-US.json'), true);
    checkTrue(is_array($english), 'en-US.json is invalid');

    foreach (array_keys(Translator::SUPPORTED) as $locale) {
        $catalog = json_decode((string) file_get_contents($path . '/' . $locale . '.json'), true);
        checkTrue(is_array($catalog), $locale . '.json is invalid');
        $missing = array_diff(array_keys($english), array_keys($catalog));
        checkSame([], array_values($missing), $locale . ' missing keys');
        foreach ($english as $key => $value) {
            preg_match_all('/\{([a-z_]+)\}/', (string) $value, $expected);
            preg_match_all('/\{([a-z_]+)\}/', (string) ($catalog[$key] ?? ''), $actual);
            sort($expected[1]);
            sort($actual[1]);
            checkSame($expected[1], $actual[1], $locale . ' placeholders for ' . $key);
        }
    }
});

test('locale negotiation and RTL direction', function (): void {
    checkSame('ar-SA', Translator::negotiate(null, null, 'en-US', 'ar-SA,en;q=0.8'));
    checkSame('pt-BR', Translator::negotiate('pt-BR', 'es-ES', 'en-US'));
    checkSame('en-US', Translator::negotiate('xx-XX', 'yy-YY', 'en-US'));
    $translator = new Translator('ar-SA', dirname(__DIR__) . '/locales');
    checkSame('rtl', $translator->dir());
    checkSame('ar-sa', $translator->htmlLang());
    checkTrue($translator->t('nav.dashboard') !== 'nav.dashboard');
});

test('ENOM adapter uses the API token and the documented GetDomains shape', function (): void {
    $http = new FakeHttpClient([new HttpResponse(200, [], fixture('enom_getdomains.xml'))]);
    $registrar = new EnomRegistrar($http);
    checkTrue($registrar->configured());
    checkSame(true, $registrar->capabilities()->autoRenew, 'GetDomains returns auto-renew');

    $domains = $registrar->fetchDomains();
    checkSame(2, count($domains));
    checkSame('alpha.example', $domains[0]->domain);
    checkSame('340691704', $domains[0]->providerDomainId);
    checkSame(DomainStatus::Active, $domains[0]->status);
    checkSame(false, $domains[0]->autoRenew);
    checkSame('2027-02-01', $domains[0]->expiresAt?->format('Y-m-d'));
    checkSame('beta.example', $domains[1]->domain);
    checkSame(DomainStatus::Expired, $domains[1]->status);
    checkSame(true, $domains[1]->autoRenew);
    checkSame(null, $domains[0]->locked, 'GetDomains returns no lock field');
    checkSame([], $domains[0]->nameservers, 'GetDomains returns no nameserver list');

    checkSame(1, count($http->requests));
    [$method, $url, $options] = $http->requests[0];
    checkSame('POST', $method);
    checkSame(ENOM_API_URL, $url);
    checkSame('GetDomains', $options['form']['command']);
    checkSame('enom-test', $options['form']['uid']);
    checkSame('enom-api-token', $options['form']['pw'], 'ENOM_API_TOKEN must win over ENOM_PW');
    checkSame('100', $options['form']['Display'], 'the server default is 25, so Display must be explicit');
    checkSame('1', $options['form']['Start'], 'pagination is 1-based');
    checkSame('IOwn', $options['form']['Tab']);
});

test('ENOM GetDomains pagination follows NextRecords', function (): void {
    $page = static function (string $next, string $total, array $domains): string {
        $list = '';
        foreach ($domains as [$id, $sld]) {
            $list .= '<domain><DomainNameID>' . $id . '</DomainNameID><sld>' . $sld . '</sld><tld>example</tld>'
                . '<expiration-date>2027-02-01</expiration-date><auto-renew>Yes</auto-renew></domain>';
        }

        return '<interface-response><ErrCount>0</ErrCount><GetDomains><domain-list type="Registered">'
            . $list . '</domain-list><NextRecords>' . $next . '</NextRecords><TotalDomainCount>' . $total
            . '</TotalDomainCount></GetDomains></interface-response>';
    };

    $http = new FakeHttpClient([
        new HttpResponse(200, [], $page('3', '3', [[1, 'one'], [2, 'two']])),
        new HttpResponse(200, [], $page('', '3', [[3, 'three']])),
    ]);
    $domains = (new EnomRegistrar($http))->fetchDomains();
    checkSame(['one.example', 'two.example', 'three.example'], array_map(
        static fn ($domain): string => $domain->domain,
        $domains
    ));
    checkSame(2, count($http->requests));
    checkSame('3', $http->requests[1][2]['form']['Start'], 'the second page starts after the two returned domains');
});

test('ENOM errors are actionable and an empty account is not an error', function (): void {
    $failed = new FakeHttpClient([
        new HttpResponse(200, [], '<interface-response><ErrCount>1</ErrCount><Err1>Invalid login</Err1></interface-response>'),
    ]);
    $message = '';
    try {
        (new EnomRegistrar($failed))->fetchDomains();
    } catch (\DomainSolutions\Registrar\RegistrarException $e) {
        $message = $e->getMessage();
    }
    checkTrue(str_contains($message, 'ENOM: Invalid login'), 'the provider message must be preserved');
    checkTrue(str_contains($message, 'ENOM_API_TOKEN'), 'the hint must name the credential variable');
    checkTrue(str_contains($message, 'apitokens'), 'the hint must point at the token page');

    $empty = new FakeHttpClient([
        new HttpResponse(200, [], '<interface-response><ErrCount>0</ErrCount><GetDomains>'
            . '<domain-list type="Registered"/><TotalDomainCount>0</TotalDomainCount>'
            . '</GetDomains></interface-response>'),
    ]);
    checkSame([], (new EnomRegistrar($empty))->fetchDomains(), 'an empty portfolio is a valid response');
});

test('OpenSRS XML adapter', function (): void {
    $http = new FakeHttpClient([new HttpResponse(200, [], fixture('opensrs_domains.xml'))]);
    $registrar = new OpenSrsRegistrar($http);
    checkTrue($registrar->configured());
    $domains = $registrar->fetchDomains();
    checkSame(3, count($domains));
    checkSame(['alpha.example', 'beta.example', 'gamma.example'], array_map(
        static fn ($domain): string => $domain->domain,
        $domains
    ));
    checkSame(DomainStatus::Active, $domains[0]->status);
    checkSame(true, $domains[0]->autoRenew);
    checkSame(false, $domains[0]->locked);
    checkSame('auto_renew', $domains[0]->renewalMode);
    checkSame('2027-06-15', $domains[0]->expiresAt?->format('Y-m-d'));
    checkSame(DomainStatus::Expired, $domains[1]->status);
    checkSame(false, $domains[1]->autoRenew);
    checkSame(true, $domains[1]->locked);
    checkSame('let_expire', $domains[1]->renewalMode);
    checkSame('2028-11-30', $domains[2]->expiresAt?->format('Y-m-d'));
    checkSame([], $domains[0]->nameservers, 'type=list returns no nameservers');

    checkSame(1, count($http->requests));
    [$method, $url, $options] = $http->requests[0];
    checkSame('POST', $method);
    checkSame(rtrim(OPENSRS_API_URL, '/'), $url);
    $body = (string) $options['body'];
    checkTrue(str_contains($body, '<item key="action">GET</item>'), 'the list call uses action GET');
    checkTrue(str_contains($body, '<item key="type">list</item>'), 'the list call uses type=list');
    checkTrue(str_contains($body, '<item key="page">0</item>'), 'the first page index is 0');
    checkTrue(str_contains($body, 'min_to_expiry'), 'min_to_expiry is required for type=list');
    checkTrue(str_contains($body, 'max_to_expiry'), 'max_to_expiry is required for type=list');

    $headers = array_map('strval', $options['headers']);
    checkTrue(in_array('X-Username: opensrs-test', $headers, true), 'X-Username header');
    checkTrue(
        in_array('X-Signature: ' . md5(md5($body . 'opensrs-secret') . 'opensrs-secret'), $headers, true),
        'X-Signature must be md5(md5(body . key) . key)'
    );
    checkSame(false, in_array('X-API-Key: opensrs-secret', $headers, true), 'raw API key must not be sent');
});

test('OpenSRS signature algorithm, frozen vector and credential trimming', function (): void {
    // The OpenSRS HTTPS-post guide publishes this digest as the way to prove a local
    // MD5 implementation is correct (lowercase hex, no stray bytes). See
    // https://domains.opensrs.guide/docs/troubleshooting
    checkSame('e787cc1d1951dfec4827cede7b1a0933', md5('ConnecttoOpenSRSviaSSL'), 'documented MD5 test vector');

    $http = new FakeHttpClient([new HttpResponse(200, [], fixture('opensrs_domains.xml'))]);
    (new OpenSrsRegistrar($http))->fetchDomains();
    $body = (string) $http->requests[0][2]['body'];
    $headers = array_map('strval', $http->requests[0][2]['headers']);

    // Frozen: changing the signed bytes, the number of MD5 rounds or the order of
    // the concatenation must fail here. The key is the trimmed OPENSRS_API_KEY,
    // which carries a trailing space in the environment for this suite.
    checkSame('42e4631891da370f83bb7d5bc8593168', md5($body), 'the signed list body changed');
    checkSame(
        '5b8bc140187c88f428844f7e1fbf0433',
        md5(md5($body . 'opensrs-secret') . 'opensrs-secret'),
        'frozen md5(md5(body . key) . key) vector'
    );
    checkTrue(
        in_array('X-Signature: 5b8bc140187c88f428844f7e1fbf0433', $headers, true),
        'the adapter must send the frozen signature over the body it posts'
    );
    $signatureHeader = '';
    foreach ($headers as $header) {
        if (str_starts_with($header, 'X-Signature: ')) {
            $signatureHeader = $header;
            break;
        }
    }
    checkSame(
        1,
        preg_match('/^X-Signature: [0-9a-f]{32}$/', $signatureHeader),
        'the signature is lowercase 32-char hex; uppercase digests are rejected'
    );
});

test('OpenSRS signs the posted bytes, so formatting changes the digest', function (): void {
    // A working n8n workflow posts this 521-byte, two-space-indented LOOKUP
    // envelope (single-quoted declaration and DOCTYPE) and signs the plain key
    // with the same two MD5 rounds. Both shapes are valid: OpenSRS verifies
    // X-Signature against the bytes of the request it received, so the compact
    // envelope the adapter sends does not have to look like this one - it only
    // has to be signed as sent. The key is a placeholder; no real key is stored.
    $body = <<<'XML'
<?xml version='1.0' encoding='UTF-8' standalone='no'?>
<!DOCTYPE OPS_envelope SYSTEM 'ops.dtd'>
<OPS_envelope>
  <header>
    <version>0.9</version>
  </header>
  <body>
    <data_block>
      <dt_assoc>
        <item key="protocol">XCP</item>
        <item key="action">LOOKUP</item>
        <item key="object">DOMAIN</item>
        <item key="attributes">
          <dt_assoc>
            <item key="domain">a.nu</item>
          </dt_assoc>
        </item>
      </dt_assoc>
    </data_block>
  </body>
</OPS_envelope>
XML;
    $key = 'opensrs-secret';

    checkSame(521, strlen($body), 'the pretty-printed LOOKUP envelope changed size');
    checkSame('e262ac1c9c75b7bc1caed2b60d2d1e1e', md5($body), 'pretty-printed body md5 changed');
    $first = md5($body . $key);
    checkSame('cafd7013947d03d544847b94e9ada256', $first, 'first MD5 round changed');
    $signature = md5($first . $key);
    checkSame('e63d4fc53653fe6bf77f30f6a3c38fe7', $signature, 'second MD5 round changed');

    // Every documented way of getting the formula wrong must diverge from the
    // vector, which is why a signature is only comparable against identical
    // bytes: md5(body) alone, an uppercase digest, one MD5 round, an appended
    // newline (what copying a body through a shell does) and extra indentation.
    checkTrue(md5(md5($body) . $key) !== $signature, 'one round over md5(body) must not match');
    checkTrue(md5(strtoupper($first) . $key) !== $signature, 'an uppercase first digest must not match');
    checkTrue(md5(md5($body . $key . $key)) !== $signature, 'a single MD5 over body+key+key must not match');
    checkTrue(md5(md5($body . "\n" . $key) . $key) !== $signature, 'an appended newline must not match');
    $reindented = str_replace('  <header>', '    <header>', $body);
    checkTrue(
        $reindented !== $body && md5(md5($reindented . $key) . $key) !== $signature,
        'extra indentation must not match'
    );

    // The builder used by the adapter and the probe must reproduce both layouts
    // exactly: `pretty()` is the reference client's 521 bytes, `compact()` is the
    // 381 bytes the adapter posts. Signing either one with the other's body is the
    // mistake that made two correct clients look like they disagreed.
    checkSame($body, OpenSrsEnvelope::pretty('LOOKUP', ['domain' => 'a.nu']), 'pretty() must match the reference bytes');
    $compact = OpenSrsEnvelope::compact('LOOKUP', ['domain' => 'a.nu']);
    checkSame(381, strlen($compact), 'compact() LOOKUP size changed');
    checkSame('89251489c00ade3fb2db8039b595c035', md5($compact), 'compact() LOOKUP body md5 changed');
    checkTrue($compact !== $body, 'the compact and pretty layouts must differ');
    checkTrue(
        md5(md5($compact . $key) . $key) !== md5(md5($body . $key) . $key),
        'a signature cannot be carried across layouts'
    );
    checkSame(
        $compact,
        OpenSrsEnvelope::compact('LOOKUP', ['domain' => 'a.nu'], []),
        'an empty top-level map must keep the bytes unchanged'
    );

    // The official get domain type=list example carries `domain` next to
    // action/object, not inside attributes. The builder must be able to emit
    // that shape so the probe can test it without hand-editing XML.
    $topDomain = OpenSrsEnvelope::compact('GET', ['type' => 'list'], ['domain' => 'example.com']);
    checkTrue(
        str_contains($topDomain, '<item key="object">DOMAIN</item><item key="domain">example.com</item><item key="attributes">'),
        'compact() must place top-level items between object and attributes'
    );
    $prettyTopDomain = OpenSrsEnvelope::pretty('GET', ['type' => 'list'], ['domain' => 'example.com']);
    checkTrue(
        str_contains($prettyTopDomain, '        <item key="domain">example.com</item>' . "\n" . '        <item key="attributes">'),
        'pretty() must place top-level items between object and attributes'
    );
});

test('OpenSRS pagination and API error surfacing', function (): void {
    $envelope = static function (string $success, string $remainder, array $names, string $code = '400', string $text = 'Missing required field: domain'): string {
        $list = '';
        foreach ($names as $index => $name) {
            $list .= '<item key="' . $index . '">' . $name . '</item>';
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<!DOCTYPE OPS_envelope SYSTEM "ops.dtd">'
            . '<OPS_envelope><header><version>0.9</version></header><body><data_block><dt_assoc>'
            . '<item key="is_success">' . $success . '</item>'
            . '<item key="response_code">' . ($success === '1' ? '200' : $code) . '</item>'
            . '<item key="response_text">' . ($success === '1' ? 'Command Successful' : $text) . '</item>'
            . '<item key="attributes"><dt_assoc>'
            . '<item key="remainder">' . $remainder . '</item>'
            . '<item key="domain_list"><dt_array>' . $list . '</dt_array></item>'
            . '</dt_assoc></item></dt_assoc></data_block></body></OPS_envelope>';
    };

    $http = new FakeHttpClient([
        new HttpResponse(200, [], $envelope('1', '1', ['one.example', 'two.example'])),
        new HttpResponse(200, [], $envelope('1', '0', ['three.example'])),
    ]);
    $domains = (new OpenSrsRegistrar($http))->fetchDomains();
    checkSame(['one.example', 'two.example', 'three.example'], array_map(
        static fn ($domain): string => $domain->domain,
        $domains
    ));
    checkSame(2, count($http->requests));
    checkTrue(
        str_contains((string) $http->requests[1][2]['body'], '<item key="page">1</item>'),
        'the second request asks for page 1'
    );

    $failed = new FakeHttpClient([new HttpResponse(200, [], $envelope('0', '0', []))]);
    $message = '';
    try {
        (new OpenSrsRegistrar($failed))->fetchDomains();
    } catch (\DomainSolutions\Registrar\RegistrarException $e) {
        $message = $e->getMessage();
    }
    checkSame('OpenSRS: Missing required field: domain (code 400)', $message, 'API errors must not look like an empty account');

    $authCases = [
        ['415', 'Authentication Error.', 'reseller login that owns OPENSRS_API_KEY', '415 = credential resolved to an end-user'],
        ['401', 'Authentication Failed', 'rejected the signature', '401 = known reseller, bad signature'],
        ['400', 'Could not get credentials for reseller reseller@example.com.', 'not the account email', '400 = unknown reseller username'],
    ];
    foreach ($authCases as [$code, $text, $expected, $label]) {
        $responses = [new HttpResponse(200, [], $envelope('0', '0', [], $code, $text))];
        if ($code === '415') {
            // The adapter retries a 415 with GET_DOMAINS_BY_EXPIREDATE; both
            // requests must fail before the actionable 415 message is surfaced.
            $responses[] = new HttpResponse(200, [], $envelope('0', '0', [], $code, $text));
        }
        $authError = new FakeHttpClient($responses);
        $authMessage = '';
        try {
            (new OpenSrsRegistrar($authError))->fetchDomains();
        } catch (\DomainSolutions\Registrar\RegistrarException $e) {
            $authMessage = $e->getMessage();
        }
        checkTrue(
            str_contains($authMessage, 'OpenSRS: ' . $text . ' (code ' . $code . ')')
                && str_contains($authMessage, $expected),
            $label
        );
    }
});

test('OpenSRS falls back to GET_DOMAINS_BY_EXPIREDATE on 415', function (): void {
    $authError = '<?xml version="1.0" encoding="UTF-8"?>'
        . '<!DOCTYPE OPS_envelope SYSTEM "ops.dtd">'
        . '<OPS_envelope><header><version>0.9</version></header><body><data_block><dt_assoc>'
        . '<item key="is_success">0</item>'
        . '<item key="response_code">415</item>'
        . '<item key="response_text">Authentication Error.</item>'
        . '</dt_assoc></data_block></body></OPS_envelope>';
    $expired = '<?xml version="1.0" encoding="UTF-8"?>'
        . '<!DOCTYPE OPS_envelope SYSTEM "ops.dtd">'
        . '<OPS_envelope><header><version>0.9</version></header><body><data_block><dt_assoc>'
        . '<item key="is_success">1</item>'
        . '<item key="response_code">200</item>'
        . '<item key="response_text">Command Successful</item>'
        . '<item key="attributes"><dt_assoc>'
        . '<item key="page">1</item><item key="total">2</item><item key="remainder">0</item>'
        . '<item key="exp_domains"><dt_array>'
        . '<item key="0"><dt_assoc>'
        . '<item key="name">first.example</item>'
        . '<item key="expiredate">2027-01-01 00:00:00</item>'
        . '<item key="f_auto_renew">Y</item>'
        . '<item key="f_let_expire">N</item>'
        . '</dt_assoc></item>'
        . '<item key="1"><dt_assoc>'
        . '<item key="name">second.example</item>'
        . '<item key="expiredate">2026-01-01 00:00:00</item>'
        . '<item key="f_auto_renew">N</item>'
        . '<item key="f_let_expire">Y</item>'
        . '</dt_assoc></item>'
        . '</dt_array></item>'
        . '</dt_assoc></item>'
        . '</dt_assoc></data_block></body></OPS_envelope>';

    $http = new FakeHttpClient([
        new HttpResponse(200, [], $authError),
        new HttpResponse(200, [], $expired),
    ]);
    $domains = (new OpenSrsRegistrar($http))->fetchDomains();

    checkSame(2, count($domains));
    checkSame('first.example', $domains[0]->domain);
    checkSame(DomainStatus::Active, $domains[0]->status);
    checkSame('2027-01-01', $domains[0]->expiresAt?->format('Y-m-d'));
    checkSame(true, $domains[0]->autoRenew);
    checkSame('auto_renew', $domains[0]->renewalMode);
    checkSame('second.example', $domains[1]->domain);
    checkSame(DomainStatus::Expired, $domains[1]->status);
    checkSame(false, $domains[1]->autoRenew);
    checkSame('let_expire', $domains[1]->renewalMode);

    checkSame(2, count($http->requests));
    checkTrue(
        str_contains((string) $http->requests[1][2]['body'], '<item key="action">GET_DOMAINS_BY_EXPIREDATE</item>'),
        'the fallback uses the reseller listing action'
    );
    checkTrue(
        str_contains((string) $http->requests[1][2]['body'], '<item key="exp_from">')
            && str_contains((string) $http->requests[1][2]['body'], '<item key="exp_to">'),
        'the fallback sends the required expiry range'
    );
});

test('OpenSRS does not fall back on a 401 signature failure', function (): void {
    $authError = '<?xml version="1.0" encoding="UTF-8"?>'
        . '<!DOCTYPE OPS_envelope SYSTEM "ops.dtd">'
        . '<OPS_envelope><header><version>0.9</version></header><body><data_block><dt_assoc>'
        . '<item key="is_success">0</item>'
        . '<item key="response_code">401</item>'
        . '<item key="response_text">Authentication Failed</item>'
        . '</dt_assoc></data_block></body></OPS_envelope>';
    $http = new FakeHttpClient([new HttpResponse(200, [], $authError)]);
    $message = '';
    try {
        (new OpenSrsRegistrar($http))->fetchDomains();
    } catch (\DomainSolutions\Registrar\RegistrarException $e) {
        $message = $e->getMessage();
    }
    checkTrue(str_contains($message, '(code 401)'), '401 is not retried');
    checkSame(1, count($http->requests), 'a bad signature must not trigger the listing fallback');
});

test('AWS Route 53 Domains adapter pages on NextPageMarker and maps the summary fields', function (): void {
    $mock = new MockHandler([
        new Result([
            'Domains' => [[
                'DomainName' => 'alpha.example',
                'AutoRenew' => true,
                'TransferLock' => false,
                'Expiry' => new DateTimeImmutable('2035-02-01T00:00:00Z'),
            ]],
            'NextPageMarker' => 'page-2',
        ]),
        new Result([
            'Domains' => [[
                'DomainName' => 'beta.example',
                'AutoRenew' => false,
                'TransferLock' => true,
                'Expiry' => new DateTimeImmutable('2020-01-01T00:00:00Z'),
            ]],
            'NextPageMarker' => null,
        ]),
    ]);
    $client = new Route53DomainsClient([
        'version' => 'latest',
        'region' => 'us-east-1',
        'credentials' => ['key' => 'AKIAEXAMPLE', 'secret' => 'example-secret'],
        'handler' => $mock,
    ]);
    $registrar = new AwsRoute53DomainsRegistrar(new FakeHttpClient([]), null, $client);
    checkTrue($registrar->configured(), 'an injected client means the provider is configured');
    checkSame('aws', $registrar->id());
    checkTrue($registrar->capabilities()->lock, 'ListDomains returns TransferLock');
    checkTrue(!$registrar->capabilities()->nameservers, 'ListDomains returns no nameservers');

    $domains = $registrar->fetchDomains();
    checkSame(2, count($domains));
    checkSame('alpha.example', $domains[0]->domain);
    checkSame(DomainStatus::Active, $domains[0]->status);
    checkSame('2035-02-01', $domains[0]->expiresAt?->format('Y-m-d'));
    checkSame(true, $domains[0]->autoRenew);
    checkSame(false, $domains[0]->locked);
    checkSame([], $domains[0]->nameservers);
    checkSame('beta.example', $domains[1]->domain);
    checkSame(DomainStatus::Expired, $domains[1]->status);
    checkSame(false, $domains[1]->autoRenew);
    checkSame(true, $domains[1]->locked);
    checkSame('ListDomains', $mock->getLastCommand()?->getName(), 'the adapter only calls ListDomains');
});

test('AWS Route 53 Domains errors are actionable and never leak the access key', function (): void {
    $mock = new MockHandler([
        new AwsException('Access denied for AKIAEXAMPLE1234567890', new Command('ListDomains'), [
            'code' => 'AccessDeniedException',
        ]),
    ]);
    $client = new Route53DomainsClient([
        'version' => 'latest',
        'region' => 'us-east-1',
        'credentials' => ['key' => 'AKIAEXAMPLE', 'secret' => 'example-secret'],
        'handler' => $mock,
    ]);
    $registrar = new AwsRoute53DomainsRegistrar(new FakeHttpClient([]), null, $client);
    $message = '';
    try {
        $registrar->fetchDomains();
    } catch (\DomainSolutions\Registrar\RegistrarException $e) {
        $message = $e->getMessage();
    }
    checkTrue(str_contains($message, 'route53domains:ListDomains'), 'permission hint is shown');
    checkTrue(!str_contains($message, 'AKIAEXAMPLE1234567890'), 'the access key is redacted');
});

test('OpenProvider adapter reads the data.results envelope', function (): void {
    $http = new FakeHttpClient([
        new HttpResponse(200, [], json_encode(['code' => 0, 'data' => ['token' => 'token-123']]) ?: ''),
        new HttpResponse(200, [], fixture('openprovider_domains.json')),
    ]);
    $registrar = new OpenProviderRegistrar($http);
    checkTrue($registrar->configured());

    $domains = $registrar->fetchDomains();
    checkSame(2, count($domains), 'data.results is the list, not data itself');
    checkSame('delta.example', $domains[0]->domain);
    checkSame('301', $domains[0]->providerDomainId);
    checkSame(DomainStatus::Active, $domains[0]->status);
    checkSame(true, $domains[0]->autoRenew);
    checkSame(false, $domains[0]->locked);
    checkSame('2027-03-01', $domains[0]->expiresAt?->format('Y-m-d'));
    checkSame(['ns1.example', 'ns2.example'], $domains[0]->nameservers);
    checkSame('2027-02-01', $domains[0]->renewalAt?->format('Y-m-d'));

    checkSame('epsilon.example', $domains[1]->domain);
    checkSame(DomainStatus::Expired, $domains[1]->status);
    checkSame(false, $domains[1]->autoRenew);
    checkSame(true, $domains[1]->locked, 'clientTransferProhibited is a lock');
    checkSame(['clientTransferProhibited'], $domains[1]->registryStatuses);

    checkSame(2, count($http->requests));
    checkSame('openprovider-test', $http->requests[0][2]['json']['username']);
    checkSame('openprovider-secret', $http->requests[0][2]['json']['password']);
    checkSame('Authorization: Bearer token-123', $http->requests[1][2]['headers'][0]);
    checkTrue(str_contains($http->requests[1][1], 'limit=100'), 'the list asks for 100 domains per page');
    checkTrue(str_contains($http->requests[1][1], 'offset=0'), 'the first page starts at offset 0');
});

test('OpenProvider pagination follows data.total', function (): void {
    $item = static fn (int $id): array => [
        'id' => $id,
        'domain' => ['name' => 'bulk' . $id, 'extension' => 'example'],
        'status' => 'ACT',
        'registry_expiration_date' => '2027-03-01',
        'autorenew' => true,
    ];
    $http = new FakeHttpClient([
        new HttpResponse(200, [], json_encode(['code' => 0, 'data' => ['token' => 'token-123']]) ?: ''),
        new HttpResponse(200, [], json_encode([
            'code' => 0,
            'data' => ['total' => 101, 'results' => array_map($item, range(1, 100))],
            'desc' => '',
        ]) ?: ''),
        new HttpResponse(200, [], json_encode([
            'code' => 0,
            'data' => ['total' => 101, 'results' => [$item(101)]],
            'desc' => '',
        ]) ?: ''),
    ]);

    $domains = (new OpenProviderRegistrar($http))->fetchDomains();
    checkSame(101, count($domains));
    checkSame('bulk1.example', $domains[0]->domain);
    checkSame('bulk101.example', $domains[100]->domain);
    checkSame(3, count($http->requests), 'one login and two pages');
    checkTrue(str_contains($http->requests[2][1], 'offset=100'), 'the second page starts at offset 100');
});

test('OpenProvider errors are not reported as empty lists', function (): void {
    $login = new HttpResponse(200, [], '{"code":0,"data":{"token":"token-123"},"desc":""}');
    $cases = [
        ['code 392', new HttpResponse(200, [], '{"code":392,"desc":"Permission denied","data":{}}'), ['code 392', 'Permission denied']],
        ['HTTP 403', new HttpResponse(403, [], '{"code":403,"desc":"IP not allowed"}'), ['HTTP 403', 'IP not allowed']],
        ['maintenance', new HttpResponse(200, [], '{"code":0,"desc":"Service is under maintenance","data":{}}'), ['maintenance']],
    ];
    foreach ($cases as [$label, $failure, $expected]) {
        $http = new FakeHttpClient([$login, $failure]);
        $message = '';
        try {
            (new OpenProviderRegistrar($http))->fetchDomains();
        } catch (\DomainSolutions\Registrar\RegistrarException $e) {
            $message = $e->getMessage();
        }
        foreach ($expected as $needle) {
            checkTrue(str_contains($message, $needle), $label . ': message must contain ' . $needle);
        }
    }

    $empty = new FakeHttpClient([
        $login,
        new HttpResponse(200, [], '{"code":0,"data":{"total":0,"results":[]},"desc":""}'),
    ]);
    checkSame([], (new OpenProviderRegistrar($empty))->fetchDomains(), 'an empty account is a valid response');
});

test('101Domain JSON adapter and derived lock state', function (): void {
    $http = new FakeHttpClient([new HttpResponse(200, [], fixture('101domain_domains.json'))]);
    $registrar = new Domain101Registrar($http);
    checkTrue($registrar->configured());
    $domains = $registrar->fetchDomains();
    checkSame(1, count($domains));
    checkSame('epsilon.example', $domains[0]->domain);
    checkSame(true, $domains[0]->locked);
    checkSame(false, $domains[0]->autoRenew);
    checkSame(DomainStatus::Active, $domains[0]->status);
});

test('reCAPTCHA verification', function (): void {
    $http = new FakeHttpClient([new HttpResponse(200, [], '{"success":true,"score":0.9}')]);
    $recaptcha = new Recaptcha($http, 'secret-key', 'site-key');
    checkSame('site-key', $recaptcha->siteKey());
    checkTrue($recaptcha->verify('client-token', '203.0.113.9'));
    checkSame(Recaptcha::VERIFY_URL, $http->requests[0][1]);
    checkSame('secret-key', $http->requests[0][2]['form']['secret']);
    checkSame('203.0.113.9', $http->requests[0][2]['form']['remoteip']);

    $lowScore = new Recaptcha(
        new FakeHttpClient([new HttpResponse(200, [], '{"success":true,"score":0.1}')]),
        'secret-key',
        'site-key'
    );
    checkSame(false, $lowScore->verify('client-token', '203.0.113.9'));

    $denied = new Recaptcha(
        new FakeHttpClient([new HttpResponse(200, [], '{"success":false}')]),
        'secret-key',
        'site-key'
    );
    checkSame(false, $denied->verify('client-token', '203.0.113.9'));

    $unused = new FakeHttpClient([]);
    checkSame(false, (new Recaptcha($unused, 'secret-key', 'site-key'))->verify('', '203.0.113.9'));
    checkSame(0, count($unused->requests));

    checkSame(null, Recaptcha::fromEnv(new FakeHttpClient([])), 'captcha must stay off without keys');
});

test('curl client emits no deprecation notices', function (): void {
    if (!function_exists('curl_init')) {
        // Hosts without ext-curl cannot exercise the client; the Docker image has it.
        return;
    }

    $deprecations = [];
    set_error_handler(static function (int $type, string $message) use (&$deprecations): bool {
        if ($type === E_DEPRECATED) {
            $deprecations[] = $message;
        }

        return true;
    });

    try {
        $client = new CurlHttpClient(1);
        $response = $client->request('GET', 'http://127.0.0.1:1/', ['retries' => 0, 'timeout' => 1]);
    } finally {
        restore_error_handler();
    }

    checkSame(0, $response->status, 'a refused connection must report as a network error');
    checkSame([], $deprecations, 'deprecation notices');
});

$runProbe = static function (string $args): array {
    $output = [];
    $code = 0;
    exec(
        escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/opensrs-probe.php') . ' ' . $args . ' 2>&1',
        $output,
        $code
    );

    return [$code, implode("\n", $output)];
};

test('--expect makes a signature comparison fail loudly', function () use ($runProbe): void {
    [$code, $out] = $runProbe('--sign-only --lookup=a.nu --pretty --expect=E63D4FC53653FE6BF77F30F6A3C38FE7');
    checkSame(0, $code, "a MATCH must exit 0:\n" . $out);
    checkTrue(str_contains($out, '(MATCH)'), 'MATCH must be printed');
    checkTrue(
        str_contains($out, 'X-Signature   : e63d4fc53653fe6bf77f30f6a3c38fe7'),
        'the expected value must be compared against the pretty LOOKUP vector'
    );

    [$code, $out] = $runProbe('--sign-only --lookup=a.nu --pretty --expect=00000000000000000000000000000000');
    checkSame(1, $code, 'a MISMATCH must exit 1');
    checkTrue(str_contains($out, '(MISMATCH)'), 'MISMATCH must be printed');

    // The guard runs before the request: a wrong expectation must never reach the
    // network, even when --sign-only was not passed.
    [$code, $out] = $runProbe('--lookup=a.nu --pretty --endpoint=http://127.0.0.1:1 --expect=00000000000000000000000000000000');
    checkSame(1, $code, 'a mismatching send must exit 1');
    checkTrue(str_contains($out, 'nothing was sent'), 'the mismatching send must say it sent nothing');

    [$code, $out] = $runProbe('--sign-only --expect=not-a-signature');
    checkSame(2, $code, 'a malformed --expect value must exit 2');
    checkTrue(str_contains($out, '32 hex characters'), 'the malformed value must be explained');
});

test('toolbox targets are normalized before any network call', function (): void {
    checkSame('example.com', ToolTarget::domain(' Example.COM. '));
    checkSame('_dmarc.icc.gg', ToolTarget::domain('_DMARC.icc.gg.'));
    checkSame('_security.icc.gg', ToolTarget::domain('_security.icc.gg'));
    checkSame('invalid._report._dmarc.icc.gg', ToolTarget::domain('invalid._report._dmarc.icc.gg'));
    checkSame('domain:_dmarc.icc.gg', ToolTarget::rdapTarget('_dmarc.icc.gg'));
    checkSame('domain:example.com', ToolTarget::rdapTarget('example.com.'));
    checkSame('ip:203.0.113.10', ToolTarget::rdapTarget('203.0.113.10'));
    checkSame('autnum:64500', ToolTarget::rdapTarget('AS64500'));
    checkSame('203.0.113.10', ToolTarget::host('203.0.113.10'));
    checkSame('fe80::1', ToolTarget::ip('fe80::1%eth0'));
    checkSame(443, ToolTarget::port('443'));
    checkSame(1, ToolTarget::port(1));
    checkSame(65535, ToolTarget::port(65535));
    checkSame('10.2.0.192.in-addr.arpa', ToolTarget::reverseName('192.0.2.10'));
    checkSame(
        '1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa',
        ToolTarget::reverseName('2001:db8::1')
    );

    // The toolbox must never become an SSRF pivot: loopback, link-local and the
    // unspecified address are refused, while RFC1918 hosts stay reachable.
    checkTrue(ToolTarget::isForbiddenAddress('127.0.0.1'));
    checkTrue(ToolTarget::isForbiddenAddress('127.10.0.5'));
    checkTrue(ToolTarget::isForbiddenAddress('169.254.169.254'));
    checkTrue(ToolTarget::isForbiddenAddress('::1'));
    checkTrue(ToolTarget::isForbiddenAddress('fe80::1'));
    checkSame(false, ToolTarget::isForbiddenAddress('192.168.1.10'));
    checkSame(false, ToolTarget::isForbiddenAddress('203.0.113.10'));

    foreach ([
        static fn () => ToolTarget::domain('not a domain'),
        static fn () => ToolTarget::domain('bad-.example'),
        static fn () => ToolTarget::domain('bad..example'),
        static fn () => ToolTarget::domain('example._bad'),
        static fn () => ToolTarget::ip('999.0.0.1'),
        static fn () => ToolTarget::rdapTarget('   '),
        static fn () => ToolTarget::port(0),
        static fn () => ToolTarget::port(70000),
    ] as $index => $callback) {
        try {
            $callback();
            throw new RuntimeException('case ' . $index . ' should have been rejected');
        } catch (ToolException $e) {
            checkTrue(in_array($e->errorCode, ['invalid_target', 'invalid_request'], true), 'unexpected code ' . $e->errorCode);
        }
    }
});

test('toolbox reports unknown tools and turns target errors into results', function (): void {
    $toolbox = Toolbox::default(new FakeHttpClient([]));
    checkSame(['dig', 'nslookup', 'delv', 'rdap', 'whois', 'nc'], $toolbox->ids());
    checkSame(6, count($toolbox->descriptors()));

    try {
        $toolbox->get('traceroute');
        throw new RuntimeException('expected ToolException');
    } catch (ToolException $e) {
        checkSame('unsupported_tool', $e->errorCode);
    }

    $result = $toolbox->run('dig', ['target' => 'not a domain', 'type' => 'A']);
    checkSame(false, $result->ok());
    checkSame('invalid_target', $result->error['code'] ?? null);
    checkSame([], $result->records);

    $result = $toolbox->run('dig', ['target' => 'example.com', 'type' => 'BOGUS']);
    checkSame('invalid_request', $result->error['code'] ?? null);

    $result = $toolbox->run('nc', ['host' => 'example.com', 'port' => 0]);
    checkSame('invalid_request', $result->error['code'] ?? null);

    $result = $toolbox->run('nc', ['host' => 'example.com', 'port' => 80, 'family' => 'ipv5']);
    checkSame('invalid_request', $result->error['code'] ?? null);

    try {
        (new NetcatClient())->probe('192.0.2.10', 80, 'tcp', '', 2048, 'ipv6');
        throw new RuntimeException('an IPv4 literal must not be accepted for the IPv6 family');
    } catch (ToolException $e) {
        checkSame('invalid_target', $e->errorCode);
    }

    $failure = ToolResult::failure('whois', 'example.com', 'upstream_error', 'WHOIS timed out.', 42);
    checkSame(false, $failure->ok());
    checkSame(42, $failure->toArray()['duration_ms']);
    checkSame('upstream_error', $failure->toArray()['error']['code'] ?? null);
});

test('delv marks authenticated answers as fully validated', function (): void {
    $validated = new class implements DnsResolverInterface {
        public function query(string $name, string $type): DnsAnswer
        {
            return new DnsAnswer([new DnsRecord($name, $type, 300, '192.0.2.1')], true, 0, 'NOERROR', 'cloudflare-dns.com');
        }
    };
    $result = (new DelvTool($validated))->run(['target' => 'example.com', 'type' => 'A']);
    checkSame(true, $result->summary['dnssec_validated'] ?? null);
    checkTrue(str_contains($result->raw, ';; fully validated'));
    checkSame(false, str_contains($result->raw, 'did not mark this answer'));

    $insecure = new class implements DnsResolverInterface {
        public function query(string $name, string $type): DnsAnswer
        {
            return new DnsAnswer([new DnsRecord($name, $type, 300, '192.0.2.1')], false, 0, 'NOERROR', 'cloudflare-dns.com');
        }
    };
    $result = (new DelvTool($insecure))->run(['target' => 'example.com', 'type' => 'A']);
    checkSame(false, $result->summary['dnssec_validated'] ?? null);
    checkTrue(str_contains($result->raw, 'did not mark this answer'));
    checkSame(false, str_contains($result->raw, ';; fully validated'));
});

test('SOA records include the minimum TTL field', function (): void {
    $resolver = new SystemDnsResolver();
    $method = new ReflectionMethod($resolver, 'toRecord');
    $record = $method->invoke($resolver, [
        'host' => 'example.com',
        'type' => 'SOA',
        'ttl' => 900,
        'mname' => 'ns1.example.com',
        'rname' => 'hostmaster.example.com',
        'serial' => 5,
        'refresh' => 7200,
        'retry' => 900,
        'expire' => 1209600,
        'minimum-ttl' => 86400,
    ]);
    checkSame(
        'ns1.example.com hostmaster.example.com 5 7200 900 1209600 86400',
        $record->value
    );
});

test('RDAP summary flattens registrar, nameservers and DNSSEC', function (): void {
    $summary = RdapClient::summarize([
        'objectClassName' => 'domain',
        'ldhName' => 'example.com',
        'status' => ['active', 'client transfer prohibited'],
        'secureDNS' => ['delegationSigned' => true, 'dsData' => [['keyTag' => 1], ['keyTag' => 2]]],
        'nameservers' => [['ldhName' => 'NS1.Example.COM.'], ['unicodeName' => 'ns2.example.com'], ['ldhName' => '']],
        'events' => [
            ['eventAction' => 'registration', 'eventDate' => '1995-08-14T04:00:00Z'],
            ['eventAction' => 'expiration', 'eventDate' => '2027-08-13T04:00:00Z'],
            ['eventAction' => 'ignored'],
        ],
        'entities' => [
            ['roles' => ['registrant'], 'vcardArray' => ['vcard', [['fn', [], 'text', 'Registrant Person']]]],
            [
                'handle' => '376',
                'roles' => ['registrar'],
                'vcardArray' => ['vcard', [
                    ['fn', [], 'text', 'RESERVED-Internet Assigned Numbers Authority'],
                    ['org', [], 'text', 'IANA'],
                    ['email', [], 'text', 'abuse@example.com'],
                ]],
            ],
        ],
        'notices' => [['title' => 'Terms of Use'], ['title' => '']],
    ]);

    checkSame('domain', $summary['object_class']);
    checkSame(['active', 'client transfer prohibited'], $summary['status']);
    checkSame(['ns1.example.com', 'ns2.example.com'], $summary['nameservers']);
    checkSame(true, $summary['dnssec']['signed']);
    checkSame(2, $summary['dnssec']['ds_count']);
    checkSame('2027-08-13T04:00:00Z', $summary['events']['expiration']);
    checkSame(false, isset($summary['events']['ignored']));
    checkSame('RESERVED-Internet Assigned Numbers Authority', $summary['registrar']['name']);
    checkSame('IANA', $summary['registrar']['organization']);
    checkSame(['abuse@example.com'], $summary['registrar']['emails']);
    checkSame('376', $summary['registrar']['handle']);
    checkSame(['Terms of Use'], $summary['notices']);
    checkSame(2, count($summary['entities']));
});

test('RDAP follows only HTTPS redirects and blocks private hops', function (): void {
    $http = new FakeHttpClient([new HttpResponse(302, ['location' => 'http://rdap.example.com/domain/example.com'], '')]);
    try {
        (new RdapClient($http))->lookup('domain:example.com');
        throw new RuntimeException('a plain HTTP redirect must be refused');
    } catch (ToolException $e) {
        checkSame('upstream_error', $e->errorCode);
        checkTrue(str_contains($e->getMessage(), 'HTTPS'));
    }

    $http = new FakeHttpClient([new HttpResponse(301, ['location' => 'https://127.0.0.1/domain/example.com'], '')]);
    try {
        (new RdapClient($http))->lookup('domain:example.com');
        throw new RuntimeException('a loopback redirect must be refused');
    } catch (ToolException $e) {
        checkTrue(str_contains($e->getMessage(), 'blocked'));
    }

    $http = new FakeHttpClient([
        new HttpResponse(302, ['location' => '/domain/example.com'], ''),
        new HttpResponse(200, [], (string) json_encode(['objectClassName' => 'domain', 'ldhName' => 'example.com'])),
    ]);
    $lookup = (new RdapClient($http))->lookup('domain:example.com');
    checkSame('https://rdap.org/domain/example.com', $lookup['url']);
    checkSame('example.com', $lookup['data']['ldhName'] ?? null);
    checkSame(2, count($http->requests));
});

test('RDAP client bounds concurrency, caches and surfaces backpressure', function (): void {
    $http = new class implements HttpClientInterface {
        /** @var list<array<string, mixed>> */
        public array $options = [];

        public function request(string $method, string $url, array $options = []): HttpResponse
        {
            $this->options[] = $options;
            if (count($this->options) === 1) {
                return new HttpResponse(302, ['location' => 'https://rdap.example.com/domain/example.com'], '');
            }
            return new HttpResponse(200, [], (string) json_encode(['objectClassName' => 'domain', 'ldhName' => 'example.com']));
        }
    };
    $lookup = (new RdapClient($http, 3, 250, 120, 7))->lookup('domain:example.com');
    checkSame('https://rdap.example.com/domain/example.com', $lookup['url']);
    checkSame(2, count($http->options));
    foreach ($http->options as $options) {
        checkSame(7, $options['timeout']);
        checkSame(0, $options['retries'], 'RDAP must not sleep through retry backoffs');
        checkSame(['key' => 'rdap', 'limit' => 3, 'wait_ms' => 250], $options['gate']);
        checkSame(120, $options['cache']['ttl']);
        checkSame(250, $options['cache']['wait_ms']);
    }

    $busy = new class implements HttpClientInterface {
        public function request(string $method, string $url, array $options = []): HttpResponse
        {
            throw new RequestBusyException('busy', 2);
        }
    };
    try {
        (new RdapClient($busy))->lookup('domain:example.com');
        throw new RuntimeException('a busy HTTP gate must surface as a ToolException');
    } catch (ToolException $e) {
        checkSame('rate_limited', $e->errorCode);
        checkSame(2, $e->details['retry_after'] ?? null);
    }
});

test('request gate limits concurrency, waits and exclusive locks', function (): void {
    $dir = sys_get_temp_dir() . '/ds-gate-' . bin2hex(random_bytes(4));
    $gate = new RequestGate($dir);

    $inside = $gate->run('rdap', 1, 0, static function () use ($gate): string {
        try {
            $gate->run('rdap', 1, 0, static fn (): string => 'second');
            return 'second-ran';
        } catch (RequestBusyException) {
            return 'busy';
        }
    });
    checkSame('busy', $inside, 'a held slot must reject overflow');
    checkSame('ok', $gate->run('rdap', 1, 0, static fn (): string => 'ok'), 'the slot is released afterwards');

    $started = microtime(true);
    $waited = $gate->run('wait-key', 1, 0, static function () use ($gate): string {
        try {
            $gate->run('wait-key', 1, 60, static fn (): string => 'second');
            return 'second-ran';
        } catch (RequestBusyException) {
            return 'busy';
        }
    });
    checkSame('busy', $waited);
    checkTrue(microtime(true) - $started >= 0.04, 'queue wait must be bounded but honoured');

    $secondSlot = $gate->run('two', 2, 0, static function () use ($gate): string {
        return $gate->run('two', 2, 0, static fn (): string => 'ok');
    });
    checkSame('ok', $secondSlot, 'two slots must allow a second caller');

    $locked = $gate->lock('same-target', 0, static function () use ($gate): string {
        try {
            $gate->lock('same-target', 0, static fn (): string => 'second');
            return 'second-ran';
        } catch (RequestBusyException) {
            return 'busy';
        }
    });
    checkSame('busy', $locked, 'single-flight lock must reject a duplicate');

    foreach (glob($dir . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($dir);
});

test('response cache stores, expires and rejects corrupt entries', function (): void {
    $dir = sys_get_temp_dir() . '/ds-cache-' . bin2hex(random_bytes(4));
    $cache = new ResponseCache($dir);
    $cache->put('rdap:https://example.test/domain/example.com', new HttpResponse(200, ['content-type' => 'application/rdap+json'], '{"ldhName":"example.com"}'), 60);
    $hit = $cache->get('rdap:https://example.test/domain/example.com');
    checkTrue($hit !== null, 'a cached response must be returned');
    checkSame(200, $hit->status);
    checkSame('application/rdap+json', $hit->header('content-type'));
    checkSame('{"ldhName":"example.com"}', $hit->body);
    checkSame(null, $cache->get('missing'));

    $cache->put('disabled', new HttpResponse(200, [], 'x'), 0);
    checkSame(null, $cache->get('disabled'), 'TTL 0 must disable caching');

    $cache->put('corrupt', new HttpResponse(200, [], 'x'), 60);
    foreach (glob($dir . '/*') ?: [] as $file) {
        file_put_contents($file, 'not-json');
    }
    checkSame(null, $cache->get('corrupt'), 'corrupt entries must be ignored');
    foreach (glob($dir . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($dir);
});

test('API key secrets are random, prefixed and stored as SHA-256', function (): void {
    $secret = ApiKeyRepository::generate();
    checkTrue(preg_match('/^ds_[a-f0-9]{48}$/', $secret) === 1, 'unexpected secret shape: ' . $secret);
    checkSame('ds_', ApiKeyRepository::PREFIX);
    checkSame(substr($secret, 0, 11), ApiKeyRepository::prefixOf($secret));
    checkSame(11, strlen(ApiKeyRepository::prefixOf($secret)));
    checkSame(hash('sha256', $secret), ApiKeyRepository::hash($secret));
    checkSame(64, strlen(ApiKeyRepository::hash($secret)));
    checkTrue(ApiKeyRepository::generate() !== ApiKeyRepository::generate(), 'secrets must not repeat');

    // Only the hash is stored, so the plaintext secret never leaves memory.
    checkSame(false, str_contains(ApiKeyRepository::hash($secret), $secret));
});

test('IP allow-lists accept addresses, CIDR ranges and comments', function (): void {
    checkTrue(IpMatcher::isValidList(''));
    checkTrue(IpMatcher::isValidList("203.0.113.10\n198.51.100.0/24 # office\n2001:db8::/48"));
    checkSame(false, IpMatcher::isValidList('203.0.113.10/33'));
    checkSame(false, IpMatcher::isValidList('not-an-ip'));
    checkSame(['203.0.113.10', '198.51.100.0/24'], IpMatcher::split("203.0.113.10\n\n198.51.100.0/24"));
    checkTrue(IpMatcher::matches('203.0.113.42', '203.0.113.0/24'));
    checkSame(false, IpMatcher::matches('198.51.100.42', '203.0.113.0/24'));
});

test('Registro.br manual entries validate domains and match RDAP entity handles', function (): void {
    checkSame(5, NicBrRegistrar::DEFAULT_LOOKUP_DELAY_SECONDS);
    checkTrue(NicBrRegistrar::isValidDomain('exemplo.com.br'));
    checkTrue(NicBrRegistrar::isValidDomain('example.br'));
    checkSame(false, NicBrRegistrar::isValidDomain('exemplo.com'));
    checkSame(false, NicBrRegistrar::isValidDomain('https://exemplo.com.br'));
    checkTrue(NicBrRegistrar::isValidHandle('12.ABC.345/01DE-35'));
    checkSame(false, NicBrRegistrar::isValidHandle('   '));
    checkSame('12ABC34501DE35', NicBrRegistrar::normalizeHandle('12.ABC.345/01DE-35'));
    checkSame(
        ['exemplo.com.br', 'outro.com.br'],
        NicBrRegistrar::parseDomainList(" Exemplo.com.br\nOUTRO.com.br, exemplo.com.br ")
    );
    checkSame([], NicBrRegistrar::parseDomainList("  \n , ; "));
    checkSame(
        ['12ABC34501DE35', 'ICA21', 'OTHER'],
        NicBrRegistrar::entityHandles([
            'entities' => [
                ['handle' => '12ABC34501DE35', 'entities' => [['handle' => 'ICA21']]],
                ['handle' => 'OTHER'],
            ],
        ])
    );
});

test('client address honours trusted proxies and ignores spoofed forwarding', function (): void {
    // No trusted proxy: forwarded headers are never believed.
    checkSame('198.51.100.7', Security::resolveClientIp([
        'REMOTE_ADDR' => '198.51.100.7',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
    ], ''));

    // An exact trusted proxy supplies the client address.
    checkSame('203.0.113.9', Security::resolveClientIp([
        'REMOTE_ADDR' => '10.0.0.5',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
    ], '10.0.0.5'));

    // CIDR ranges are accepted, which also covers Docker/Kubernetes networks.
    checkSame('203.0.113.9', Security::resolveClientIp([
        'REMOTE_ADDR' => '10.0.0.5',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
    ], '10.0.0.0/8'));

    // Read right to left: a spoofed leftmost entry is ignored; trusted hops
    // in the middle are skipped and the real client is returned.
    checkSame('203.0.113.9', Security::resolveClientIp([
        'REMOTE_ADDR' => '10.0.0.5',
        'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 203.0.113.9, 10.0.0.6',
    ], '10.0.0.0/8'));

    // X-Real-IP is used only when X-Forwarded-For is absent.
    checkSame('203.0.113.10', Security::resolveClientIp([
        'REMOTE_ADDR' => '10.0.0.5',
        'HTTP_X_REAL_IP' => '203.0.113.10',
    ], '10.0.0.0/8'));

    // A malformed forwarded value falls back to the proxy address.
    checkSame('10.0.0.5', Security::resolveClientIp([
        'REMOTE_ADDR' => '10.0.0.5',
        'HTTP_X_FORWARDED_FOR' => 'not-an-ip',
    ], '10.0.0.0/8'));
});

test('trusted proxy hops resolve the client without listing proxy addresses', function (): void {
    // One proxy: the rightmost X-Forwarded-For entry is the client.
    checkSame('203.0.113.9', Security::resolveClientIp([
        'REMOTE_ADDR' => '10.0.0.5',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
    ], '', 1));

    // A client-supplied leftmost entry is ignored.
    checkSame('203.0.113.9', Security::resolveClientIp([
        'REMOTE_ADDR' => '10.0.0.5',
        'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 203.0.113.9',
    ], '', 1));

    // Two proxies: the rightmost entry is the near proxy, the next one is the client.
    checkSame('203.0.113.9', Security::resolveClientIp([
        'REMOTE_ADDR' => '10.0.0.6',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.9, 10.0.0.5',
    ], '', 2));

    // Too few hops fail closed to the direct peer instead of trusting deeper values.
    checkSame('10.0.0.5', Security::resolveClientIp([
        'REMOTE_ADDR' => '10.0.0.5',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
    ], '', 2));

    // Hop trust is opt-in.
    checkSame('10.0.0.5', Security::resolveClientIp([
        'REMOTE_ADDR' => '10.0.0.5',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
    ], '', 0));

    // When TRUSTED_PROXIES is configured it takes precedence over hop trust.
    checkSame('198.51.100.7', Security::resolveClientIp([
        'REMOTE_ADDR' => '198.51.100.7',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
    ], '203.0.113.0/24', 1));

    // X-Real-IP still works as a fallback in hop mode.
    checkSame('203.0.113.10', Security::resolveClientIp([
        'REMOTE_ADDR' => '10.0.0.5',
        'HTTP_X_REAL_IP' => '203.0.113.10',
    ], '', 1));
});

$ssoOutput = [];
$ssoCode = 0;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/sso_helpers_test.php') . ' 2>&1', $ssoOutput, $ssoCode);
test('SSO helper suite', function () use ($ssoCode, $ssoOutput): void {
    checkSame(0, $ssoCode, "sso_helpers_test.php failed:\n" . implode("\n", $ssoOutput));
});

$authOutput = [];
$authCode = 0;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/auth_test.php') . ' 2>&1', $authOutput, $authCode);
test('authentication configuration suite', function () use ($authCode, $authOutput): void {
    checkSame(0, $authCode, "auth_test.php failed:\n" . implode("\n", $authOutput));
});

echo "\n{$checks} checks, {$failures} failed.\n";
exit($failures === 0 ? 0 : 1);

