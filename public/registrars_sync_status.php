<?php

declare(strict_types=1);

require __DIR__ . '/auth.php';

use DomainSolutions\ServiceFactory;

$factory = new ServiceFactory($app);
$repository = $factory->registrars();
$pool = $factory->registrarPool();
$queue = $factory->registrarSyncQueue();

$queue->recoverStale();

$active = $queue->activeJobs();
$recent = $active === [] ? $queue->finishedSince(600) : [];
$banner = $view->registrarSyncBanner($active, $recent);
$jobs = $queue->latestByProvider();

$providers = [];
foreach ($pool->metadata() as $provider) {
    $id = (string) $provider['id'];
    $job = $jobs[$id] ?? null;
    $state = $repository->syncState($id, (string) $provider['account']);
    $error = $state !== null && !empty($state['last_error'])
        ? mb_substr((string) $state['last_error'], 0, 220)
        : '';

    $providers[$id] = [
        'state' => is_array($job) ? (string) ($job['status'] ?? '') : '',
        'label' => $view->registrarJobLabel($job),
        'tone' => $view->registrarJobTone($job),
        'last_sync' => $state !== null && $state['last_success_at'] !== null
            ? $view->formatDate($state['last_success_at'])
            : $view->t('registrars.never_synced'),
        'error' => $error,
    ];
}

$counts = $repository->counts();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode([
    'ok' => true,
    'active' => $active !== [],
    'banner' => $banner,
    'providers' => $providers,
    'counts' => $counts,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
