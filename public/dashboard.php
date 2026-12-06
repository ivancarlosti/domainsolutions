<?php

declare(strict_types=1);

require __DIR__ . '/auth.php';

use DomainSolutions\Alert\MailerFactory;
use DomainSolutions\Security\Security;
use DomainSolutions\ServiceFactory;

$factory = new ServiceFactory($app);
$silentHours = $app->settings->int('alert_ddns_silent_hours', ALERT_DDNS_SILENT_HOURS);
$ddnsCounts = $factory->ddnsRepository()->counts($silentHours);
$domainCounts = $factory->registrars()->counts();
$alertCount = $factory->alertRepository()->activeCount();
$recentLogs = $factory->ddnsRepository()->recentLogs(8);
$registrarMeta = $factory->registrarPool()->metadata();
$configuredRegistrars = array_filter($registrarMeta, static fn (array $m): bool => $m['configured']);

try {
    $hasAws = $factory->credentials()->hasCredentials();
} catch (\Throwable) {
    $hasAws = false;
}

$scheme = Security::isHttps() ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'example.com';
$curlCommand = $scheme . '://[FQDN]:[PASSWORD]@' . $host . '/update.php?hostname=[FQDN]&myip=[IP]';

$view->head($view->t('dashboard.title'), 'app-page');
$view->nav('dashboard', $user);
?>
<main class="container">
<?php
$view->pageHeader(
    $view->t('dashboard.welcome', ['name' => $user['username']]),
    $view->t('dashboard.subtitle'),
    '<a class="btn btn-primary" href="manage_ddns.php">' . $view->e($view->t('ddns.add')) . '</a>'
);
$view->flashes();

if (APP_SECRET === ''): ?><?php $view->alert('warning', $view->t('dashboard.warning_secret')); ?><?php endif;
if (!$hasAws): ?><?php $view->alert('warning', $view->t('dashboard.warning_aws')); ?><?php endif;
if ($configuredRegistrars === []): ?><?php $view->alert('info', $view->t('dashboard.warning_registrars')); ?><?php endif;
if ($app->settings->bool('alerts_enabled', ALERTS_ENABLED) && !MailerFactory::isConfigured($app->settings)): ?><?php $view->alert('warning', $view->t('dashboard.warning_smtp')); ?><?php endif;
if (SETUP_TOKEN === ''): ?><?php $view->alert('info', $view->t('dashboard.warning_setup_token')); ?><?php endif;
?>

<div class="stats-grid">
    <a class="stat-card" href="registrars.php">
        <span class="stat-label"><?= $view->e($view->t('dashboard.domains')) ?></span>
        <strong class="stat-value"><?= $view->e($view->translator()->formatNumber($domainCounts['total'])) ?></strong>
        <span class="stat-hint"><?= $view->e($view->t('dashboard.domains_hint')) ?></span>
    </a>
    <a class="stat-card tone-warning" href="registrars.php?days=30">
        <span class="stat-label"><?= $view->e($view->t('dashboard.expiring')) ?></span>
        <strong class="stat-value"><?= $view->e($view->translator()->formatNumber($domainCounts['expiring'])) ?></strong>
        <span class="stat-hint"><?= $view->e($view->t('dashboard.expiring_hint')) ?></span>
    </a>
    <a class="stat-card" href="manage_ddns.php">
        <span class="stat-label"><?= $view->e($view->t('dashboard.active_ddns')) ?></span>
        <strong class="stat-value"><?= $view->e($view->translator()->formatNumber($ddnsCounts['active'])) ?></strong>
        <span class="stat-hint"><?= $view->e($view->t('dashboard.active_ddns_hint')) ?></span>
    </a>
    <a class="stat-card tone-danger" href="manage_ddns.php?filter=silent">
        <span class="stat-label"><?= $view->e($view->t('dashboard.silent')) ?></span>
        <strong class="stat-value"><?= $view->e($view->translator()->formatNumber($ddnsCounts['silent'])) ?></strong>
        <span class="stat-hint"><?= $view->e($view->t('dashboard.silent_hint', ['hours' => $silentHours])) ?></span>
    </a>
    <a class="stat-card tone-warning" href="alerts.php">
        <span class="stat-label"><?= $view->e($view->t('dashboard.active_alerts')) ?></span>
        <strong class="stat-value"><?= $view->e($view->translator()->formatNumber($alertCount)) ?></strong>
        <span class="stat-hint"><?= $view->e($view->t('dashboard.active_alerts_hint')) ?></span>
    </a>
