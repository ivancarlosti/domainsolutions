<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/dbconfig.php';

use DomainSolutions\Alert\AlertEngine;
use DomainSolutions\Alert\AlertRepository;
use DomainSolutions\Alert\EmailMessage;
use DomainSolutions\Alert\EmailRenderer;
use DomainSolutions\Alert\MailerInterface;
use DomainSolutions\Api\ApiKeyRepository;
use DomainSolutions\Api\ApiRateLimiter;
use DomainSolutions\App;
use DomainSolutions\Ddns\DdnsRepository;
use DomainSolutions\Dns\AwsCredentialsRepository;
use DomainSolutions\Http\HttpClientInterface;
use DomainSolutions\Http\HttpResponse;
use DomainSolutions\I18n\Translator;
use DomainSolutions\Net\IpMatcher;
use DomainSolutions\Registrar\DomainStatus;
use DomainSolutions\Registrar\NicBrRegistrar;
use DomainSolutions\Registrar\RegistrarCapabilities;
use DomainSolutions\Registrar\RegistrarDomain;
use DomainSolutions\Registrar\RegistrarInterface;
use DomainSolutions\Registrar\RegistrarPool;
use DomainSolutions\Registrar\RegistrarRepository;
use DomainSolutions\Registrar\RegistrarSyncQueue;
use DomainSolutions\Registrar\RegistrarSyncService;
use DomainSolutions\Registrar\SyncResult;
use DomainSolutions\Settings\SettingsRepository;
use DomainSolutions\Tools\RdapClient;

final class FakeMailer implements MailerInterface
{
    /** @var list<EmailMessage> */
    public array $messages = [];

    public function send(EmailMessage $message): void
    {
        $this->messages[] = $message;
    }
}

final class FakeRdapHttp implements HttpClientInterface
{
    public function __construct(private HttpResponse $response)
    {
    }

    public function request(string $method, string $url, array $options = []): HttpResponse
    {
        return $this->response;
    }
}

final class FakeRegistrar implements RegistrarInterface
{
    public function id(): string
    {
        return 'fake';
    }

    public function account(): string
    {
        return 'default';
    }

    public function capabilities(): RegistrarCapabilities
    {
        return new RegistrarCapabilities(true, true, true, true, true, true);
    }

    public function configured(): bool
    {
        return true;
    }

    public function fetchDomains(): array
    {
        return [];
    }
}

$checks = 0;
$failures = 0;

function check(string $name, callable $callback): void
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

