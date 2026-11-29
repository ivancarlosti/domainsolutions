<?php

declare(strict_types=1);

require __DIR__ . '/auth.php';

use DomainSolutions\Auth\Session;
use DomainSolutions\Ddns\ApprovedFqdn;
use DomainSolutions\Security\Security;
use DomainSolutions\ServiceFactory;

$factory = new ServiceFactory($app);
$entries = $factory->ddnsRepository();
$service = $factory->ddns();
$clientIp = Security::clientIp();
$silentHours = $app->settings->int('alert_ddns_silent_hours', ALERT_DDNS_SILENT_HOURS);
$silentBefore = $app->clock->now()->modify('-' . $silentHours . ' hours')->format('Y-m-d H:i:s');
$approved = '';
$hasAws = false;

try {
    $credentials = $factory->credentials()->get();
    if ($credentials !== null) {
        $hasAws = true;
        $approved = $credentials['approved_fqdn'];
    }
} catch (\Throwable $e) {
    $configError = $e->getMessage();
}
$approvedExample = $approved !== '' ? ApprovedFqdn::exampleHostname($approved) : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Session::requireCsrf($_POST['csrf'] ?? null);
    try {
        if (isset($_POST['add_ddns'])) {
            $service->createEntry(
                (string) ($_POST['ddns_fqdn'] ?? ''),
                (string) ($_POST['ddns_password'] ?? ''),
                trim((string) ($_POST['initial_ip'] ?? '')),
                (string) ($_POST['record_type'] ?? 'A'),
                (int) ($_POST['ttl'] ?? 300),
                trim((string) ($_POST['description'] ?? '')),
                $clientIp
            );
            Session::flash('success', $view->t('ddns.added'));
        } elseif (isset($_POST['update_entry'])) {
            $service->updateEntry(
                (int) ($_POST['ddns_id'] ?? 0),
                trim((string) ($_POST['new_ip'] ?? '')),
                (string) ($_POST['new_type'] ?? 'A'),
                (int) ($_POST['new_ttl'] ?? 300),
                trim((string) ($_POST['description'] ?? '')),
                $clientIp
            );
            Session::flash('success', $view->t('ddns.updated'));
        } elseif (isset($_POST['toggle_entry'])) {
            $entries->setEnabled((int) ($_POST['ddns_id'] ?? 0), (string) ($_POST['enabled'] ?? '0') === '1');
            Session::flash('success', $view->t('ddns.updated'));
        } elseif (isset($_POST['reset_password'])) {
            $service->resetPassword((int) ($_POST['ddns_id'] ?? 0), (string) ($_POST['new_password'] ?? ''));
            Session::flash('success', $view->t('ddns.password_reset'));
        } elseif (isset($_POST['delete_entry'])) {
            $service->deleteEntry((int) ($_POST['ddns_id'] ?? 0), $clientIp);
            Session::flash('success', $view->t('ddns.deleted'));
        }
        header('Location: manage_ddns.php', true, 303);
        exit;
    } catch (\Throwable $e) {
        $error = $e->getMessage();
    }
}

$search = trim((string) ($_GET['search'] ?? ''));
$filter = (string) ($_GET['filter'] ?? '');
$rows = $entries->all($search);
if ($filter === 'silent') {
    $rows = array_values(array_filter($rows, static function (array $row) use ($silentBefore): bool {
        $seen = $row['last_seen_at'] ?? $row['last_update'] ?? $row['created_at'] ?? null;
        return (int) $row['enabled'] === 1 && ($seen === null || $seen < $silentBefore);
    }));
}
$totalCount = (int) ($app->db->scalar('SELECT COUNT(*) FROM ddns_entries') ?? 0);

$view->head($view->t('ddns.title'), 'app-page');
$view->nav('ddns', $user);
?>
<main class="container">
<?php
$view->pageHeader($view->t('ddns.title'), $view->t('ddns.subtitle'));
$view->flashes();
if (isset($error)) {
    $view->alert('error', $error);
}
if (isset($configError)) {
    $view->alert('error', $configError);
}
if (!$hasAws) {
    $view->alert('warning', $view->t('ddns.no_aws'));
}
?>