</div>

<div class="dashboard-grid">
    <section class="card">
        <div class="card-header">
            <h2><?= $view->e($view->t('dashboard.registrars')) ?></h2>
            <a href="registrars.php" class="btn btn-ghost btn-sm"><?= $view->e($view->t('common.view_all')) ?></a>
        </div>
        <div class="provider-list">
            <?php foreach ($registrarMeta as $meta): ?>
                <?php $state = $factory->registrars()->syncState($meta['id'], $meta['account']); ?>
                <div class="provider-row">
                    <div>
                        <strong><?= $view->e($view->providerName($meta['id'])) ?></strong>
                        <?php if ($meta['beta']): ?> <?= $view->badge($view->t('registrars.beta'), 'warning') ?><?php endif; ?>
                        <?php if (!empty($meta['manual'])): ?> <?= $view->badge($view->t('registrars.manual'), 'info') ?><?php endif; ?>
                        <div class="muted small">
                            <?= $meta['configured'] ? $view->e($view->t('registrars.configured')) : $view->e($view->t('registrars.not_configured')) ?>
                        </div>
                    </div>
                    <div class="text-end">
                        <?php if ($state !== null && $state['last_success_at'] !== null): ?>
                            <span class="muted small"><?= $view->e($view->formatDate($state['last_success_at'], false)) ?></span>
                        <?php elseif ($state !== null && $state['last_error']): ?>
                            <span class="badge badge-danger"><?= $view->e($view->t('registrars.last_error')) ?></span>
                        <?php else: ?>
                            <span class="muted small"><?= $view->e($view->t('registrars.never_synced')) ?></span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="card">
        <div class="card-header"><h2><?= $view->e($view->t('dashboard.curl_title')) ?></h2></div>
        <p class="muted"><?= $view->e($view->t('dashboard.curl_help')) ?></p>
        <pre class="code-block" id="ddns-command"><?= $view->e($curlCommand) ?></pre>
        <button type="button" class="btn btn-sm" data-copy-target="ddns-command"><?= $view->e($view->t('common.copy')) ?></button>
        <p class="muted small"><?= $view->e($view->t('dashboard.curl_note')) ?></p>
    </section>
</div>

<section class="card">
    <div class="card-header">
        <h2><?= $view->e($view->t('dashboard.recent_logs')) ?></h2>
        <a href="view_logs.php" class="btn btn-ghost btn-sm"><?= $view->e($view->t('common.view_all')) ?></a>
    </div>
    <?php if ($recentLogs === []): ?>
        <?php $view->emptyState($view->t('logs.empty')); ?>
    <?php else: ?>
        <div class="table-responsive">
            <table>
                <thead><tr><th><?= $view->e($view->t('logs.fqdn')) ?></th><th><?= $view->e($view->t('logs.action')) ?></th><th><?= $view->e($view->t('logs.ip')) ?></th><th><?= $view->e($view->t('logs.timestamp')) ?></th></tr></thead>
                <tbody>
                <?php foreach ($recentLogs as $log): ?>
                    <tr>
                        <td><?= $view->e($log['ddns_fqdn'] ?? '—') ?></td>
                        <td><?= $view->badge((string) $log['action'], $log['action'] === 'error' ? 'danger' : 'neutral') ?></td>
                        <td class="mono"><?= $view->e($log['ip_address'] ?? '—') ?></td>
                        <td><?= $view->e($view->formatDate($log['timestamp'] ?? null)) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
</main>

<?php $view->footer(); ?>
