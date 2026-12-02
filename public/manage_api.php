<?php

declare(strict_types=1);

require __DIR__ . '/auth.php';

use DomainSolutions\Auth\Session;
use DomainSolutions\Net\IpMatcher;
use DomainSolutions\ServiceFactory;

$factory = new ServiceFactory($app);
$keys = $factory->apiKeys();
$limiter = $factory->apiRateLimiter();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Session::requireCsrf($_POST['csrf'] ?? null);
    try {
        if (isset($_POST['save_settings'])) {
            $limit = filter_var(
                $_POST['api_rate_limit_per_minute'] ?? '',
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1, 'max_range' => 10000]]
            );
            $retention = filter_var(
                $_POST['api_log_retention_days'] ?? '',
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1, 'max_range' => 365]]
            );
            if ($limit === false || $retention === false) {
                Session::flash('error', $view->t('api.settings_invalid'));
            } else {
                $app->settings->set('api_enabled', isset($_POST['api_enabled']) ? '1' : '0');
                $app->settings->set('api_rate_limit_per_minute', (string) $limit);
                $app->settings->set('api_log_retention_days', (string) $retention);
                $app->settings->forget();
                Session::flash('success', $view->t('settings.saved'));
            }
        } elseif (isset($_POST['prune_log'])) {
            $removed = $limiter->prune($app->settings->int('api_log_retention_days', 30));
            Session::flash('success', $view->t('api.log_pruned', ['count' => $removed]));
        } elseif (isset($_POST['create_key'])) {
            $label = trim((string) ($_POST['label'] ?? ''));
            $allowedIps = trim((string) ($_POST['allowed_ips'] ?? ''));
            if (mb_strlen($label) < 3 || mb_strlen($label) > 120) {
                Session::flash('error', $view->t('api.label_invalid'));
            } elseif (!IpMatcher::isValidList($allowedIps)) {
                Session::flash('error', $view->t('api.ips_invalid'));
            } elseif ($keys->labelExists($label)) {
                Session::flash('error', $view->t('api.label_exists'));
            } else {
                $created = $keys->create($label, $allowedIps);
                $_SESSION['api_new_secret'] = $created['key'];
                Session::flash('success', $view->t('api.created'));
            }
        } elseif (isset($_POST['update_key'])) {
            $id = (int) ($_POST['key_id'] ?? 0);
            $label = trim((string) ($_POST['label'] ?? ''));
            $allowedIps = trim((string) ($_POST['allowed_ips'] ?? ''));
            if ($keys->find($id) === null) {
                Session::flash('error', $view->t('api.missing'));
            } elseif (mb_strlen($label) < 3 || mb_strlen($label) > 120) {
                Session::flash('error', $view->t('api.label_invalid'));
            } elseif (!IpMatcher::isValidList($allowedIps)) {
                Session::flash('error', $view->t('api.ips_invalid'));
            } elseif ($keys->labelExists($label, $id)) {
                Session::flash('error', $view->t('api.label_exists'));
            } else {
                $keys->update($id, $label, $allowedIps);
                Session::flash('success', $view->t('api.updated'));
            }
        } elseif (isset($_POST['rotate_key'])) {
            $secret = $keys->rotate((int) ($_POST['key_id'] ?? 0));
            if ($secret === null) {
                Session::flash('error', $view->t('api.missing'));
            } else {
                $_SESSION['api_new_secret'] = $secret;
                Session::flash('success', $view->t('api.rotated'));
            }
        } elseif (isset($_POST['toggle_key'])) {
            $id = (int) ($_POST['key_id'] ?? 0);
            $key = $keys->find($id);
            if ($key === null) {
                Session::flash('error', $view->t('api.missing'));
            } else {
                $keys->setActive($id, (int) $key['is_active'] !== 1);
                Session::flash('success', $view->t('api.updated'));
            }
        } elseif (isset($_POST['delete_key'])) {
            $id = (int) ($_POST['key_id'] ?? 0);
            if ($keys->find($id) === null) {
                Session::flash('error', $view->t('api.missing'));
            } else {
                $keys->delete($id);
                Session::flash('success', $view->t('api.deleted'));
            }
        }
    } catch (\Throwable $e) {
        Session::flash('error', $e->getMessage());
    }

    header('Location: manage_api.php', true, 303);
    exit;
}