<section class="card">
    <div class="card-header"><h2><?= $view->e($view->t('ddns.add')) ?></h2></div>
    <?php if (!$hasAws): ?>
        <p class="muted"><?= $view->e($view->t('ddns.configure_aws_first')) ?></p>
        <a class="btn btn-primary" href="manage_aws.php"><?= $view->e($view->t('nav.aws')) ?></a>
    <?php else: ?>
        <form method="post" action="manage_ddns.php" class="grid-form">
            <?= $view->csrfField() ?>
            <div>
                <label for="ddns_fqdn"><?= $view->e($view->t('ddns.fqdn')) ?></label>
                <input id="ddns_fqdn" name="ddns_fqdn" placeholder="<?= $view->e($approvedExample ?? 'host.example.com') ?>" autocomplete="off" autocapitalize="none" spellcheck="false" required>
                <p class="field-hint"><?= $view->e($view->t('ddns.fqdn_help')) ?> <span class="mono"><?= $view->e($approved) ?></span></p>
            </div>
            <div>
                <label for="ddns_password"><?= $view->e($view->t('ddns.password')) ?></label>
                <input id="ddns_password" type="password" name="ddns_password" minlength="8" autocomplete="new-password" required>
                <p class="field-hint"><?= $view->e($view->t('ddns.password_help')) ?></p>
            </div>
            <div>
                <label for="record_type"><?= $view->e($view->t('ddns.record_type')) ?></label>
                <select id="record_type" name="record_type"><option value="A">A (IPv4)</option><option value="AAAA">AAAA (IPv6)</option></select>
            </div>
            <div>
                <label for="initial_ip"><?= $view->e($view->t('ddns.initial_ip')) ?></label>
                <input id="initial_ip" name="initial_ip" value="<?= $view->e(filter_var($clientIp, FILTER_VALIDATE_IP) ? $clientIp : '') ?>" required>
            </div>
            <div>
                <label for="ttl"><?= $view->e($view->t('ddns.ttl')) ?></label>
                <input id="ttl" type="number" name="ttl" min="30" max="86400" value="300" required>
                <p class="field-hint"><?= $view->e($view->t('ddns.ttl_help')) ?></p>
            </div>
            <div>
                <label for="description"><?= $view->e($view->t('ddns.description')) ?></label>
                <input id="description" name="description" maxlength="255" placeholder="<?= $view->e($view->t('ddns.description_optional')) ?>">
            </div>
            <div class="form-actions">
                <button type="submit" name="add_ddns" value="1" class="btn btn-primary"><?= $view->e($view->t('ddns.add')) ?></button>
            </div>
        </form>
    <?php endif; ?>
</section>


