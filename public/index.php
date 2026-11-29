<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/sso.php';

use DomainSolutions\Auth\AuthConfig;
use DomainSolutions\Auth\Recaptcha;
use DomainSolutions\Auth\Session;
use DomainSolutions\Http\CurlHttpClient;
use DomainSolutions\I18n\Translator;
use DomainSolutions\Security\Security;
use DomainSolutions\ServiceFactory;
use DomainSolutions\View\View;

Session::start();
\DomainSolutions\Auth\Preferences::handle();

// AUTH_METHOD=none has no credentials to collect: the dashboard is public.
if (AuthConfig::isOpen()) {
    header('Location: dashboard.php', true, 303);
    exit;
}

$userCount = (int) ($app->db->scalar('SELECT COUNT(*) FROM users') ?? 0);
// In Keycloak mode the users table is the list of accounts allowed to sign in,
// so an empty table means the installation was not bootstrapped yet.
if (AuthConfig::usesKeycloak() && $userCount === 0) {
    header('Location: setup.php', true, 303);
    exit;
}

$ssoConfigured = AuthConfig::usesKeycloak() && AuthConfig::keycloakConfigured();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['logout'])) {
    Session::requireCsrf($_POST['csrf'] ?? null);
    $idToken = Session::idToken();
    Session::logout();
    header('Location: ' . ($ssoConfigured ? keycloak_logout_url($idToken) : 'index.php'), true, 303);
    exit;
}

if (isset($_GET['logout'])) {
    $idToken = Session::idToken();
    Session::logout();
    header('Location: ' . ($ssoConfigured ? keycloak_logout_url($idToken) : 'index.php'), true, 303);
    exit;
}

if (AuthConfig::usesKeycloak() && isset($_GET['error'])) {
    $_SESSION['sso_error'] = 'SSO login was cancelled or failed. Please try again.';
    header('Location: index.php', true, 303);
    exit;
}

if (AuthConfig::usesKeycloak() && isset($_GET['code']) && is_string($_GET['code'])) {
    $expectedState = $_SESSION['oauth_state'] ?? null;
    unset($_SESSION['oauth_state']);
    $receivedState = isset($_GET['state']) && is_string($_GET['state']) ? $_GET['state'] : '';
    if (!is_string($expectedState) || $expectedState === '' || $receivedState === '' || !hash_equals($expectedState, $receivedState)) {
        $_SESSION['sso_error'] = 'The SSO response could not be verified. Please try again.';
        header('Location: index.php', true, 303);
        exit;
    }

    $http = new CurlHttpClient(20);
    $tokenUrl = KEYCLOAK_BASE_URL . '/realms/' . rawurlencode(KEYCLOAK_REALM) . '/protocol/openid-connect/token';
    $tokenResponse = $http->request('POST', $tokenUrl, [
        'form' => [
            'grant_type' => 'authorization_code',
            'client_id' => KEYCLOAK_CLIENT_ID,
            'client_secret' => KEYCLOAK_CLIENT_SECRET,
            'code' => $_GET['code'],
            'redirect_uri' => KEYCLOAK_REDIRECT_URI,
        ],
        'retries' => 1,
    ]);
    $tokenData = $tokenResponse->json();

    if (!$tokenResponse->successful() || !is_array($tokenData) || !isset($tokenData['access_token'])) {
        $_SESSION['sso_error'] = 'Failed to authenticate with SSO.';
        header('Location: index.php', true, 303);
        exit;
    }

    $_SESSION['id_token'] = isset($tokenData['id_token']) && is_string($tokenData['id_token']) ? $tokenData['id_token'] : null;
    $userInfoResponse = $http->request(
        'GET',
        KEYCLOAK_BASE_URL . '/realms/' . rawurlencode(KEYCLOAK_REALM) . '/protocol/openid-connect/userinfo',
        ['headers' => ['Authorization: Bearer ' . $tokenData['access_token']], 'retries' => 1]
    );
    $userInfo = $userInfoResponse->json();
    $email = is_array($userInfo) ? ($userInfo['email'] ?? $userInfo['preferred_username'] ?? null) : null;
    $email = is_string($email) ? strtolower(trim($email)) : '';

    if ($email === '') {
        $_SESSION['sso_error'] = 'Could not retrieve an e-mail address from the identity provider.';
    } elseif (!sso_email_allowed($email)) {
        error_log('SSO denied by KEYCLOAK_ACCOUNTS: ' . $email);
        $_SESSION['sso_error'] = 'Access denied: ' . $email . ' is not allowed to use SSO.';
    } else {
        $user = $app->db->fetchOne('SELECT id, username FROM users WHERE username = ?', [$email]);
        if ($user !== null) {
            $app->db->execute('UPDATE users SET last_login_at = ?, last_login_ip = ? WHERE id = ?', [
                $app->clock->now()->format('Y-m-d H:i:s'),
                Security::clientIp(),
                (int) $user['id'],
            ]);
            unset($_SESSION['sso_error']);
            Session::login($user);
            header('Location: dashboard.php', true, 303);
            exit;
        }
        $_SESSION['sso_error'] = 'Access denied: this user is not registered in Domain Solutions.';
    }

    header('Location: index.php', true, 303);
    exit;
}