$enabled = $app->settings->bool('api_enabled', false);
$rateLimit = $app->settings->int('api_rate_limit_per_minute', 120);
$retentionDays = $app->settings->int('api_log_retention_days', 30);
$baseUrl = $view->absoluteUrl('api/v1');
$newSecret = isset($_SESSION['api_new_secret']) ? (string) $_SESSION['api_new_secret'] : null;
unset($_SESSION['api_new_secret']);
$keyRows = $keys->all();
$stats = $limiter->summary();
$logRows = $limiter->recent(20);

$view->head($view->t('api.title'), 'app-page');
$view->nav('api', $user);
?>
<main class="container">
<?php
$view->pageHeader($view->t('api.title'), $view->t('api.subtitle'));
$view->flashes();
if (!$enabled) {
    $view->alert('warning', $view->t('api.disabled_notice'));
}
?>

<section class="card" id="status">
    <div class="card-header"><h2><?= $view->e($view->t('api.status')) ?></h2></div>
    <form method="post" action="manage_api.php" class="grid-form">
        <?= $view->csrfField() ?>
        <div>
            <label class="checkbox-row" for="api_enabled">
                <input id="api_enabled" type="checkbox" name="api_enabled" value="1" <?= $enabled ? 'checked' : '' ?>>
                <?= $view->e($view->t('api.enabled')) ?>
            </label>
            <p class="field-hint"><?= $view->e($view->t('api.enabled_help')) ?></p>
        </div>
        <div>
            <label for="api_rate_limit_per_minute"><?= $view->e($view->t('api.rate_limit')) ?></label>
            <input id="api_rate_limit_per_minute" type="number" name="api_rate_limit_per_minute" min="1" max="10000" value="<?= (int) $rateLimit ?>" required>
            <p class="field-hint"><?= $view->e($view->t('api.rate_limit_help')) ?></p>
        </div>
        <div>
            <label for="api_log_retention_days"><?= $view->e($view->t('api.retention')) ?></label>
            <input id="api_log_retention_days" type="number" name="api_log_retention_days" min="1" max="365" value="<?= (int) $retentionDays ?>" required>
            <p class="field-hint"><?= $view->e($view->t('api.retention_help')) ?></p>
        </div>
        <div class="form-actions">
            <button type="submit" name="save_settings" value="1" class="btn btn-primary"><?= $view->e($view->t('common.save')) ?></button>
        </div>
    </form>
    <p class="field-hint"><?= $view->e($view->t('api.base_url')) ?> <span class="mono"><?= $view->e($baseUrl) ?></span></p>
    <p class="field-hint"><?= $view->e($view->t('api.auth_help')) ?> <span class="mono">Authorization: Bearer &lt;key&gt;</span> · <span class="mono">X-API-Key: &lt;key&gt;</span></p>
    <p class="field-hint"><?= $view->e($view->t('api.stats', [
        'total' => $view->translator()->formatNumber($stats['total']),
        'last_24h' => $view->translator()->formatNumber($stats['last_24h']),
        'errors' => $view->translator()->formatNumber($stats['errors_24h']),
        'avg' => $stats['avg_ms_24h'],
    ])) ?></p>
</section>

<?php if ($newSecret !== null): ?>
<section class="card" id="secret">
    <div class="card-header"><h2><?= $view->e($view->t('api.secret_once')) ?></h2></div>
    <p class="field-hint"><?= $view->e($view->t('api.secret_help')) ?></p>
    <div class="inline-fields">
        <code class="mono" id="api-new-secret"><?= $view->e($newSecret) ?></code>
        <button type="button" class="btn btn-sm" data-copy-target="api-new-secret"><?= $view->e($view->t('common.copy')) ?></button>
    </div>
</section>
<?php endif; ?>

