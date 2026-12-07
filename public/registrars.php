<?php

declare(strict_types=1);

require __DIR__ . '/auth.php';

use DomainSolutions\Auth\Session;
use DomainSolutions\Registrar\DomainStatus;
use DomainSolutions\Registrar\NicBrRegistrar;
use DomainSolutions\ServiceFactory;

$factory = new ServiceFactory($app);
$repository = $factory->registrars();
$pool = $factory->registrarPool();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Session::requireCsrf($_POST['csrf'] ?? null);
    if (isset($_POST['sync_all']) || isset($_POST['sync_provider']) || isset($_POST['add_manual'])) {
        // RDAP verification is intentionally throttled to one domain every two
        // seconds, so these actions can legitimately outlive PHP's 30s default.
        @set_time_limit(0);
        ignore_user_abort(true);
    }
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

    if (isset($_POST['add_manual'])) {
        $rawDomains = $_POST['manual_domains'] ?? $_POST['manual_domain'] ?? '';
        $rawDomains = is_string($rawDomains) ? $rawDomains : '';
        $rawHandle = $_POST['manual_handle'] ?? '';
        $rawHandle = is_string($rawHandle) ? $rawHandle : '';

        $domains = NicBrRegistrar::parseDomainList($rawDomains);
        $valid = array_values(array_filter(
            $domains,
            static fn (string $domain): bool => NicBrRegistrar::isValidDomain($domain)
        ));
        $invalid = array_values(array_diff($domains, $valid));
        $handle = NicBrRegistrar::normalizeHandle($rawHandle);

        if ($domains === []) {
            Session::flash('error', $view->t('registrars.manual_none'));
        } elseif (!NicBrRegistrar::isValidHandle($handle)) {
            Session::flash('error', $view->t('registrars.manual_invalid_handle'));
        } else {
            if ($invalid !== []) {
                Session::flash('error', $view->t('registrars.manual_invalid_domain'));
            }

            if ($valid !== []) {
                $existing = [];
                foreach ($valid as $domain) {
                    $existing[$domain] = $repository->findByProviderDomain(
                        NicBrRegistrar::PROVIDER,
                        NicBrRegistrar::ACCOUNT,
                        $domain
                    ) !== null;
                    $repository->addManual(NicBrRegistrar::PROVIDER, NicBrRegistrar::ACCOUNT, $domain, $handle);
                }

                // Verify only the newly submitted domains. Each result is stored
                // immediately, so a later error cannot leave earlier domains red.
                foreach ($factory->nicBr()->verifyMany($valid, $handle) as $domain => $result) {
                    if ($result['status'] === 'owned') {
                        Session::flash('success', $view->t('registrars.manual_verified', ['domain' => $domain]));
                    } elseif ($result['status'] === 'missing') {
                        Session::flash('warning', $view->t('registrars.manual_unverified', ['domain' => $domain]));
                    } else {
                        // A new entry that could not be checked is removed again:
                        // "No longer owned" must mean an actual RDAP mismatch,
                        // never a transient rate limit or network failure.
                        if (!$existing[$domain]) {
                            $row = $repository->findByProviderDomain(
                                NicBrRegistrar::PROVIDER,
                                NicBrRegistrar::ACCOUNT,
                                $domain
                            );
                            if ($row !== null) {
                                $repository->deleteMissing((int) $row['id']);
                            }
                        }
                        Session::flash('error', $view->t('registrars.manual_lookup_failed', [
                            'domain' => $domain,
                            'error' => $result['error'] ?? '',
                        ]));
                    }
                }
            }
        }
        header('Location: registrars.php?add=1', true, 303);
        exit;
    }

    if (isset($_POST['delete_missing'])) {
        $id = (int) ($_POST['domain_id'] ?? 0);
        if ($repository->deleteMissing($id)) {
            Session::flash('success', $view->t('registrars.delete_ok'));
        } else {
            Session::flash('error', $view->t('registrars.delete_denied'));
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
$pageNumber = max(1, (int) ($_GET['page'] ?? 1));
$data = $repository->paginate($filters, $pageNumber, 50, true);
$pages = max(1, (int) ceil($data['total'] / 50));
$counts = $repository->counts();
$meta = $pool->metadata();
$hasConfigured = array_filter($meta, static fn (array $m): bool => $m['configured']) !== [];
$statuses = DomainStatus::cases();
$now = $app->clock->now();
$manualOpen = isset($_GET['add']);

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
    <div class="stat-card tone-danger"><span class="stat-label"><?= $view->e($view->t('registrars.missing')) ?></span><strong class="stat-value"><?= $view->e($view->translator()->formatNumber($counts['missing'])) ?></strong></div>
    <div class="stat-card"><span class="stat-label"><?= $view->e($view->t('registrars.providers')) ?></span><strong class="stat-value"><?= $view->e($view->translator()->formatNumber($counts['providers'])) ?></strong></div>
</div>

<section class="provider-grid">
    <?php foreach ($meta as $provider): ?>
        <?php
        $state = $repository->syncState($provider['id'], $provider['account']);
        $isManual = !empty($provider['manual']);
        ?>
        <article class="card provider-card <?= $provider['configured'] ? '' : 'is-muted' ?>">
            <div class="card-header">
                <h2><?= $view->e($view->providerName($provider['id'])) ?><?php if ($provider['beta']): ?> <?= $view->badge($view->t('registrars.beta'), 'warning') ?><?php endif; ?></h2>
                <?php if ($isManual): ?>
                    <?= $view->badge($view->t('registrars.manual'), 'info') ?>
                <?php else: ?>
                    <?= $provider['configured'] ? $view->badge($view->t('registrars.configured'), 'success') : $view->badge($view->t('registrars.not_configured'), 'neutral') ?>
                <?php endif; ?>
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
            <div class="provider-actions">
                <?php if ($provider['configured']): ?>
                    <form method="post" action="registrars.php" class="inline-form">
                        <?= $view->csrfField() ?>
                        <input type="hidden" name="provider" value="<?= $view->e($provider['id']) ?>">
                        <button type="submit" name="sync_provider" value="1" class="btn btn-sm"><?= $view->e($view->t($isManual ? 'registrars.verify' : 'registrars.sync')) ?></button>
                    </form>
                <?php endif; ?>
                <?php if ($isManual): ?>
                    <button type="button" class="btn btn-sm" data-toggle-panel="manual-domains" aria-controls="manual-domains" aria-expanded="<?= $manualOpen ? 'true' : 'false' ?>">
                        <?= $view->e($view->t('registrars.manual_add')) ?>
                    </button>
                <?php endif; ?>
            </div>
        </article>
    <?php endforeach; ?>
</section>

<section class="card" id="manual-domains" <?= $manualOpen ? '' : 'hidden' ?>>
    <div class="card-header"><h2><?= $view->e($view->t('registrars.manual_add')) ?></h2></div>
    <p class="muted small"><?= $view->e($view->t('registrars.manual_add_help')) ?></p>
    <form method="post" action="registrars.php" class="grid-form">
        <?= $view->csrfField() ?>
        <div>
            <label for="manual_domains"><?= $view->e($view->t('common.domain')) ?></label>
            <textarea id="manual_domains" name="manual_domains" required rows="4" maxlength="4000" placeholder="exemplo.com.br&#10;meusite.com.br" autocomplete="off" spellcheck="false"></textarea>
            <p class="field-hint"><?= $view->e($view->t('registrars.manual_domains_help')) ?></p>
        </div>
        <div>
            <label for="manual_handle"><?= $view->e($view->t('registrars.manual_handle')) ?></label>
            <input id="manual_handle" name="manual_handle" required maxlength="191" placeholder="12.ABC.345/01DE-35" autocomplete="off" spellcheck="false">
            <p class="field-hint"><?= $view->e($view->t('registrars.manual_handle_help')) ?></p>
        </div>
        <div class="form-actions">
            <button type="submit" name="add_manual" value="1" class="btn btn-primary"><?= $view->e($view->t('registrars.manual_submit')) ?></button>
        </div>
    </form>
</section>


<section class="card">
    <div class="card-header">
        <h2><?= $view->e($view->t('registrars.pool')) ?> <span class="muted">(<?= $view->e($view->translator()->formatNumber($data['total'])) ?>)</span></h2>
    </div>
    <form method="get" action="registrars.php" class="filter-bar" data-live-filter>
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
        <input type="search" name="search" value="<?= $view->e($filters['search']) ?>" placeholder="<?= $view->e($view->t('common.search')) ?>" aria-label="<?= $view->e($view->t('common.search')) ?>" autocomplete="off">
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
                        <th><span class="sr-only"><?= $view->e($view->t('registrars.actions')) ?></span></th>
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
                    $isPresent = (int) ($domain['is_present'] ?? 1) === 1;
                    $isManual = (string) ($domain['provider'] ?? '') === NicBrRegistrar::PROVIDER;
                    ?>
                    <tr class="<?= $isPresent ? '' : 'row-danger' ?>">
                        <td><?= $view->e($view->providerName((string) $domain['provider'])) ?></td>
                        <td>
                            <strong class="mono"><?= $view->e($domain['domain']) ?></strong>
                            <?php if ($isManual && !empty($domain['expected_handle'])): ?><div class="muted small"><?= $view->e($view->t('registrars.manual_expected', ['handle' => (string) $domain['expected_handle']])) ?></div><?php endif; ?>
                            <?php if (!empty($domain['provider_status'])): ?><div class="muted small" title="<?= $view->e($domain['registry_statuses'] ?? '') ?>"><?= $view->e(mb_substr((string) $domain['provider_status'], 0, 80)) ?></div><?php endif; ?>
                        </td>
                        <td><?= $isPresent ? $view->statusBadge((string) $domain['status']) : $view->badge($view->t('registrars.missing'), 'danger') ?></td>
                        <td><?= $expires !== null ? $view->e($view->formatDate($expires, false)) : '—' ?></td>
                        <td>
                            <?php if ($daysLeft === null): ?>—<?php elseif ($daysLeft < 0): ?><?= $view->badge($view->t('registrars.status_expired'), 'danger') ?><?php else: ?><span class="<?= $daysLeft <= 7 ? 'text-danger' : ($daysLeft <= 30 ? 'text-warning' : '') ?>"><?= $view->e((string) $daysLeft) ?></span><?php endif; ?>
                        </td>
                        <td><?= $domain['auto_renew'] === null ? '—' : $view->badge((int) $domain['auto_renew'] === 1 ? $view->t('common.yes') : $view->t('common.no'), (int) $domain['auto_renew'] === 1 ? 'success' : 'warning') ?></td>
                        <td><?= $domain['locked'] === null ? '—' : $view->badge((int) $domain['locked'] === 1 ? $view->t('common.yes') : $view->t('common.no'), (int) $domain['locked'] === 1 ? 'success' : 'neutral') ?></td>
                        <td class="small"><?= $nameservers === [] ? '—' : $view->e(implode(', ', array_slice($nameservers, 0, 2)) . (count($nameservers) > 2 ? ' +' . (count($nameservers) - 2) : '')) ?></td>
                        <td><?= $view->e($view->formatDate($domain['last_seen_at'] ?? null, false)) ?></td>
                        <td class="text-end">
                            <?php if (!$isPresent): ?>
                                <form method="post" action="registrars.php" class="inline-form">
                                    <?= $view->csrfField() ?>
                                    <input type="hidden" name="domain_id" value="<?= (int) ($domain['id'] ?? 0) ?>">
                                    <button type="submit" name="delete_missing" value="1" class="btn btn-sm btn-danger" title="<?= $view->e($view->t('registrars.delete')) ?>" aria-label="<?= $view->e($view->t('registrars.delete')) ?>">
                                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v5"/><path d="M14 11v5"/></svg>
                                    </button>
                                </form>
                            <?php else: ?>
                                <span class="muted">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php $view->pagination($pageNumber, $pages, $_GET); ?>
    <?php endif; ?>
</section>

<p class="muted small"><?= $view->e($view->t('registrars.env_help')) ?></p>
</main>
<?php $view->footer(); ?>

