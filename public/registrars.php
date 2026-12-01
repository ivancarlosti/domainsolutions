<?php

declare(strict_types=1);

require __DIR__ . '/auth.php';

use DomainSolutions\Auth\Session;
use DomainSolutions\Registrar\DomainStatus;
use DomainSolutions\Registrar\RegistrarPool;
use DomainSolutions\ServiceFactory;

$factory = new ServiceFactory($app);
$repository = $factory->registrars();
$pool = new RegistrarPool(null, $factory->credentials());

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Session::requireCsrf($_POST['csrf'] ?? null);
    $service = $factory->registrarSync();

    if (isset($_POST['sync_all'])) {
        $results = $service->syncAll();
        $ok = count(array_filter($results, static fn ($r): bool => $r->ok));
        $failed = count(array_filter($results, static fn ($r): bool => !$r->ok && !$r->skipped));
        $skipped = count(array_filter($results, static fn ($r): bool => $r->skipped));
        $type = $failed > 0 ? 'error' : ($ok > 0 ? 'success' : 'info');
        Session::flash($type, $view->t('registrars.sync_summary', ['ok' => $ok, 'failed' => $failed, 'skipped' => $skipped]));
        foreach ($results as $result) {
            if (!$result->ok && !$result->skipped) {
                Session::flash('error', $result->provider . ': ' . $result->error);
            }
        }
        header('Location: registrars.php', true, 303);
        exit;
    }

    if (isset($_POST['sync_provider'])) {
        $provider = (string) ($_POST['provider'] ?? '');
        $result = $service->sync($provider);
        if ($result->ok) {
            Session::flash('success', $result->provider . ': ' . $view->t('registrars.sync_ok', ['count' => $result->count]));
        } elseif (!$result->skipped) {
            Session::flash('error', $result->provider . ': ' . $result->error);
        } else {
            Session::flash('info', $result->provider . ': ' . $result->error);
        }
        header('Location: registrars.php', true, 303);
        exit;
    }
}

$filters = [
    'provider' => trim((string) ($_GET['provider'] ?? '')),
    'status' => trim((string) ($_GET['status'] ?? '')),
    'days' => max(0, (int) ($_GET['days'] ?? 0)),
    'search' => trim((string) ($_GET['search'] ?? '')),
];
$page = max(1, (int) ($_GET['page'] ?? 1));
$data = $repository->paginate($filters, $page, 50);
$pages = max(1, (int) ceil($data['total'] / 50));
$counts = $repository->counts();
$meta = $pool->metadata();
$hasConfigured = array_filter($meta, static fn (array $m): bool => $m['configured']) !== [];
$statuses = DomainStatus::cases();
$now = $app->clock->now();

$view->head($view->t('registrars.title'), 'app-page');
$view->nav('registrars', $user);
?>
<main class="container">
<?php
$view->pageHeader(
    $view->t('registrars.title'),
    $view->t('registrars.subtitle'),
    '<form method="post" action="registrars.php" class="inline-form">' . $view->csrfField()
    . '<button type="submit" name="sync_all" value="1" class="btn btn-primary">' . $view->e($view->t('registrars.sync_all')) . '</button></form>'
);
$view->flashes();
if (!$hasConfigured) {
    $view->alert('warning', $view->t('registrars.no_providers'));
}
?>

<div class="stats-grid stats-grid-four">
    <div class="stat-card"><span class="stat-label"><?= $view->e($view->t('registrars.domain_count')) ?></span><strong class="stat-value"><?= $view->e($view->translator()->formatNumber($counts['total'])) ?></strong></div>
    <div class="stat-card tone-warning"><span class="stat-label"><?= $view->e($view->t('registrars.expiring')) ?></span><strong class="stat-value"><?= $view->e($view->translator()->formatNumber($counts['expiring'])) ?></strong></div>
    <div class="stat-card tone-danger"><span class="stat-label"><?= $view->e($view->t('registrars.status_expired')) ?></span><strong class="stat-value"><?= $view->e($view->translator()->formatNumber($counts['expired'])) ?></strong></div>
    <div class="stat-card"><span class="stat-label"><?= $view->e($view->t('registrars.providers')) ?></span><strong class="stat-value"><?= $view->e($view->translator()->formatNumber($counts['providers'])) ?></strong></div>
