<?php

declare(strict_types=1);

require __DIR__ . '/auth.php';

use DomainSolutions\ServiceFactory;

$factory = new ServiceFactory($app);
$repository = $factory->ddnsRepository();
$ddnsId = isset($_GET['ddns_id']) && (int) $_GET['ddns_id'] > 0 ? (int) $_GET['ddns_id'] : null;
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;
$result = $repository->logs($ddnsId, $page, $perPage);
$pages = max(1, (int) ceil($result['total'] / $perPage));
$entry = $ddnsId !== null ? $repository->find($ddnsId) : null;

$title = $ddnsId !== null ? $view->t('logs.for_entry', ['id' => $ddnsId]) : $view->t('logs.all');
$view->head($title, 'app-page');
$view->nav('logs', $user);
?>
<main class="container">
<?php
$view->pageHeader($title, $entry !== null ? (string) $entry['ddns_fqdn'] : $view->t('logs.subtitle'));
$view->flashes();
if ($ddnsId !== null): ?>
    <p><a class="btn btn-sm" href="view_logs.php"><?= $view->e($view->t('logs.all')) ?></a></p>
<?php endif; ?>

<section class="card">
    <div class="card-header">
        <h2><?= $view->e($view->t('logs.title')) ?> <span class="muted">(<?= $view->e($view->translator()->formatNumber($result['total'])) ?>)</span></h2>
    </div>
    <?php if ($result['rows'] === []): ?>
        <?php $view->emptyState($view->t('logs.empty')); ?>
    <?php else: ?>
        <div class="table-responsive">
            <table>
                <thead>
                    <tr>
                        <th><?= $view->e($view->t('logs.fqdn')) ?></th>
                        <th><?= $view->e($view->t('logs.action')) ?></th>
                        <th><?= $view->e($view->t('logs.ip')) ?></th>
                        <th><?= $view->e($view->t('logs.details')) ?></th>
                        <th><?= $view->e($view->t('logs.timestamp')) ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($result['rows'] as $log): ?>
                    <tr>
                        <td class="mono"><?= $view->e($log['ddns_fqdn'] ?? '—') ?></td>
                        <td><?= $view->badge((string) $log['action'], $log['action'] === 'error' ? 'danger' : ($log['action'] === 'delete' ? 'warning' : 'neutral')) ?></td>
                        <td class="mono"><?= $view->e($log['ip_address'] ?? '—') ?></td>
                        <td><?= $view->e($log['details'] ?? '') ?></td>
                        <td><?= $view->e($view->formatDate($log['timestamp'] ?? null)) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php $view->pagination($page, $pages, $_GET); ?>
    <?php endif; ?>
</section>

<p><a class="btn" href="<?= $ddnsId !== null ? 'manage_ddns.php' : 'dashboard.php' ?>"><?= $view->e($view->t('common.back')) ?></a></p>
</main>
<?php $view->footer(); ?>
