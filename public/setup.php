<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use DomainSolutions\Auth\Session;
use DomainSolutions\Security\Security;
use DomainSolutions\View\View;

Session::start();
\DomainSolutions\Auth\Preferences::handle();
Security::sendHeaders(true);

$userCount = (int) ($app->db->scalar('SELECT COUNT(*) FROM users') ?? 0);
$token = isset($_GET['token']) && is_string($_GET['token'])
    ? $_GET['token']
    : (isset($_POST['token']) && is_string($_POST['token']) ? $_POST['token'] : '');
$tokenConfigured = SETUP_TOKEN !== '';
$tokenValid = $tokenConfigured && $token !== '' && hash_equals(SETUP_TOKEN, $token);
$error = null;

if ($userCount === 0 && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_admin'])) {
    Session::requireCsrf($_POST['csrf'] ?? null);
    if (!$tokenValid) {
        $error = 'The setup token is invalid.';
    } else {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $confirm = (string) ($_POST['password_confirm'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Enter a valid e-mail address.';
        } elseif (strlen($password) < 12) {
            $error = 'The password must have at least 12 characters.';
        } elseif (!hash_equals($password, $confirm)) {
            $error = 'The password confirmation does not match.';
        } else {
            $app->db->execute(
                'INSERT INTO users (username, password_hash, created_at) VALUES (?, ?, ?)',
                [$email, password_hash($password, PASSWORD_DEFAULT), $app->clock->now()->format('Y-m-d H:i:s')]
            );
            $id = (int) $app->db->link()->insert_id;
            Session::login(['id' => $id, 'username' => $email]);
            Session::flash('success', 'Welcome to Domain Solutions. Your administrator account is ready.');
            header('Location: dashboard.php', true, 303);
            exit;
        }
    }
}

$view = new View($app->translator, $app->theme, '', APP_NAME, APP_VERSION);
$view->head($view->t('setup.title'), 'auth-page');
?>
<div class="auth-shell">
    <div class="auth-card auth-card-wide">
        <div class="auth-brand">
            <img src="assets/logo.svg" alt="" width="48" height="48">
            <div>
                <h1><?= $view->e($view->t('setup.title')) ?></h1>
                <p class="muted"><?= $view->e(APP_NAME) ?></p>
            </div>
        </div>
        <div class="auth-body">
            <?php $view->flashes(); ?>
            <?php if ($error !== null): ?><?php $view->alert('error', $error); ?><?php endif; ?>

            <?php if ($userCount > 0): ?>
                <?php $view->alert('success', $view->t('setup.already_installed')); ?>
                <p class="muted"><?= $view->e($view->t('setup.already_installed_help')) ?></p>
                <a class="btn btn-primary btn-block" href="index.php"><?= $view->e($view->t('setup.go_login')) ?></a>
            <?php elseif (!$tokenConfigured): ?>
                <?php $view->alert('warning', $view->t('setup.token_missing')); ?>
                <p class="muted"><?= $view->e($view->t('setup.token_missing_help')) ?></p>
                <pre class="code-block">SETUP_TOKEN=change-me-to-a-long-random-value</pre>
            <?php elseif (!$tokenValid): ?>
                <p class="muted"><?= $view->e($view->t('setup.token_prompt')) ?></p>
                <form method="get" action="setup.php" class="stack">
                    <label for="token"><?= $view->e($view->t('setup.token')) ?></label>
                    <input id="token" type="password" name="token" autocomplete="off" required>
                    <button type="submit" class="btn btn-primary btn-block"><?= $view->e($view->t('setup.continue')) ?></button>
                </form>
            <?php else: ?>
                <p class="muted"><?= $view->e($view->t('setup.welcome')) ?></p>
                <form method="post" action="setup.php" class="stack">
                    <?= $view->csrfField() ?>
                    <input type="hidden" name="token" value="<?= $view->e($token) ?>">
                    <label for="email"><?= $view->e($view->t('common.email')) ?></label>
                    <input id="email" type="email" name="email" autocomplete="username" required autofocus>
                    <label for="password"><?= $view->e($view->t('common.password')) ?></label>
                    <input id="password" type="password" name="password" autocomplete="new-password" minlength="12" required>
                    <label for="password_confirm"><?= $view->e($view->t('setup.password_confirm')) ?></label>
                    <input id="password_confirm" type="password" name="password_confirm" autocomplete="new-password" minlength="12" required>
                    <button type="submit" name="create_admin" value="1" class="btn btn-primary btn-block"><?= $view->e($view->t('setup.create_admin')) ?></button>
                </form>
                <p class="muted small"><?= $view->e($view->t('setup.password_help')) ?></p>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php $view->footer(); ?>