if (Session::isLoggedIn()) {
    header('Location: dashboard.php', true, 303);
    exit;
}

$error = null;
$factory = new ServiceFactory($app);
// null when RECAPTCHA_CLIENTID/RECAPTCHA_CLIENTSECRET are not both configured.
$recaptcha = Recaptcha::fromEnv(new CurlHttpClient(10));

if (AuthConfig::usesAccount() && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['local_login'])) {
    Session::requireCsrf($_POST['csrf'] ?? null);
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $password = (string) ($_POST['password'] ?? '');
    $limiter = $factory->rateLimiter();
    $ip = Security::clientIp();
    $captchaToken = isset($_POST['g-recaptcha-response']) && is_string($_POST['g-recaptcha-response'])
        ? $_POST['g-recaptcha-response']
        : null;

    if ($limiter->tooMany($ip)) {
        $error = 'Too many sign-in attempts. Try again later.';
    } elseif ($recaptcha !== null && !$recaptcha->verify($captchaToken, $ip)) {
        $limiter->record($ip);
        $error = 'The captcha check failed. Reload the page and try again.';
    } elseif (!AuthConfig::loginMatches($email, $password)) {
        $limiter->record($ip);
        $error = 'Invalid e-mail address or password.';
    } else {
        // Environment credentials have no users row; id 0 marks that identity.
        $limiter->clear($ip);
        Session::login(['id' => 0, 'username' => AuthConfig::accountLogin()]);
        header('Location: dashboard.php', true, 303);
        exit;
    }
}

$ssoLoginUrl = null;
$ssoLogoutUrl = null;
if ($ssoConfigured) {
    $state = bin2hex(random_bytes(24));
    $_SESSION['oauth_state'] = $state;
    $ssoLoginUrl = keycloak_login_url($state);
    $ssoLogoutUrl = keycloak_logout_url(Session::idToken());
}

$ssoError = $_SESSION['sso_error'] ?? null;
unset($_SESSION['sso_error']);

