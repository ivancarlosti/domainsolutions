<?php

declare(strict_types=1);

require __DIR__ . '/auth.php';

use DomainSolutions\Auth\Session;
use DomainSolutions\Registrar\DomainStatus;
use DomainSolutions\Registrar\NicBrRegistrar;
use DomainSolutions\ServiceFactory;
use DomainSolutions\Support\Background;

$factory = new ServiceFactory($app);
$repository = $factory->registrars();
$pool = $factory->registrarPool();
$queue = $factory->registrarSyncQueue();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Session::requireCsrf($_POST['csrf'] ?? null);

    if (isset($_POST['sync_all']) || isset($_POST['sync_provider'])) {
        $wanted = isset($_POST['sync_all'])
            ? array_keys($pool->configured())
            : [(string) ($_POST['provider'] ?? '')];

        $queued = 0;
        $busy = 0;
        foreach ($wanted as $provider) {
            $registrar = $pool->get($provider);
            if ($registrar === null || !$registrar->configured()) {
                continue;
            }

            $jobId = $queue->enqueue($provider, $registrar->account(), $user['username'] ?? null);
            if ($jobId === null) {
                $busy++;
            } else {
                $queued++;
            }
        }

        if ($queued > 0) {
            Session::flash('info', $view->t('registrars.sync_started', ['count' => $queued]));
        } elseif ($busy > 0) {
            Session::flash('info', $view->t('registrars.sync_already_running'));
        } else {
            Session::flash('warning', $view->t('registrars.sync_nothing'));
        }

        header('Location: registrars.php', true, 303);

        if ($queued > 0) {
            // Finish the redirect first; the sync keeps running in this worker.
            Background::afterResponse(static function () use ($factory): void {
                $factory->registrarSync()->processQueue();
            });
        }
        exit;
    }

    if (isset($_POST['add_manual'])) {
        // RDAP verification is intentionally throttled (five seconds by default),
        // so this action can legitimately outlive PHP's 30s default.
        @set_time_limit(0);
        ignore_user_abort(true);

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
[$sort, $dir] = $repository->normalizeSort(
    (string) ($_GET['sort'] ?? ''),
    (string) ($_GET['dir'] ?? 'asc')
);
$perPage = 50;
$data = $repository->paginate($filters, 1, $perPage, true, $sort, $dir);
$hasMore = count($data['rows']) < $data['total'];
$counts = $repository->counts();
$meta = $pool->metadata();
$hasConfigured = array_filter($meta, static fn (array $m): bool => $m['configured']) !== [];
$statuses = DomainStatus::cases();
$now = $app->clock->now();
$manualOpen = isset($_GET['add']);
$isDefaultFilter = $filters['provider'] === ''
    && $filters['status'] === ''
    && $filters['days'] === 0
    && $filters['search'] === '';

$queue->recoverStale();
$syncJobs = $queue->latestByProvider();
$activeJobs = $queue->activeJobs();
$syncBanner = $activeJobs !== [] ? $view->registrarSyncBanner($activeJobs, []) : null;

$view->head($view->t('registrars.title'), 'app-page');
$view->nav('registrars', $user);
?>
<main class="container">
<?php
$view->pageHeader(
    $view->t('registrars.title'),
    $view->t('registrars.subtitle'),
    '<form method="post" action="registrars.php" class="inline-form" data-sync-form>' . $view->csrfField()
    . '<button type="submit" name="sync_all" value="1" class="btn btn-primary">' . $view->e($view->t('registrars.sync_all')) . '</button></form>'
);
$view->flashes();
if (!$hasConfigured) {
    $view->alert('warning', $view->t('registrars.no_providers'));
}
?>

<div id="registrar-sync-status" data-sync-status data-endpoint="registrars_sync_status.php" data-active="<?= $activeJobs !== [] ? '1' : '0' ?>">
    <div class="alert alert-<?= $view->e($syncBanner['tone'] ?? 'info') ?>" id="registrar-sync-banner" role="status" <?= $syncBanner === null ? 'hidden' : '' ?>><?= $view->e($syncBanner['text'] ?? '') ?></div>
</div>

<div class="stats-grid stats-grid-four">
    <div class="stat-card"><span class="stat-label"><?= $view->e($view->t('registrars.domain_count')) ?></span><strong class="stat-value" data-count="total"><?= $view->e($view->translator()->formatNumber($counts['total'])) ?></strong></div>
    <div class="stat-card tone-warning"><span class="stat-label"><?= $view->e($view->t('registrars.expiring')) ?></span><strong class="stat-value" data-count="expiring"><?= $view->e($view->translator()->formatNumber($counts['expiring'])) ?></strong></div>
    <div class="stat-card tone-danger"><span class="stat-label"><?= $view->e($view->t('registrars.status_expired')) ?></span><strong class="stat-value" data-count="expired"><?= $view->e($view->translator()->formatNumber($counts['expired'])) ?></strong></div>
    <div class="stat-card tone-danger"><span class="stat-label"><?= $view->e($view->t('registrars.missing')) ?></span><strong class="stat-value" data-count="missing"><?= $view->e($view->translator()->formatNumber($counts['missing'])) ?></strong></div>
    <div class="stat-card"><span class="stat-label"><?= $view->e($view->t('registrars.providers')) ?></span><strong class="stat-value" data-count="providers"><?= $view->e($view->translator()->formatNumber($counts['providers'])) ?></strong></div>
</div>

<section class="provider-grid">
    <?php foreach ($meta as $provider): ?>
        <?php
        $state = $repository->syncState($provider['id'], $provider['account']);
        $isManual = !empty($provider['manual']);
        $job = $syncJobs[$provider['id']] ?? null;
        $lastError = $state !== null && !empty($state['last_error']) ? mb_substr((string) $state['last_error'], 0, 220) : '';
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
                <span data-last-sync-value="<?= $view->e($provider['id']) ?>"><?= $state !== null && $state['last_success_at'] !== null ? $view->e($view->formatDate($state['last_success_at'])) : $view->e($view->t('registrars.never_synced')) ?></span>
            </p>
            <p class="provider-sync" data-sync-provider="<?= $view->e($provider['id']) ?>" data-sync-state="<?= $view->e((string) ($job['status'] ?? '')) ?>" <?= $job === null ? 'hidden' : '' ?>>
                <span class="sync-spinner" aria-hidden="true"></span>
                <span data-sync-label><?= $view->e($view->registrarJobLabel($job)) ?></span>
            </p>
            <p class="error-text small" data-sync-error="<?= $view->e($provider['id']) ?>" <?= $lastError === '' ? 'hidden' : '' ?>><?= $view->e($lastError) ?></p>
            <div class="provider-actions">
                <?php if ($provider['configured']): ?>
                    <form method="post" action="registrars.php" class="inline-form" data-sync-form>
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
        <h2><?= $view->e($view->t('registrars.pool')) ?> <span class="muted">(<span data-registrar-total><?= $view->e($view->translator()->formatNumber($data['total'])) ?></span>)</span></h2>
    </div>
    <form method="get" action="registrars.php" class="filter-bar" data-live-filter data-registrar-filters>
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
        <a class="btn btn-sm btn-ghost" href="registrars.php" data-registrar-reset><?= $view->e($view->t('common.reset')) ?></a>
    </form>

    <div class="table-responsive" id="registrar-table-wrap" <?= $data['rows'] === [] ? 'hidden' : '' ?>>
        <?php
        $sortHeader = function (string $key, string $label, string $type = 'string') use ($sort, $dir, $view): void {
            $active = $sort === $key;
            echo '<th class="sortable' . ($active ? ' ' . $view->e($dir) : '') . '"'
                . ' data-sort="' . $view->e($key) . '"'
                . ' data-type="' . $view->e($type) . '"'
                . ' aria-sort="' . ($active ? ($dir === 'asc' ? 'ascending' : 'descending') : 'none') . '"'
                . ' tabindex="0" role="button">'
                . $view->e($label) . '</th>';
        };
        ?>
        <table id="registrar-table"
               data-registrar-table
               data-endpoint="registrars_rows.php"
               data-per-page="<?= $perPage ?>"
               data-sort="<?= $view->e($sort) ?>"
               data-dir="<?= $view->e($dir) ?>"
               data-has-more="<?= $hasMore ? '1' : '0' ?>"
               data-total="<?= (int) $data['total'] ?>"
               data-label-loading="<?= $view->e($view->t('registrars.loading')) ?>"
               data-label-all="<?= $view->e($view->t('registrars.all_loaded')) ?>"
               data-label-error="<?= $view->e($view->t('registrars.load_failed')) ?>"
               data-label-retry="<?= $view->e($view->t('common.retry')) ?>"
               data-label-empty="<?= $view->e($view->t('registrars.empty_filtered')) ?>"
               data-label-default="<?= $view->e($view->t('registrars.no_domains')) ?>">
            <thead>
                <tr>
                    <?php
                    $sortHeader('provider', $view->t('common.provider'));
                    $sortHeader('domain', $view->t('common.domain'));
                    ?>
                    <th><?= $view->e($view->t('common.status')) ?></th>
                    <?php
                    $sortHeader('expires', $view->t('registrars.expires'));
                    $sortHeader('days_left', $view->t('registrars.days_left'), 'number');
                    $sortHeader('auto_renew', $view->t('registrars.auto_renew'), 'number');
                    $sortHeader('locked', $view->t('registrars.locked'), 'number');
                    $sortHeader('nameservers', $view->t('registrars.nameservers'));
                    $sortHeader('last_seen', $view->t('registrars.last_seen'));
                    ?>
                    <th><span class="sr-only"><?= $view->e($view->t('registrars.actions')) ?></span></th>
                </tr>
            </thead>
            <tbody id="registrar-tbody" data-registrar-body>
                <?php if ($data['rows'] !== []): ?>
                    <?php $rows = $data['rows']; require $app->root . '/src/View/partials/registrar-rows.php'; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="empty-state" id="registrar-empty" <?= $data['rows'] !== [] ? 'hidden' : '' ?>>
        <div class="empty-icon" aria-hidden="true">◇</div>
        <h2 data-empty-title><?= $view->e($data['total'] === 0 && $isDefaultFilter ? $view->t('registrars.no_domains') : $view->t('registrars.empty_filtered')) ?></h2>
        <p class="muted" data-empty-help><?= $view->e($data['total'] === 0 && $isDefaultFilter ? $view->t('registrars.no_domains_help') : '') ?></p>
    </div>

    <div class="table-status" data-registrar-status>
        <span class="sync-spinner" aria-hidden="true" data-registrar-spinner hidden></span>
        <span data-registrar-status-text></span>
        <button type="button" class="btn btn-sm" data-registrar-retry hidden><?= $view->e($view->t('common.retry')) ?></button>
    </div>
    <div id="registrar-sentinel" aria-hidden="true"></div>
</section>

<div id="toast-region" class="toast-region" aria-live="polite" aria-atomic="false"></div>

<p class="muted small"><?= $view->e($view->t('registrars.env_help')) ?></p>
</main>
<?php $view->footer(); ?>