</div>

<section class="provider-grid">
    <?php foreach ($meta as $provider): ?>
        <?php $state = $repository->syncState($provider['id'], $provider['account']); ?>
        <article class="card provider-card <?= $provider['configured'] ? '' : 'is-muted' ?>">
            <div class="card-header">
                <h2><?= $view->e($view->providerName($provider['id'])) ?><?php if ($provider['beta']): ?> <?= $view->badge($view->t('registrars.beta'), 'warning') ?><?php endif; ?></h2>
                <?= $provider['configured'] ? $view->badge($view->t('registrars.configured'), 'success') : $view->badge($view->t('registrars.not_configured'), 'neutral') ?>
            </div>
            <dl class="capability-list">
                <?php foreach (['expiry', 'auto_renew', 'lock', 'nameservers'] as $capability): ?>
                    <dt><?= $view->e($view->t('registrars.cap_' . $capability)) ?></dt>
                    <dd><?= $provider['capabilities']->supports($capability) ? '<span class="cap-yes">✓</span>' : '<span class="cap-no">—</span>' ?></dd>
                <?php endforeach; ?>
            </dl>
            <p class="muted small">
                <?= $view->e($view->t('registrars.last_sync')) ?>:
                <?= $state !== null && $state['last_success_at'] !== null ? $view->e($view->formatDate($state['last_success_at'])) : $view->e($view->t('registrars.never_synced')) ?>
            </p>
            <?php if ($state !== null && !empty($state['last_error'])): ?>
                <p class="error-text small"><?= $view->e(mb_substr((string) $state['last_error'], 0, 220)) ?></p>
            <?php endif; ?>
            <?php if ($provider['configured']): ?>
                <form method="post" action="registrars.php" class="inline-form">
                    <?= $view->csrfField() ?>
                    <input type="hidden" name="provider" value="<?= $view->e($provider['id']) ?>">
                    <button type="submit" name="sync_provider" value="1" class="btn btn-sm"><?= $view->e($view->t('registrars.sync')) ?></button>
                </form>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
</section>


