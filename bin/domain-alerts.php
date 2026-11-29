<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$options = getopt('', ['dry-run', 'test::']);
$alerts = new \DomainSolutions\Alert\AlertRepository($db, $app->clock);
$domains = new \DomainSolutions\Registrar\RegistrarRepository($db, $app->clock);
$ddns = new \DomainSolutions\Ddns\DdnsRepository($db, $app->clock);
$mailer = \DomainSolutions\Alert\MailerFactory::make($app->settings);
$renderer = new \DomainSolutions\Alert\EmailRenderer($app->translator, APP_URL);
$engine = new \DomainSolutions\Alert\AlertEngine(
    $alerts,
    $domains,
    $ddns,
    $app->settings,
    $mailer,
    $renderer,
    $app->translator,
    $app->clock
);

if (isset($options['test'])) {
    $to = is_string($options['test']) && $options['test'] !== '' ? $options['test'] : (string) ($app->settings->get('alert_recipients', ALERT_TO) ?? ALERT_TO);
    $result = $engine->sendTest($to);
    fwrite($result['ok'] ? STDOUT : STDERR, $result['message'] . "\n");
    exit($result['ok'] ? 0 : 1);
}

$result = $engine->run(isset($options['dry-run']));
if ($result->skipped) {
    fwrite(STDOUT, 'Skipped: ' . $result->error . "\n");
    exit(0);
}
if (!$result->ok) {
    fwrite(STDERR, 'Alert run failed: ' . $result->error . "\n");
    exit(1);
}

fwrite(STDOUT, sprintf(
    "Alert run complete: %d active, %d due, %d sent, %d resolved.\n",
    $result->issues,
    $result->due,
    $result->sent,
    $result->resolved
));