<section class="card">
    <div class="card-header">
        <h2><?= $view->e($view->t('ddns.entries')) ?> <span class="muted">(<?= $view->e($view->translator()->formatNumber($totalCount)) ?>)</span></h2>
        <form method="get" action="manage_ddns.php" class="filter-bar">
            <input type="search" name="search" value="<?= $view->e($search) ?>" placeholder="<?= $view->e($view->t('common.search')) ?>" aria-label="<?= $view->e($view->t('common.search')) ?>">
            <button type="submit" class="btn btn-sm"><?= $view->e($view->t('common.filter')) ?></button>
            <?php if ($filter === 'silent'): ?><a class="btn btn-sm btn-ghost" href="manage_ddns.php"><?= $view->e($view->t('common.reset')) ?></a><?php endif; ?>
        </form>
    </div>
    <?php if ($filter === 'silent'): ?><p class="muted"><?= $view->e($view->t('ddns.silent_filter', ['hours' => $silentHours])) ?></p><?php endif; ?>
    <?php if ($rows === []): ?>
        <?php $view->emptyState($view->t('ddns.no_entries'), $view->t('ddns.no_entries_help')); ?>
    <?php else: ?>
        <div class="table-responsive">
            <table id="ddns-table">
                <thead>
                    <tr>
                        <th class="sortable" data-type="string"><?= $view->e($view->t('ddns.fqdn')) ?></th>
                        <th><?= $view->e($view->t('ddns.record_type')) ?></th>
                        <th><?= $view->e($view->t('common.status')) ?></th>
                        <th class="sortable" data-type="string"><?= $view->e($view->t('ddns.last_ip')) ?></th>
                        <th class="sortable" data-type="number"><?= $view->e($view->t('ddns.ttl')) ?></th>
                        <th class="sortable" data-type="string"><?= $view->e($view->t('ddns.last_seen')) ?></th>
                        <th><?= $view->e($view->t('common.actions')) ?></th>
                        <th><?= $view->e($view->t('ddns.logs')) ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $entry): ?>
                    <?php
                    $lastSeen = $entry['last_seen_at'] ?? $entry['last_update'] ?? $entry['created_at'] ?? null;
                    $isSilent = (int) $entry['enabled'] === 1 && ($lastSeen === null || $lastSeen < $silentBefore);
                    $type = strtoupper((string) ($entry['record_type'] ?? 'A'));
                    ?>
                    <tr>
                        <td><strong class="mono"><?= $view->e($entry['ddns_fqdn']) ?></strong><?php if (!empty($entry['description'])): ?><div class="muted small"><?= $view->e($entry['description']) ?></div><?php endif; ?></td>
                        <td><?= $view->badge($type, 'info') ?></td>
                        <td>
                            <?= (int) $entry['enabled'] === 1 ? $view->badge($view->t('common.enabled'), 'success') : $view->badge($view->t('common.disabled'), 'neutral') ?>
                            <?php if ($isSilent): ?> <?= $view->badge($view->t('ddns.silent'), 'warning') ?><?php endif; ?>
                        </td>
                        <td class="mono"><?= $view->e($entry['last_ip'] ?? $entry['last_ipv4'] ?? '—') ?></td>
                        <td><?= $view->e((string) $entry['ttl']) ?></td>
                        <td><?= $view->e($view->formatDate($lastSeen)) ?></td>
                        <td>
                            <details class="row-details">
                                <summary class="btn btn-sm"><?= $view->e($view->t('common.manage')) ?></summary>
                                <div class="row-details-body">

                                    <form method="post" action="manage_ddns.php" class="action-form">
                                        <?= $view->csrfField() ?>
                                        <input type="hidden" name="ddns_id" value="<?= (int) $entry['id'] ?>">
                                        <div class="inline-fields">
                                            <input name="new_ip" value="<?= $view->e($entry['last_ip'] ?? $entry['last_ipv4'] ?? '') ?>" placeholder="<?= $view->e($view->t('ddns.new_ip')) ?>" required>
                                            <select name="new_type"><option value="A" <?= $type === 'A' ? 'selected' : '' ?>>A</option><option value="AAAA" <?= $type === 'AAAA' ? 'selected' : '' ?>>AAAA</option></select>
                                            <input type="number" name="new_ttl" min="30" max="86400" value="<?= (int) $entry['ttl'] ?>" required>
                                        </div>
                                        <input name="description" value="<?= $view->e($entry['description'] ?? '') ?>" maxlength="255" placeholder="<?= $view->e($view->t('ddns.description')) ?>">
                                        <button type="submit" name="update_entry" value="1" class="btn btn-sm btn-primary"><?= $view->e($view->t('common.update')) ?></button>
                                    </form>
                                    <form method="post" action="manage_ddns.php" class="action-form">
                                        <?= $view->csrfField() ?>
                                        <input type="hidden" name="ddns_id" value="<?= (int) $entry['id'] ?>">
                                        <input type="hidden" name="enabled" value="<?= (int) $entry['enabled'] === 1 ? '0' : '1' ?>">
                                        <button type="submit" name="toggle_entry" value="1" class="btn btn-sm"><?= $view->e((int) $entry['enabled'] === 1 ? $view->t('common.disable') : $view->t('common.enable')) ?></button>
                                    </form>
                                    <form method="post" action="manage_ddns.php" class="action-form">
                                        <?= $view->csrfField() ?>
                                        <input type="hidden" name="ddns_id" value="<?= (int) $entry['id'] ?>">
                                        <div class="inline-fields">
                                            <input type="password" name="new_password" minlength="8" autocomplete="new-password" placeholder="<?= $view->e($view->t('ddns.new_password')) ?>" required>
                                            <button type="submit" name="reset_password" value="1" class="btn btn-sm"><?= $view->e($view->t('ddns.reset_password')) ?></button>
                                        </div>
                                    </form>
                                    <form method="post" action="manage_ddns.php" class="action-form" data-confirm="<?= $view->e($view->t('ddns.delete_confirm')) ?>">
                                        <?= $view->csrfField() ?>
                                        <input type="hidden" name="ddns_id" value="<?= (int) $entry['id'] ?>">
                                        <button type="submit" name="delete_entry" value="1" class="btn btn-sm btn-danger"><?= $view->e($view->t('common.delete')) ?></button>
                                    </form>
                                </div>
                            </details>
                        </td>
                        <td><a class="btn btn-sm" href="view_logs.php?ddns_id=<?= (int) $entry['id'] ?>"><?= $view->e($view->t('ddns.logs')) ?></a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
</main>
<?php $view->footer(); ?>
