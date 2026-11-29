<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/dbconfig.php';

use DomainSolutions\Alert\AlertEngine;
use DomainSolutions\Alert\AlertRepository;
use DomainSolutions\Alert\EmailMessage;
use DomainSolutions\Alert\EmailRenderer;
use DomainSolutions\Alert\MailerInterface;
use DomainSolutions\App;
use DomainSolutions\Ddns\DdnsRepository;
use DomainSolutions\Dns\AwsCredentialsRepository;
use DomainSolutions\I18n\Translator;
use DomainSolutions\Registrar\DomainStatus;
use DomainSolutions\Registrar\RegistrarDomain;
use DomainSolutions\Registrar\RegistrarRepository;
use DomainSolutions\Settings\SettingsRepository;

final class FakeMailer implements MailerInterface
{
    /** @var list<EmailMessage> */
    public array $messages = [];

    public function send(EmailMessage $message): void
    {
        $this->messages[] = $message;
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
$db->execute('DELETE FROM ddns_entries');
$db->execute('DELETE FROM ddns_auth_failures');
$db->execute('DELETE FROM aws_credentials');

check('migrations created the expected schema', function () use ($db): void {
    $count = (int) ($db->scalar('SELECT COUNT(*) FROM schema_migrations') ?? 0);
    if ($count < 6) {
        throw new RuntimeException('Expected at least 6 migrations, got ' . $count);
    }
    foreach (['users', 'ddns_entries', 'registrar_domains', 'settings', 'alert_state', 'alert_log'] as $table) {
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

echo "\n{$checks} integration checks, {$failures} failed.\n";
exit($failures === 0 ? 0 : 1);

