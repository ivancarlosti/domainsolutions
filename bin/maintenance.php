<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$options = getopt('', ['days::']);
$days = isset($options['days']) && is_numeric($options['days']) ? max(1, (int) $options['days']) : LOG_RETENTION_DAYS;
$now = $app->clock->now();

$logCutoff = $now->modify('-' . $days . ' days')->format('Y-m-d H:i:s');
$failureCutoff = $now->modify('-7 days')->format('Y-m-d H:i:s');
$alertLogCutoff = $now->modify('-365 days')->format('Y-m-d H:i:s');
$resolvedCutoff = $now->modify('-180 days')->format('Y-m-d H:i:s');
$absentCutoff = $now->modify('-365 days')->format('Y-m-d H:i:s');

$deletedLogs = $db->affected('DELETE FROM ddns_logs WHERE timestamp < ?', [$logCutoff]);
$deletedFailures = $db->affected('DELETE FROM ddns_auth_failures WHERE created_at < ?', [$failureCutoff]);
$deletedAlertLogs = $db->affected('DELETE FROM alert_log WHERE sent_at < ?', [$alertLogCutoff]);
$deletedAlerts = $db->affected('DELETE FROM alert_state WHERE resolved_at IS NOT NULL AND resolved_at < ?', [$resolvedCutoff]);
$deletedDomains = $db->affected('DELETE FROM registrar_domains WHERE is_present = 0 AND last_seen_at < ?', [$absentCutoff]);
$syncJobCutoff = $now->modify('-90 days')->format('Y-m-d H:i:s');
$deletedSyncJobs = $db->affected(
    'DELETE FROM registrar_sync_jobs WHERE finished_at IS NOT NULL AND finished_at < ?',
    [$syncJobCutoff]
);
$apiLogDays = $app->settings->int('api_log_retention_days', 30);
$apiLogCutoff = $now->modify('-' . max(1, $apiLogDays) . ' days')->format('Y-m-d H:i:s');
$deletedApiLogs = $db->affected('DELETE FROM api_request_log WHERE created_at < ?', [$apiLogCutoff]);

fwrite(STDOUT, sprintf(
    "Maintenance complete: %d DDNS logs, %d auth failures, %d alert logs, %d alert states, %d absent domains, %d API requests, %d sync jobs removed.\n",
    $deletedLogs,
    $deletedFailures,
    $deletedAlertLogs,
    $deletedAlerts,
    $deletedDomains,
    $deletedApiLogs,
    $deletedSyncJobs
));
