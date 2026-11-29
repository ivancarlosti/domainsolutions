<?php

declare(strict_types=1);

require __DIR__ . '/auth.php';

use DomainSolutions\Alert\MailerFactory;
use DomainSolutions\Auth\Session;
use DomainSolutions\ServiceFactory;

$factory = new ServiceFactory($app);
$alerts = $factory->alertRepository();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Session::requireCsrf($_POST['csrf'] ?? null);

    if (isset($_POST['run_alerts']) || isset($_POST['dry_run_alerts'])) {
        $dryRun = isset($_POST['dry_run_alerts']);
        $result = $factory->alerts()->run($dryRun);
        if ($result->skipped) {
            Session::flash('info', $result->error);
        } elseif (!$result->ok) {
            Session::flash('error', $view->t('alerts.run_failed', ['error' => $result->error]));
        } elseif ($dryRun) {
            Session::flash('info', $view->t('alerts.dry_run_result', ['issues' => $result->issues, 'due' => $result->due]));
        } else {
            Session::flash('success', $view->t('alerts.run_summary', ['issues' => $result->issues, 'sent' => $result->sent, 'resolved' => $result->resolved]));
        }
        header('Location: alerts.php', true, 303);
        exit;
    }

    if (isset($_POST['test_alert'])) {
        $to = trim((string) ($_POST['test_email'] ?? ''));
        $result = $factory->alerts()->sendTest($to);
        Session::flash($result['ok'] ? 'success' : 'error', $result['message']);
        header('Location: alerts.php', true, 303);
        exit;
    }
}

$enabled = $app->settings->bool('alerts_enabled', ALERTS_ENABLED);
$smtpConfigured = MailerFactory::isConfigured($app->settings);
$active = $alerts->active();
$history = $alerts->history(40);
$lastLog = $alerts->lastLog();
$defaultTest = trim((string) ($app->settings->get('alert_recipients', '') ?? '')) ?: ALERT_TO;
$defaultTest = trim(explode(',', $defaultTest)[0] ?? '');

$view->head($view->t('alerts.title'), 'app-page');
$view->nav('alerts', $user);
?>
<main class="container">
<?php
$view->pageHeader(
    $view->t('alerts.title'),
    $view->t('alerts.subtitle'),
    '<form method="post" action="alerts.php" class="inline-form">' . $view->csrfField()
    . '<button type="submit" name="dry_run_alerts" value="1" class="btn">' . $view->e($view->t('alerts.dry_run')) . '</button>'
    . '<button type="submit" name="run_alerts" value="1" class="btn btn-primary">' . $view->e($view->t('alerts.run')) . '</button></form>'
);
$view->flashes();
if (!$enabled) {
    $view->alert('warning', $view->t('alerts.disabled'));
}
if (!$smtpConfigured) {
    $view->alert('warning', $view->t('alerts.smtp_missing'));
}
if ($lastLog !== null) {
    $tone = $lastLog['status'] === 'sent' ? 'success' : 'error';
    $view->alert($tone, $view->t('alerts.last_run', ['date' => $view->formatDate($lastLog['sent_at']), 'status' => $lastLog['status']]));
}
?>

<div class="grid-two">
    <section class="card">
        <div class="card-header"><h2><?= $view->e($view->t('alerts.active')) ?> <span class="muted">(<?= $view->e($view->translator()->formatNumber(count($active))) ?>)</span></h2></div>
        <?php if ($active === []): ?>
            <?php $view->emptyState($view->t('alerts.none')); ?>
        <?php else: ?>
            <div class="alert-list">
                <?php foreach ($active as $alert): ?>
                    <?php $context = json_decode((string) ($alert['context_json'] ?? '{}'), true); ?>
                    <article class="alert-item severity-<?= $view->e($alert['severity']) ?>">
                        <div class="alert-item-head">
                            <?= $view->badge((string) $alert['severity'], $alert['severity'] === 'critical' ? 'danger' : ($alert['severity'] === 'warning' ? 'warning' : 'info')) ?>
                            <strong><?= $view->e($alert['subject']) ?></strong>
                        </div>
                        <div class="muted small">
                            <?= $view->e($view->t('alerts.kind')) ?>: <?= $view->e($view->t('alerts.kind_' . $alert['kind'])) ?>
                            · <?= $view->e($view->t('alerts.first_seen')) ?>: <?= $view->e($view->formatDate($alert['first_seen_at'])) ?>
                            · <?= $view->e($view->t('alerts.last_sent')) ?>: <?= $alert['last_sent_at'] !== null ? $view->e($view->formatDate($alert['last_sent_at'])) : $view->e($view->t('common.never')) ?>
                        </div>
                        <?php if (is_array($context) && $context !== []): ?>
                            <details class="row-details"><summary class="small"><?= $view->e($view->t('common.details')) ?></summary><dl class="detail-list compact">
                                <?php foreach ($context as $key => $value): ?><dt><?= $view->e((string) $key) ?></dt><dd><?= $view->e((string) $value) ?></dd><?php endforeach; ?>
                            </dl></details>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <section class="card">
        <div class="card-header"><h2><?= $view->e($view->t('alerts.test')) ?></h2></div>
        <p class="muted"><?= $view->e($view->t('alerts.test_help')) ?></p>
        <form method="post" action="alerts.php" class="stack">
            <?= $view->csrfField() ?>
            <label for="test_email"><?= $view->e($view->t('common.email')) ?></label>
            <input id="test_email" type="email" name="test_email" value="<?= $view->e($defaultTest) ?>" required>
            <button type="submit" name="test_alert" value="1" class="btn"><?= $view->e($view->t('alerts.send_test')) ?></button>
        </form>
        <p class="muted small"><?= $view->e($view->t('alerts.settings_note')) ?> <a href="settings.php"><?= $view->e($view->t('nav.settings')) ?></a></p>
    </section>
</div>


<section class="card">
    <div class="card-header"><h2><?= $view->e($view->t('alerts.history')) ?></h2></div>
    <?php if ($history === []): ?>
        <?php $view->emptyState($view->t('alerts.no_history')); ?>
    <?php else: ?>
        <div class="table-responsive">
            <table>
                <thead><tr><th><?= $view->e($view->t('alerts.sent_at')) ?></th><th><?= $view->e($view->t('alerts.kind')) ?></th><th><?= $view->e($view->t('alerts.subject')) ?></th><th><?= $view->e($view->t('alerts.items')) ?></th><th><?= $view->e($view->t('common.status')) ?></th><th><?= $view->e($view->t('common.details')) ?></th></tr></thead>
                <tbody>
                <?php foreach ($history as $log): ?>
                    <tr>
                        <td><?= $view->e($view->formatDate($log['sent_at'])) ?></td>
                        <td><?= $view->badge((string) $log['kind'], 'neutral') ?></td>
                        <td><?= $view->e($log['subject']) ?></td>
                        <td><?= $view->e((string) $log['item_count']) ?></td>
                        <td><?= $view->badge((string) $log['status'], $log['status'] === 'sent' ? 'success' : 'danger') ?></td>
                        <td class="small"><?= $view->e($log['error'] ?? '') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
</main>
<?php $view->footer(); ?>