function same(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(($message !== '' ? $message . ': ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

$app = App::boot(dirname(__DIR__));
$db = $app->db;
$db->execute('DELETE FROM alert_state');
$db->execute('DELETE FROM alert_log');
$db->execute('DELETE FROM registrar_domains');
$db->execute('DELETE FROM registrar_sync_jobs');
$db->execute('DELETE FROM registrar_sync_state');
$db->execute('DELETE FROM ddns_entries');
$db->execute('DELETE FROM ddns_auth_failures');
$db->execute('DELETE FROM aws_credentials');
$db->execute('DELETE FROM api_request_log');
$db->execute('DELETE FROM api_keys');

check('migrations created the expected schema', function () use ($db): void {
    $count = (int) ($db->scalar('SELECT COUNT(*) FROM schema_migrations') ?? 0);
    if ($count < 6) {
        throw new RuntimeException('Expected at least 6 migrations, got ' . $count);
    }
    foreach (['users', 'ddns_entries', 'registrar_domains', 'registrar_sync_jobs', 'settings', 'alert_state', 'alert_log', 'api_keys', 'api_request_log'] as $table) {
        if (!$db->tableExists($table)) {
            throw new RuntimeException('Missing table ' . $table);
        }
    }
});

check('AWS credentials are encrypted at rest', function () use ($db): void {
    $repo = new AwsCredentialsRepository($db);
    $repo->save([
        'region' => 'us-east-1',
        'access_key_id' => 'AKIATEST',
        'secret_access_key' => 'aws-secret-value',
        'hosted_zone_id' => 'Z123',
        'approved_fqdn' => 'ddns.example.com',
    ]);
    $raw = (string) $db->scalar('SELECT secret_access_key FROM aws_credentials LIMIT 1');
    if (!str_starts_with($raw, 'enc:v1:')) {
        throw new RuntimeException('Secret was stored in plaintext.');
    }
    $loaded = $repo->get();
    same('aws-secret-value', $loaded['secret_access_key'] ?? null);
});

check('DDNS repository stores hashes and logs', function () use ($app): void {
    $repo = new DdnsRepository($app->db, $app->clock);
    $id = $repo->create('host.example.com', 'client-password', '192.0.2.10', 'A', 300, 'integration');
    $entry = $repo->find($id);
    if ($entry === null || !password_verify('client-password', (string) $entry['password_hash'])) {
        throw new RuntimeException('DDNS password was not hashed.');
    }
    same(null, $entry['ddns_password'] ?? null);
    $repo->log($id, 'update', '192.0.2.1', 'test log');
    $logs = $repo->logs($id, 1, 10);
    same(1, $logs['total']);
    same(1, $repo->counts(48)['total']);
});

check('registrar repository upserts and soft-deletes', function () use ($app): void {
    $repo = new RegistrarRepository($app->db, $app->clock);
    $expires = new DateTimeImmutable('+40 days', new DateTimeZone('UTC'));
    $a = new RegistrarDomain('enom', 'default', 'kept.example', '1', DomainStatus::Active, 'Active', [], null, $expires, null, true, false, ['ns1.example']);
    $b = new RegistrarDomain('enom', 'default', 'gone.example', '2', DomainStatus::Active, 'Active', [], null, $expires, null, true, false, []);
    $repo->upsertManyAndPrune('enom', 'default', [$a, $b], ['kept.example', 'gone.example']);
    same(2, $repo->counts()['total']);
    $repo->prune('enom', 'default', ['kept.example']);
    same(1, $repo->counts()['total']);
    same(1, $repo->paginate([], 1)['total'], 'missing rows stay out of the API/default view');
    same(2, $repo->paginate([], 1, 50, true)['total'], 'the UI can include missing rows');
});

check('registrar repository sorts server-side and keeps NULLs last', function () use ($app): void {
    $db = $app->db;
    $repo = new RegistrarRepository($db, $app->clock);
    $db->execute('DELETE FROM registrar_domains WHERE provider = ?', ['sorttest']);
    $now = $app->clock->now();

    $a = new RegistrarDomain('sorttest', 'default', 'a.example', '1', DomainStatus::Active, 'Active', [], null, $now->modify('+10 days'), null, true, false, ['ns1.example']);
    $b = new RegistrarDomain('sorttest', 'default', 'b.example', '2', DomainStatus::Active, 'Active', [], null, $now->modify('+30 days'), null, false, true, ['ns2.example']);
    $c = new RegistrarDomain('sorttest', 'default', 'c.example', '3', DomainStatus::Active, 'Active', [], null, null, null, null, null, []);
    $repo->upsertManyAndPrune('sorttest', 'default', [$a, $b, $c], ['a.example', 'b.example', 'c.example']);
    $filters = ['provider' => 'sorttest'];

    $order = static fn (array $result): array => array_column($result['rows'], 'domain');
    same(['a.example', 'b.example', 'c.example'], $order($repo->paginate($filters, 1, 50, false, 'days_left', 'asc')), 'expiry ascending');
    same(['b.example', 'a.example', 'c.example'], $order($repo->paginate($filters, 1, 50, false, 'days_left', 'desc')), 'expiry descending with NULL last');
    same(['b.example', 'a.example', 'c.example'], $order($repo->paginate($filters, 1, 50, false, 'auto_renew', 'asc')), 'auto-renew ascending with NULL last');
    same(['a.example', 'b.example', 'c.example'], $order($repo->paginate($filters, 1, 50, false, 'locked', 'asc')), 'transfer lock ascending with NULL last');
    same(['b.example', 'a.example', 'c.example'], $order($repo->paginate($filters, 1, 50, false, 'nameservers', 'desc')), 'nameservers descending with NULL last');
    same('', $repo->normalizeSort('not-a-column', 'desc')[0], 'unknown sort keys are ignored');

    $repo->prune('sorttest', 'default', ['c.example']);
    same(3, $repo->paginate($filters, 1, 50, true)['total'], 'missing rows remain visible to the UI');
    $db->execute('DELETE FROM registrar_domains WHERE provider = ?', ['sorttest']);
});

check('registrar sync queue deduplicates, claims and recovers jobs', function () use ($app): void {
    $db = $app->db;
    $queue = new RegistrarSyncQueue($db, $app->clock);
    $db->execute('DELETE FROM registrar_sync_jobs WHERE provider = ?', ['queuetest']);

    $id = $queue->enqueue('queuetest', 'default', 'integration');
    if (!is_int($id)) {
        throw new RuntimeException('enqueue did not return a job id');
    }
    same(null, $queue->enqueue('queuetest', 'default', 'integration'), 'an active job is not queued twice');
    same(1, count(array_filter($queue->pendingIds(), static fn (int $pending): bool => $pending === $id)));
    same(true, $queue->claim($id));
    same(false, $queue->claim($id), 'a job can only be claimed once');
    same(1, count($queue->activeJobs()));

    $queue->finish($id, SyncResult::success('queuetest', 3, 1, 1200));
    $job = $queue->find($id);
    same('success', $job['status'] ?? null);
    same(3, (int) ($job['domain_count'] ?? 0));
    same(1, \DomainSolutions\Registrar\RegistrarSyncQueue::summarize([$job])['ok']);

    $db->execute(
        'UPDATE registrar_sync_jobs SET status = ?, started_at = ? WHERE id = ?',
        ['running', $app->clock->now()->modify('-3 hours')->format('Y-m-d H:i:s'), $id]
    );
    $repo = new RegistrarRepository($db, $app->clock);
    $repo->markRunning('queuetest', 'default');
    same(true, $repo->isLocked('queuetest', 'default'));
    same(1, $queue->recoverStale(), 'a stale running job is recovered');
    same('failed', $queue->find($id)['status'] ?? null);
    same(false, $repo->isLocked('queuetest', 'default'), 'the stale provider lock is released');
    $db->execute('DELETE FROM registrar_sync_jobs WHERE provider = ?', ['queuetest']);
    $db->execute('DELETE FROM registrar_sync_state WHERE provider = ?', ['queuetest']);
});

check('manual Registro.br entries verify ownership and only missing rows can be deleted', function () use ($app): void {
    $db = $app->db;
    $repo = new RegistrarRepository($db, $app->clock);
    $db->execute('DELETE FROM registrar_domains WHERE provider = ?', [NicBrRegistrar::PROVIDER]);

    $rdap = new RdapClient(new FakeRdapHttp(new HttpResponse(200, [], (string) json_encode([
        'objectClassName' => 'domain',
        'handle' => 'exemplo.com.br',
        'ldhName' => 'exemplo.com.br',
        'status' => ['active'],
        'events' => [['eventAction' => 'expiration', 'eventDate' => '2033-04-17T18:03:46Z']],
        'nameservers' => [['ldhName' => 'ns1.example.com']],
        'entities' => [
            ['handle' => '12ABC34501DE35', 'roles' => ['registrant']],
        ],
    ]))));
    // Use a short delay so the suite does not wait five seconds per lookup.
    $nicbr = new NicBrRegistrar($repo, $rdap, 2);

    $repo->addManual(
        NicBrRegistrar::PROVIDER,
        NicBrRegistrar::ACCOUNT,
        'exemplo.com.br',
        NicBrRegistrar::normalizeHandle('12.ABC.345/01DE-35')
    );
    $row = $repo->findByProviderDomain(NicBrRegistrar::PROVIDER, NicBrRegistrar::ACCOUNT, 'exemplo.com.br');
    same(0, (int) ($row['is_present'] ?? 1));
    same('12ABC34501DE35', $row['expected_handle'] ?? null);

    $domains = $nicbr->fetchDomains();
    same(1, count($domains));
    same('exemplo.com.br', $domains[0]->domain);
    same(DomainStatus::Active, $domains[0]->status);
    same('2033-04-17', $domains[0]->expiresAt?->format('Y-m-d'));
    same(['ns1.example.com'], $domains[0]->nameservers);

    // A successful verification marks the row present and preserves the handle.
    $repo->upsertManyAndPrune(NicBrRegistrar::PROVIDER, NicBrRegistrar::ACCOUNT, $domains, ['exemplo.com.br']);
    $row = $repo->findByProviderDomain(NicBrRegistrar::PROVIDER, NicBrRegistrar::ACCOUNT, 'exemplo.com.br');
    same(1, (int) ($row['is_present'] ?? 0));
    same('12ABC34501DE35', $row['expected_handle'] ?? null);
    same(false, $repo->deleteMissing((int) $row['id']), 'an owned domain cannot be removed');

    // A different handle makes the domain unverified/missing; now it can go.
    $db->execute('UPDATE registrar_domains SET expected_handle = ? WHERE id = ?', ['999', (int) $row['id']]);
    same([], $nicbr->fetchDomains());
    $repo->upsertManyAndPrune(NicBrRegistrar::PROVIDER, NicBrRegistrar::ACCOUNT, [], []);
    $row = $repo->findByProviderDomain(NicBrRegistrar::PROVIDER, NicBrRegistrar::ACCOUNT, 'exemplo.com.br');
    same(0, (int) ($row['is_present'] ?? 1));
    same(true, $repo->deleteMissing((int) $row['id']));
    same(null, $repo->findByProviderDomain(NicBrRegistrar::PROVIDER, NicBrRegistrar::ACCOUNT, 'exemplo.com.br'));

    // RDAP verification uses the configured delay between domains.
    $repo->addManual(NicBrRegistrar::PROVIDER, NicBrRegistrar::ACCOUNT, 'one.com.br', '12ABC34501DE35');
    $repo->addManual(NicBrRegistrar::PROVIDER, NicBrRegistrar::ACCOUNT, 'two.com.br', '12ABC34501DE35');
    $started = microtime(true);
    $throttled = $nicbr->fetchDomains();
    $elapsed = microtime(true) - $started;
    same(2, count($throttled));
    if ($elapsed < 2.0) {
        throw new RuntimeException('Expected at least a two-second gap between RDAP lookups, got ' . round($elapsed, 3) . 's.');
    }
    $one = $repo->findByProviderDomain(NicBrRegistrar::PROVIDER, NicBrRegistrar::ACCOUNT, 'one.com.br');
    same(1, (int) ($one['is_present'] ?? 0), 'each successful lookup is persisted immediately');

    $db->execute('DELETE FROM registrar_domains WHERE provider = ?', [NicBrRegistrar::PROVIDER]);
});

check('automatic registrar sync honours the interval and can be disabled', function () use ($app): void {
    $db = $app->db;
    $repo = new RegistrarRepository($db, $app->clock);
    $settings = $app->settings;
    $db->execute('DELETE FROM registrar_sync_state WHERE provider = ?', ['fake']);

    $settings->set('registrar_sync_enabled', '1');
    $settings->set('registrar_sync_interval_hours', '24');
    $settings->forget();

    $service = new RegistrarSyncService(
        $repo,
        new RegistrarPool(['fake' => new FakeRegistrar()]),
        $app->root,
        $settings,
        $app->clock
    );

    same(['fake'], $service->dueProviders(), 'a provider that never synced is due');

    $repo->markRunning('fake', 'default');
    $repo->markSuccess('fake', 'default', 0, 0, 1);
    same([], $service->dueProviders(), 'a recent success postpones the next sync');

    $old = $app->clock->now()->modify('-25 hours')->format('Y-m-d H:i:s');
    $db->execute('UPDATE registrar_sync_state SET last_success_at = ? WHERE provider = ? AND account = ?', [$old, 'fake', 'default']);
    same(['fake'], $service->dueProviders(), 'the provider becomes due after the interval');

    $settings->set('registrar_sync_enabled', '0');
    $settings->forget();
    same([], $service->dueProviders(), 'disabling automatic sync stops due providers');

    $settings->set('registrar_sync_enabled', '0');
    $settings->forget();
    $db->execute('DELETE FROM registrar_sync_state WHERE provider = ?', ['fake']);
});

check('alert engine deduplicates, sends and resolves', function () use ($app): void {
    $db = $app->db;
    $settings = $app->settings;
    $registers = new RegistrarRepository($db, $app->clock);
    $ddns = new DdnsRepository($db, $app->clock);
    $alerts = new AlertRepository($db, $app->clock);
    $now = $app->clock->now();

    $expiring = new RegistrarDomain(
        'enom',
        'default',
        'expiring.example',
        '1',
        DomainStatus::Active,
        'Active',
        [],
        null,
        $now->modify('+2 days'),
        null,
        true,
        false,
        []
    );
    $registers->upsertManyAndPrune('enom', 'default', [$expiring], ['expiring.example']);

    $id = $ddns->create('silent.example.com', 'client-password', '192.0.2.20', 'A', 300, 'silent');
    $db->execute('UPDATE ddns_entries SET last_seen_at = ?, created_at = ? WHERE id = ?', [
        $now->modify('-72 hours')->format('Y-m-d H:i:s'),
        $now->modify('-72 hours')->format('Y-m-d H:i:s'),
        $id,
    ]);

    $settings->set('alerts_enabled', '1');
    $settings->set('alert_recipients', 'ops@example.com');
    $settings->set('alert_domain_days', '30,14,7,3,1');
    $settings->set('alert_ddns_silent_hours', '48');
    $settings->set('alert_repeat_hours', '24');
    $settings->forget();

    $translator = new Translator('en-US', $app->root . '/locales');
    $mailer = new FakeMailer();
    $engine = new AlertEngine(
        $alerts,
        $registers,
        $ddns,
        $settings,
        $mailer,
        new EmailRenderer($translator, ''),
        $translator,
        $app->clock
    );

    $first = $engine->run();
    same(true, $first->ok, $first->error);
    same(2, $first->sent);
    same(1, count($mailer->messages));
    same(2, $alerts->activeCount());

    $second = $engine->run();
    same(0, $second->sent);

    $registers->upsertManyAndPrune('enom', 'default', [
        new RegistrarDomain('enom', 'default', 'expiring.example', '1', DomainStatus::Active, 'Active', [], null, $now->modify('+100 days'), null, true, false, []),
    ], ['expiring.example']);
    $db->execute('UPDATE ddns_entries SET last_seen_at = ? WHERE id = ?', [$now->format('Y-m-d H:i:s'), $id]);
    $resolved = $engine->run();
    same(2, $resolved->resolved);
    same(0, $alerts->activeCount());
});

check('settings secret round-trip', function () use ($app): void {
    $settings = new SettingsRepository($app->db);
    $settings->setSecret('smtp_password', 'smtp-secret');
    $settings->forget();
    same('smtp-secret', $settings->secret('smtp_password'));
});

check('API keys are hashed at rest, rotate safely and honour the allow-list', function () use ($app): void {
    $db = $app->db;
    $keys = new ApiKeyRepository($db, $app->clock);
    same(0, $keys->count());

    $created = $keys->create('Integration key', "203.0.113.0/24\n2001:db8::/48");
    if (preg_match('/^ds_[a-f0-9]{48}$/', $created['key']) !== 1) {
        throw new RuntimeException('Unexpected secret shape: ' . $created['key']);
    }
    same(hash('sha256', $created['key']), (string) $db->scalar('SELECT key_hash FROM api_keys WHERE id = ?', [$created['id']]));
    same(substr($created['key'], 0, 11), (string) $db->scalar('SELECT key_prefix FROM api_keys WHERE id = ?', [$created['id']]));

    same(true, $keys->labelExists('Integration key'));
    same(false, $keys->labelExists('Integration key', $created['id']));
    same($created['id'], (int) ($keys->authenticate($created['key'])['id'] ?? 0));
    same(null, $keys->authenticate('ds_' . str_repeat('0', 48)));
    same(null, $keys->authenticate('not-a-secret'));

    // The router enforces the allow-list with the same matcher the UI validates.
    same(true, IpMatcher::matches('203.0.113.7', (string) $keys->find($created['id'])['allowed_ips']));
    same(false, IpMatcher::matches('198.51.100.7', (string) $keys->find($created['id'])['allowed_ips']));

    $rotated = $keys->rotate($created['id']);
    if (!is_string($rotated)) {
        throw new RuntimeException('Rotating a key must return the new secret.');
    }
    same(null, $keys->authenticate($created['key']));
    same($created['id'], (int) ($keys->authenticate($rotated)['id'] ?? 0));

    $keys->update($created['id'], 'Renamed key', '');
    $row = $keys->find($created['id']);
    same('Renamed key', $row['label'] ?? null);
    same('', $row['allowed_ips'] ?? null);
    same($created['id'], (int) ($keys->authenticate($rotated)['id'] ?? 0));

    $keys->setActive($created['id'], false);
    same(null, $keys->authenticate($rotated));
    $keys->setActive($created['id'], true);
    $keys->touch($created['id'], '203.0.113.7');
    $row = $keys->find($created['id']);
    same(1, (int) $row['request_count']);
    same('203.0.113.7', $row['last_used_ip'] ?? null);

    $keys->delete($created['id']);
    same(0, $keys->count());
});

check('API request log powers the rate limiter, the summary and pruning', function () use ($app): void {
    $db = $app->db;
    $keys = new ApiKeyRepository($db, $app->clock);
    $limiter = new ApiRateLimiter($db, $app->clock);
    $created = $keys->create('Limiter key', '');

    $limiter->record($created['id'], 'get', '/api/v1/domains', 200, '198.51.100.7', 12);
    $limiter->record(null, 'get', '/api/v1/meta', 401, '198.51.100.8', 3);
    same(2, $limiter->summary()['total']);
    same(2, $limiter->summary()['last_24h']);
    same(1, $limiter->summary()['errors_24h']);
    same(8, $limiter->summary()['avg_ms_24h']);

    $recent = $limiter->recent(5);
    same(2, count($recent));
    same('/api/v1/meta', $recent[0]['path'] ?? null);
    same('Limiter key', $recent[1]['label'] ?? null);

    same(false, $limiter->tooMany($created['id'], 5));
    for ($i = 0; $i < 4; $i++) {
        $limiter->record($created['id'], 'GET', '/api/v1/domains', 200, '198.51.100.7', 5);
    }
    same(true, $limiter->tooMany($created['id'], 5));
    same(false, $limiter->tooMany($created['id'], 0));
    same(false, $limiter->tooMany($created['id'], 6));

    $db->execute(
        'INSERT INTO api_request_log (api_key_id, method, path, status_code, ip_address, duration_ms, created_at) VALUES (NULL, ?, ?, ?, ?, ?, ?)',
        ['GET', '/api/v1/meta', 200, '198.51.100.9', 1, $app->clock->now()->modify('-90 days')->format('Y-m-d H:i:s')]
    );
    same(1, $limiter->prune(30));
    same(6, $limiter->summary()['total']);

    $keys->delete($created['id']);
});

echo "\n{$checks} integration checks, {$failures} failed.\n";
exit($failures === 0 ? 0 : 1);

