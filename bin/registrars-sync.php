<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use DomainSolutions\Registrar\RegistrarSyncService;
use DomainSolutions\ServiceFactory;

$options = getopt('', ['provider::', 'due', 'queue']);
$factory = new ServiceFactory($app);
$repository = $factory->registrars();
$pool = $factory->registrarPool();
$queue = $factory->registrarSyncQueue();
$service = new RegistrarSyncService(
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
