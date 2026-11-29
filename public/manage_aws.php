<?php

declare(strict_types=1);

require __DIR__ . '/auth.php';

use DomainSolutions\Auth\Session;
use DomainSolutions\Ddns\ApprovedFqdn;
use DomainSolutions\Security\Crypto;
use DomainSolutions\ServiceFactory;

$factory = new ServiceFactory($app);
$credentials = $factory->credentials();
$current = null;
$loadError = null;
try {
    $current = $credentials->get();
} catch (\Throwable $e) {
    $loadError = $e->getMessage();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Session::requireCsrf($_POST['csrf'] ?? null);

    if (isset($_POST['test_credentials'])) {
        $result = $factory->ddns()->testAws();
        Session::flash($result['ok'] ? 'success' : 'error', $result['message']);
        header('Location: manage_aws.php', true, 303);
        exit;
    }

    if (isset($_POST['save_credentials'])) {
        $region = trim((string) ($_POST['region'] ?? ''));
        $accessKey = trim((string) ($_POST['access_key_id'] ?? ''));
        $secret = trim((string) ($_POST['secret_access_key'] ?? ''));
        $zone = trim((string) ($_POST['hosted_zone_id'] ?? ''));
        $approved = trim((string) ($_POST['approved_fqdn'] ?? ''));

        $patterns = ApprovedFqdn::patterns($approved);
        $invalidPattern = false;
        foreach ($patterns as $pattern) {
            $base = str_starts_with($pattern, '*.') ? substr($pattern, 2) : $pattern;
            if (ApprovedFqdn::normalizeHostname($base) === null) {
                $invalidPattern = true;
                break;
            }
        }

        if ($region === '' || $accessKey === '' || $zone === '') {
            $error = 'Region, access key ID and hosted zone ID are required.';
        } elseif ($patterns === [] || $invalidPattern) {
            $error = $view->t('aws.approved_invalid');
        } elseif ($secret === '' && $current === null) {
            $error = 'The secret access key is required for the first setup.';
        } elseif (!Crypto::isConfigured()) {
            $error = $view->t('aws.encryption_missing');
        } else {
            try {
                $credentials->save([
                    'region' => $region,
                    'access_key_id' => $accessKey,
                    'secret_access_key' => $secret !== '' ? $secret : $current['secret_access_key'],
                    'hosted_zone_id' => $zone,
                    'approved_fqdn' => $approved,
                ]);
                Session::flash('success', $view->t('aws.saved'));
                header('Location: manage_aws.php', true, 303);
                exit;
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
        }
    }
}

$view->head($view->t('aws.title'), 'app-page');
$view->nav('aws', $user);
?>
<main class="container">
<?php
$view->pageHeader($view->t('aws.title'), $view->t('aws.subtitle'));
$view->flashes();
if (isset($error)) {
    $view->alert('error', $error);
}
if ($loadError !== null) {
    $view->alert('error', $loadError);
}
if (!Crypto::isConfigured()) {
    $view->alert('warning', $view->t('aws.encryption_missing'));
}
?>

<div class="grid-two">
    <section class="card">
        <div class="card-header"><h2><?= $view->e($view->t('aws.current')) ?></h2></div>
        <?php if ($current === null): ?>
            <?php $view->emptyState($view->t('aws.no_credentials')); ?>
        <?php else: ?>
            <dl class="detail-list">
                <dt><?= $view->e($view->t('aws.region')) ?></dt><dd class="mono"><?= $view->e($current['region']) ?></dd>
                <dt><?= $view->e($view->t('aws.access_key')) ?></dt><dd class="mono"><?= $view->e($current['access_key_id']) ?></dd>
                <dt><?= $view->e($view->t('aws.secret_key')) ?></dt><dd class="mono"><?= $view->e(Crypto::mask($current['secret_access_key'])) ?></dd>
                <dt><?= $view->e($view->t('aws.hosted_zone')) ?></dt><dd class="mono"><?= $view->e($current['hosted_zone_id']) ?></dd>
                <dt><?= $view->e($view->t('aws.approved_fqdn')) ?></dt><dd class="mono"><?= $view->e($current['approved_fqdn']) ?></dd>
            </dl>
            <form method="post" action="manage_aws.php" class="inline-form">
                <?= $view->csrfField() ?>
                <button type="submit" name="test_credentials" value="1" class="btn"><?= $view->e($view->t('aws.test')) ?></button>
            </form>
            <p class="muted small"><?= $view->e($view->t('aws.test_note')) ?></p>
        <?php endif; ?>
    </section>

    <section class="card">
        <div class="card-header"><h2><?= $view->e($view->t('aws.update')) ?></h2></div>
        <form method="post" action="manage_aws.php" class="stack">
            <?= $view->csrfField() ?>
            <label for="region"><?= $view->e($view->t('aws.region')) ?></label>
            <input id="region" name="region" value="<?= $view->e($current['region'] ?? 'us-east-1') ?>" required>
            <label for="access_key_id"><?= $view->e($view->t('aws.access_key')) ?></label>
            <input id="access_key_id" name="access_key_id" value="<?= $view->e($current['access_key_id'] ?? '') ?>" autocomplete="off" required>
            <label for="secret_access_key"><?= $view->e($view->t('aws.secret_key')) ?></label>
            <input id="secret_access_key" type="password" name="secret_access_key" autocomplete="new-password" placeholder="<?= $view->e($current !== null ? $view->t('aws.secret_unchanged') : '') ?>">
            <p class="muted small"><?= $view->e($view->t('aws.secret_help')) ?></p>
            <label for="hosted_zone_id"><?= $view->e($view->t('aws.hosted_zone')) ?></label>
            <input id="hosted_zone_id" name="hosted_zone_id" value="<?= $view->e($current['hosted_zone_id'] ?? '') ?>" required>
            <label for="approved_fqdn"><?= $view->e($view->t('aws.approved_fqdn')) ?></label>
            <input id="approved_fqdn" name="approved_fqdn" value="<?= $view->e($current['approved_fqdn'] ?? '') ?>" placeholder="ddns.example.com, *.home.example.com" required>
            <p class="muted small"><?= $view->e($view->t('aws.approved_help')) ?></p>
            <button type="submit" name="save_credentials" value="1" class="btn btn-primary"><?= $view->e($view->t('common.save')) ?></button>
        </form>
    </section>
</div>
</main>
<?php $view->footer(); ?>
