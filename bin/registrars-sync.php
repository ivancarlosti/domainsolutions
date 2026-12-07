<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$options = getopt('', ['provider::', 'due', 'queue']);
$repository = new \DomainSolutions\Registrar\RegistrarRepository($db, $app->clock);
$awsCredentials = new \DomainSolutions\Dns\AwsCredentialsRepository($db);
$pool = new \DomainSolutions\Registrar\RegistrarPool(
    null,
    $awsCredentials,
    $repository,
    $app->settings->int(
        'registrar_rdap_delay_seconds',
        \DomainSolutions\Registrar\NicBrRegistrar::DEFAULT_LOOKUP_DELAY_SECONDS
    )
);
$queue = new \DomainSolutions\Registrar\RegistrarSyncQueue($db, $app->clock, $root);
$service = new \DomainSolutions\Registrar\RegistrarSyncService(
    $repository,
    $pool,
    $root,
    $app->settings,
    $app->clock,
    $queue
);

$results = [];
if (isset($options['queue'])) {
    // Process jobs enqueued by the web interface. Useful from cron when the
    // PHP-FPM worker that started the sync was restarted.
    $results = $service->processQueue();
    if ($results === []) {
        fwrite(STDOUT, "No queued registrar syncs.\n");
        exit(0);
    }
} elseif (isset($options['due'])) {
    $results = $service->syncDue();
    if ($results === []) {
        fwrite(STDOUT, "No registrar sync is due.\n");
        exit(0);
    }
} elseif (isset($options['provider']) && is_string($options['provider']) && $options['provider'] !== '') {
    $results[] = $service->sync($options['provider']);
} else {
    $results = $service->syncAll();
}

if ($results === []) {
    fwrite(STDOUT, "No registrar providers are configured.\n");
    exit(0);
}

$failed = false;
foreach ($results as $result) {
    if ($result->skipped) {
        fwrite(STDOUT, sprintf("%-12s skipped: %s\n", $result->provider, $result->error));
        continue;
    }
    if ($result->ok) {
        fwrite(STDOUT, sprintf(
            "%-12s ok: %d domains, %d without expiry, %d ms\n",
            $result->provider,
            $result->count,
            $result->missingExpiry,
            $result->durationMs
        ));
        continue;
    }
    $failed = true;
    fwrite(STDERR, sprintf("%-12s failed: %s\n", $result->provider, $result->error));
}

exit($failed ? 1 : 0);