Security::sendHeaders(true);
$view = new View($app->translator, $app->theme, '', APP_NAME, APP_VERSION);
$view->head($view->t('login.title'), 'auth-page');
?>
<div class="auth-shell">
    <div class="auth-card">
        <div class="auth-brand">
            <img src="assets/logo.svg" alt="" width="48" height="48">
            <div>
                <h1><?= $view->e(APP_NAME) ?></h1>
                <p class="muted"><?= $view->e($view->t('app.tagline')) ?></p>
            </div>
        </div>
        <div class="auth-tools">
            <details class="dropdown">
                <summary class="btn btn-ghost btn-sm" aria-label="<?= $view->e($view->t('lang.label')) ?>"><?= $view->e(strtoupper(explode('-', $view->translator()->locale())[0])) ?></summary>
                <div class="dropdown-menu">
                    <?php foreach (Translator::SUPPORTED as $code => $meta): ?>
                        <a href="<?= $view->e($view->localeUrl($code)) ?>" hreflang="<?= $view->e($code) ?>" lang="<?= $view->e($code) ?>" class="<?= $code === $view->translator()->locale() ? 'active' : '' ?>"><?= $view->e($meta['label']) ?></a>
                    <?php endforeach; ?>
                </div>
            </details>
            <div class="theme-switch" role="group" aria-label="<?= $view->e($view->t('theme.label')) ?>">
                <?php foreach (['system', 'light', 'dark'] as $option): ?>
                    <a href="<?= $view->e($view->themeUrl($option)) ?>" class="theme-dot <?= $view->theme()->current() === $option ? 'active' : '' ?>" aria-pressed="<?= $view->theme()->current() === $option ? 'true' : 'false' ?>" title="<?= $view->e($view->t('theme.' . $option)) ?>"><span aria-hidden="true"><?= $option === 'system' ? '◐' : ($option === 'light' ? '☀' : '☾') ?></span></a>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="auth-body">
            <?php $view->flashes(); ?>
            <?php if ($ssoError !== null): ?>
                <?php $view->alert('error', (string) $ssoError); ?>
                <p class="muted small"><?= $view->e($view->t('login.still_signed_in')) ?></p>
                <?php if ($ssoLogoutUrl !== null): ?>
                    <a class="btn btn-danger btn-block" href="<?= $view->e($ssoLogoutUrl) ?>"><?= $view->e($view->t('login.signout_try')) ?></a>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($error !== null): ?><?php $view->alert('error', $error); ?><?php endif; ?>

            <?php if ($ssoLoginUrl !== null): ?>
                <a class="btn btn-primary btn-block" href="<?= $view->e($ssoLoginUrl) ?>"><?= $view->e($view->t('login.sso')) ?></a>
            <?php elseif (AuthConfig::usesAccount()): ?>
                <form method="post" action="index.php" class="stack" id="login-form">
                    <?= $view->csrfField() ?>
                    <label for="email"><?= $view->e($view->t('common.email')) ?></label>
                    <input id="email" type="email" name="email" autocomplete="username" required autofocus>
                    <label for="password"><?= $view->e($view->t('common.password')) ?></label>
                    <input id="password" type="password" name="password" autocomplete="current-password" required>
                    <?php if ($recaptcha !== null): ?>
                        <input type="hidden" name="g-recaptcha-response" id="recaptcha-response" value="">
                    <?php endif; ?>
                    <button type="submit" name="local_login" value="1" class="btn btn-primary btn-block"><?= $view->e($view->t('login.submit')) ?></button>
                </form>
                <?php if ($recaptcha !== null): ?>
                    <script src="https://www.google.com/recaptcha/api.js?render=<?= $view->e($recaptcha->siteKey()) ?>" nonce="<?= $view->e(Security::nonce()) ?>"></script>
                    <script nonce="<?= $view->e(Security::nonce()) ?>">
                    (function () {
                        var form = document.getElementById('login-form');
                        var field = document.getElementById('recaptcha-response');
                        if (!form || !field) { return; }
                        var siteKey = <?= json_encode($recaptcha->siteKey(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
                        form.addEventListener('submit', function (event) {
                            if (field.value !== '') { return; }
                            event.preventDefault();
                            grecaptcha.ready(function () {
                                grecaptcha.execute(siteKey, {action: 'login'}).then(function (token) {
                                    field.value = token;
                                    form.submit();
                                });
                            });
                        });
                    })();
                    </script>
                <?php endif; ?>
            <?php else: ?>
                <?php $view->alert('warning', $view->t('login.no_method')); ?>
            <?php endif; ?>

            <?php if (AuthConfig::usesKeycloak()): ?>
                <p class="muted small auth-note"><?= $view->e($view->t('login.restricted_note')) ?></p>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php $view->footer(); ?>