<section class="card">
    <div class="card-header">
        <h2><?= $view->e($view->t('registrars.pool')) ?> <span class="muted">(<?= $view->e($view->translator()->formatNumber($data['total'])) ?>)</span></h2>
    </div>
    <form method="get" action="registrars.php" class="filter-bar">
        <select name="provider" aria-label="<?= $view->e($view->t('registrars.filter_provider')) ?>">
            <option value=""><?= $view->e($view->t('common.all_providers')) ?></option>
            <?php foreach ($meta as $provider): ?>
                <option value="<?= $view->e($provider['id']) ?>" <?= $filters['provider'] === $provider['id'] ? 'selected' : '' ?>><?= $view->e($view->providerName($provider['id'])) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="status" aria-label="<?= $view->e($view->t('registrars.filter_status')) ?>">
            <option value=""><?= $view->e($view->t('common.all_statuses')) ?></option>
            <?php foreach ($statuses as $status): ?>
                <option value="<?= $view->e($status->value) ?>" <?= $filters['status'] === $status->value ? 'selected' : '' ?>><?= $view->e($view->t($status->labelKey())) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="days" aria-label="<?= $view->e($view->t('registrars.expiring')) ?>">
            <option value="0"><?= $view->e($view->t('common.any_expiry')) ?></option>
            <?php foreach ([30, 60, 90] as $days): ?>
                <option value="<?= $days ?>" <?= $filters['days'] === $days ? 'selected' : '' ?>><?= $view->e($view->t('common.next_days', ['days' => $days])) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="search" name="search" value="<?= $view->e($filters['search']) ?>" placeholder="<?= $view->e($view->t('common.search')) ?>" aria-label="<?= $view->e($view->t('common.search')) ?>">
        <button type="submit" class="btn btn-sm"><?= $view->e($view->t('common.filter')) ?></button>
        <a class="btn btn-sm btn-ghost" href="registrars.php"><?= $view->e($view->t('common.reset')) ?></a>
    </form>

    <?php if ($data['rows'] === []): ?>
        <?php $view->emptyState($view->t('registrars.no_domains'), $view->t('registrars.no_domains_help')); ?>
    <?php else: ?>
        <div class="table-responsive">
            <table id="registrar-table">
                <thead>
                    <tr>
                        <th class="sortable" data-type="string"><?= $view->e($view->t('common.provider')) ?></th>
                        <th class="sortable" data-type="string"><?= $view->e($view->t('common.domain')) ?></th>
                        <th><?= $view->e($view->t('common.status')) ?></th>
                        <th class="sortable" data-type="string"><?= $view->e($view->t('registrars.expires')) ?></th>
                        <th class="sortable" data-type="number"><?= $view->e($view->t('registrars.days_left')) ?></th>
                        <th><?= $view->e($view->t('registrars.auto_renew')) ?></th>
                        <th><?= $view->e($view->t('registrars.locked')) ?></th>
                        <th><?= $view->e($view->t('registrars.nameservers')) ?></th>
                        <th class="sortable" data-type="string"><?= $view->e($view->t('registrars.last_seen')) ?></th>
                    </tr>
                </thead>
                <tbody>

                <?php foreach ($data['rows'] as $domain): ?>
                    <?php
                    $expires = null;
                    if (!empty($domain['expires_at'])) {
                        try {
                            $expires = new DateTimeImmutable((string) $domain['expires_at'], new DateTimeZone('UTC'));
                        } catch (Throwable) {
                            $expires = null;
                        }
                    }
                    $daysLeft = $expires !== null ? (int) floor(($expires->getTimestamp() - $now->getTimestamp()) / 86400) : null;
                    $nameservers = !empty($domain['nameservers']) ? array_filter(explode(',', (string) $domain['nameservers'])) : [];
                    ?>
                    <tr>
                        <td><?= $view->e($view->providerName((string) $domain['provider'])) ?></td>
                        <td>
                            <strong class="mono"><?= $view->e($domain['domain']) ?></strong>
                            <?php if (!empty($domain['provider_status'])): ?><div class="muted small" title="<?= $view->e($domain['registry_statuses'] ?? '') ?>"><?= $view->e(mb_substr((string) $domain['provider_status'], 0, 80)) ?></div><?php endif; ?>
                        </td>
                        <td><?= $view->statusBadge((string) $domain['status']) ?></td>
                        <td><?= $expires !== null ? $view->e($view->formatDate($expires, false)) : '—' ?></td>
                        <td>
                            <?php if ($daysLeft === null): ?>—<?php elseif ($daysLeft < 0): ?><?= $view->badge($view->t('registrars.status_expired'), 'danger') ?><?php else: ?><span class="<?= $daysLeft <= 7 ? 'text-danger' : ($daysLeft <= 30 ? 'text-warning' : '') ?>"><?= $view->e((string) $daysLeft) ?></span><?php endif; ?>
                        </td>
                        <td><?= $domain['auto_renew'] === null ? '—' : $view->badge((int) $domain['auto_renew'] === 1 ? $view->t('common.yes') : $view->t('common.no'), (int) $domain['auto_renew'] === 1 ? 'success' : 'warning') ?></td>
                        <td><?= $domain['locked'] === null ? '—' : $view->badge((int) $domain['locked'] === 1 ? $view->t('common.yes') : $view->t('common.no'), (int) $domain['locked'] === 1 ? 'success' : 'neutral') ?></td>
                        <td class="small"><?= $nameservers === [] ? '—' : $view->e(implode(', ', array_slice($nameservers, 0, 2)) . (count($nameservers) > 2 ? ' +' . (count($nameservers) - 2) : '')) ?></td>
                        <td><?= $view->e($view->formatDate($domain['last_seen_at'] ?? null, false)) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php $view->pagination($page, $pages, $_GET); ?>
    <?php endif; ?>
</section>

<p class="muted small"><?= $view->e($view->t('registrars.env_help')) ?></p>
</main>
<?php $view->footer(); ?>