<section class="card" id="keys">
    <div class="card-header"><h2><?= $view->e($view->t('api.create')) ?></h2></div>
    <form method="post" action="manage_api.php" class="grid-form">
        <?= $view->csrfField() ?>
        <div>
            <label for="api_label"><?= $view->e($view->t('api.label')) ?></label>
            <input id="api_label" name="label" minlength="3" maxlength="120" required placeholder="<?= $view->e($view->t('api.label_placeholder')) ?>" autocomplete="off">
            <p class="field-hint"><?= $view->e($view->t('api.label_help')) ?></p>
        </div>
        <div>
            <label for="api_allowed_ips"><?= $view->e($view->t('api.allowed_ips')) ?></label>
            <textarea id="api_allowed_ips" name="allowed_ips" rows="3" spellcheck="false" placeholder="203.0.113.10&#10;198.51.100.0/24&#10;2001:db8:abcd::/48"></textarea>
            <p class="field-hint"><?= $view->e($view->t('api.allowed_ips_help')) ?></p>
        </div>
        <div class="form-actions">
            <button type="submit" name="create_key" value="1" class="btn btn-primary"><?= $view->e($view->t('api.create_button')) ?></button>
        </div>
    </form>
</section>

<section class="card">
    <div class="card-header">
        <h2><?= $view->e($view->t('api.keys')) ?> <span class="muted">(<?= $view->e($view->translator()->formatNumber(count($keyRows))) ?>)</span></h2>
    </div>
    <?php if ($keyRows === []): ?>
        <?php $view->emptyState($view->t('api.no_keys'), $view->t('api.no_keys_help')); ?>
    <?php else: ?>
        <div class="table-responsive">
            <table>
                <thead>
                    <tr>
                        <th><?= $view->e($view->t('api.label')) ?></th>
                        <th><?= $view->e($view->t('api.key_prefix')) ?></th>
                        <th><?= $view->e($view->t('api.allowed_ips')) ?></th>
                        <th><?= $view->e($view->t('api.requests')) ?></th>
                        <th><?= $view->e($view->t('api.last_used')) ?></th>
                        <th><?= $view->e($view->t('common.status')) ?></th>
                        <th><?= $view->e($view->t('common.actions')) ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($keyRows as $row): ?>
                    <?php
                    $id = (int) $row['id'];
                    $active = (int) $row['is_active'] === 1;
                    $rules = IpMatcher::split((string) ($row['allowed_ips'] ?? ''));
                    $ipLabel = $rules === []
                        ? $view->t('api.any_ip')
                        : implode(', ', array_slice($rules, 0, 3)) . (count($rules) > 3 ? ' …' : '');
                    ?>
                    <tr>
                        <td>
                            <strong><?= $view->e($row['label']) ?></strong>
                            <div class="muted"><?= $view->e($view->t('api.created_at')) ?> <?= $view->e($view->formatDate($row['created_at'] ?? null)) ?></div>
                            <?php if (!empty($row['rotated_at'])): ?>
                                <div class="muted"><?= $view->e($view->t('api.rotated_at')) ?> <?= $view->e($view->formatDate($row['rotated_at'])) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="mono"><?= $view->e($row['key_prefix']) ?>…</td>
                        <td class="mono"><?= $view->e($ipLabel) ?></td>
                        <td><?= $view->e($view->translator()->formatNumber((int) $row['request_count'])) ?></td>
                        <td>
                            <?php if (!empty($row['last_used_at'])): ?>
                                <?= $view->e($view->formatDate($row['last_used_at'])) ?>
                                <?php if (!empty($row['last_used_ip'])): ?>
                                    <div class="muted mono"><?= $view->e($row['last_used_ip']) ?></div>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="muted"><?= $view->e($view->t('common.never')) ?></span>
                            <?php endif; ?>
                        </td>
                        <td><?= $view->badge($active ? $view->t('api.active') : $view->t('api.inactive'), $active ? 'success' : 'neutral') ?></td>
                        <td>
                            <details class="row-details">
                                <summary class="btn btn-sm"><?= $view->e($view->t('common.manage')) ?></summary>
                                <div class="row-details-body">
                                    <form method="post" action="manage_api.php" class="action-form">
                                        <?= $view->csrfField() ?>
                                        <input type="hidden" name="key_id" value="<?= $id ?>">
                                        <div class="inline-fields">
                                            <input name="label" value="<?= $view->e($row['label']) ?>" minlength="3" maxlength="120" required aria-label="<?= $view->e($view->t('api.label')) ?>">
                                        </div>
                                        <textarea name="allowed_ips" rows="3" spellcheck="false" placeholder="<?= $view->e($view->t('api.allowed_ips_help')) ?>" aria-label="<?= $view->e($view->t('api.allowed_ips')) ?>"><?= $view->e((string) ($row['allowed_ips'] ?? '')) ?></textarea>
                                        <button type="submit" name="update_key" value="1" class="btn btn-sm btn-primary"><?= $view->e($view->t('common.update')) ?></button>
                                    </form>
                                    <form method="post" action="manage_api.php" class="action-form" data-confirm="<?= $view->e($view->t('api.rotate_confirm')) ?>">
                                        <?= $view->csrfField() ?>
                                        <input type="hidden" name="key_id" value="<?= $id ?>">
                                        <button type="submit" name="rotate_key" value="1" class="btn btn-sm"><?= $view->e($view->t('api.rotate')) ?></button>
                                    </form>
                                    <form method="post" action="manage_api.php" class="action-form">
                                        <?= $view->csrfField() ?>
                                        <input type="hidden" name="key_id" value="<?= $id ?>">
                                        <button type="submit" name="toggle_key" value="1" class="btn btn-sm"><?= $view->e($active ? $view->t('common.disable') : $view->t('common.enable')) ?></button>
                                    </form>
                                    <form method="post" action="manage_api.php" class="action-form" data-confirm="<?= $view->e($view->t('api.delete_confirm')) ?>">
                                        <?= $view->csrfField() ?>
                                        <input type="hidden" name="key_id" value="<?= $id ?>">
                                        <button type="submit" name="delete_key" value="1" class="btn btn-sm btn-danger"><?= $view->e($view->t('common.delete')) ?></button>
                                    </form>
                                </div>
                            </details>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="card" id="log">
    <div class="card-header">
        <h2><?= $view->e($view->t('api.log')) ?></h2>
        <form method="post" action="manage_api.php" class="inline-form">
            <?= $view->csrfField() ?>
            <button type="submit" name="prune_log" value="1" class="btn btn-sm"><?= $view->e($view->t('api.prune')) ?></button>
        </form>
    </div>
    <p class="field-hint"><?= $view->e($view->t('api.log_help', ['days' => $retentionDays])) ?></p>
    <?php if ($logRows === []): ?>
        <?php $view->emptyState($view->t('api.log_empty')); ?>
    <?php else: ?>
        <div class="table-responsive">
            <table>
                <thead>
                    <tr>
                        <th><?= $view->e($view->t('api.log_time')) ?></th>
                        <th><?= $view->e($view->t('api.label')) ?></th>
                        <th><?= $view->e($view->t('api.log_request')) ?></th>
                        <th><?= $view->e($view->t('api.log_status')) ?></th>
                        <th><?= $view->e($view->t('api.log_ip')) ?></th>
                        <th><?= $view->e($view->t('api.log_duration')) ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($logRows as $row): ?>
                    <?php $status = (int) $row['status_code']; ?>
                    <tr>
                        <td><?= $view->e($view->formatDate($row['created_at'] ?? null)) ?></td>
                        <td><?= $view->e($row['label'] ?? $view->t('api.log_anonymous')) ?></td>
                        <td class="mono"><?= $view->e($row['method']) ?> <?= $view->e($row['path']) ?></td>
                        <td><?= $view->badge((string) $status, $status >= 500 ? 'danger' : ($status >= 400 ? 'warning' : 'success')) ?></td>
                        <td class="mono"><?= $view->e($row['ip_address'] ?? '') ?></td>
                        <td><?= $view->e($view->t('api.log_ms', ['ms' => (int) $row['duration_ms']])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <p class="muted"><?= $view->e($view->t('api.meta_hint')) ?></p>
</section>
</main>
<?php $view->footer(); ?>


