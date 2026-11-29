<?php

declare(strict_types=1);

require __DIR__ . '/auth.php';
require_once __DIR__ . '/sso.php';

use DomainSolutions\Auth\Session;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Session::requireCsrf($_POST['csrf'] ?? null);

    if (isset($_POST['add_user'])) {
        $email = strtolower(trim((string) ($_POST['username'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = $view->t('users.invalid_email');
        } elseif ($password !== '' && strlen($password) < 12) {
            $error = $view->t('users.password_short');
        } elseif (!sso_email_allowed($email)) {
            $error = $view->t('users.not_allowed');
        } elseif ($app->db->fetchOne('SELECT id FROM users WHERE username = ?', [$email]) !== null) {
            $error = $view->t('users.exists');
        } else {
            $app->db->execute(
                'INSERT INTO users (username, password_hash, created_at) VALUES (?, ?, ?)',
                [
                    $email,
                    $password !== '' ? password_hash($password, PASSWORD_DEFAULT) : null,
                    $app->clock->now()->format('Y-m-d H:i:s'),
                ]
            );
            Session::flash('success', $view->t('users.added', ['email' => $email]));
            header('Location: manage_users.php', true, 303);
            exit;
        }
    }

    if (isset($_POST['delete_user'])) {
        $id = (int) ($_POST['user_id'] ?? 0);
        $total = (int) ($app->db->scalar('SELECT COUNT(*) FROM users') ?? 0);
        if ($id === (int) $user['id']) {
            $error = $view->t('users.cannot_delete_self');
        } elseif ($total <= 1) {
            $error = $view->t('users.cannot_delete_last');
        } else {
            $app->db->execute('DELETE FROM users WHERE id = ?', [$id]);
            Session::flash('success', $view->t('users.deleted'));
            header('Location: manage_users.php', true, 303);
            exit;
        }
    }
}

$users = $app->db->fetchAll('SELECT id, username, password_hash, created_at, last_login_at FROM users ORDER BY username ASC');

$view->head($view->t('users.title'), 'app-page');
$view->nav('users', $user);
?>
<main class="container">
<?php
$view->pageHeader($view->t('users.title'), $view->t('users.subtitle'));
$view->flashes();
if (isset($error)) {
    $view->alert('error', $error);
}
if (trim(RESTRICT_USERS) !== '') {
    $view->alert('info', $view->t('users.restricted', ['list' => RESTRICT_USERS]));
}
?>

<div class="grid-two">
    <section class="card">
        <div class="card-header"><h2><?= $view->e($view->t('users.add')) ?></h2></div>
        <form method="post" action="manage_users.php" class="stack">
            <?= $view->csrfField() ?>
            <label for="username"><?= $view->e($view->t('common.email')) ?></label>
            <input id="username" type="email" name="username" autocomplete="off" required>
            <label for="password"><?= $view->e($view->t('users.password_optional')) ?></label>
            <input id="password" type="password" name="password" minlength="12" autocomplete="new-password">
            <p class="muted small"><?= $view->e($view->t('users.password_help')) ?></p>
            <button type="submit" name="add_user" value="1" class="btn btn-primary"><?= $view->e($view->t('users.add')) ?></button>
        </form>
    </section>

    <section class="card">
        <div class="card-header"><h2><?= $view->e($view->t('users.list')) ?></h2></div>
        <div class="table-responsive">
            <table>
                <thead><tr><th><?= $view->e($view->t('common.email')) ?></th><th><?= $view->e($view->t('users.auth_type')) ?></th><th><?= $view->e($view->t('users.last_login')) ?></th><th><?= $view->e($view->t('common.actions')) ?></th></tr></thead>
                <tbody>
                <?php foreach ($users as $row): ?>
                    <tr>
                        <td><?= $view->e($row['username']) ?><?php if ((int) $row['id'] === (int) $user['id']): ?> <span class="badge badge-info"><?= $view->e($view->t('users.current')) ?></span><?php endif; ?></td>
                        <td><?= $row['password_hash'] !== null ? $view->badge($view->t('users.password_sso'), 'info') : $view->badge($view->t('users.sso_only'), 'neutral') ?></td>
                        <td><?= $view->e($view->formatDate($row['last_login_at'] ?? null)) ?></td>
                        <td>
                            <?php if ((int) $row['id'] !== (int) $user['id']): ?>
                                <form method="post" action="manage_users.php" class="inline-form" data-confirm="<?= $view->e($view->t('users.delete_confirm')) ?>">
                                    <?= $view->csrfField() ?>
                                    <input type="hidden" name="user_id" value="<?= (int) $row['id'] ?>">
                                    <button type="submit" name="delete_user" value="1" class="btn btn-sm btn-danger"><?= $view->e($view->t('common.delete')) ?></button>
                                </form>
                            <?php else: ?>
                                <span class="muted small">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>
</main>
<?php $view->footer(); ?>
