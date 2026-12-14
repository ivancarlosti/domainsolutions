<?php

declare(strict_types=1);

require __DIR__ . '/auth.php';

use DomainSolutions\Alert\MailerFactory;
use DomainSolutions\Auth\Session;
use DomainSolutions\I18n\Translator;
use DomainSolutions\Security\Crypto;
use DomainSolutions\ServiceFactory;
use DomainSolutions\Theme\Theme;

$settings = $app->settings;
$factory = new ServiceFactory($app);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Session::requireCsrf($_POST['csrf'] ?? null);

    if (isset($_POST['save_general'])) {
        $locale = (string) ($_POST['default_locale'] ?? 'en-US');
        $theme = (string) ($_POST['default_theme'] ?? 'system');
        if (!isset(Translator::SUPPORTED[$locale])) {
            $error = $view->t('settings.invalid_locale');
        } elseif (!Theme::isValid($theme)) {
            $error = $view->t('settings.invalid_theme');
        } else {
            $settings->set('default_locale', $locale);
            $settings->set('default_theme', $theme);
            $settings->forget();
            Session::flash('success', $view->t('settings.saved'));
            header('Location: settings.php', true, 303);
            exit;
        }
    }

    if (isset($_POST['save_registrar_sync'])) {
        $enabled = isset($_POST['registrar_sync_enabled']) ? '1' : '0';
        $hours = filter_var(
            $_POST['registrar_sync_interval_hours'] ?? '',
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 720]]
        );
        $rdapDelay = filter_var(
            $_POST['registrar_rdap_delay_seconds'] ?? '',
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 300]]
        );
        if ($hours === false) {
            $error = $view->t('settings.registrar_sync_invalid');
        } elseif ($rdapDelay === false) {
            $error = $view->t('settings.registrar_rdap_delay_invalid');
        } else {
            $settings->set('registrar_sync_enabled', $enabled);
            $settings->set('registrar_sync_interval_hours', (string) $hours);
            $settings->set('registrar_rdap_delay_seconds', (string) $rdapDelay);
            $settings->forget();
            Session::flash('success', $view->t('settings.saved'));
            header('Location: settings.php', true, 303);
            exit;
        }
    }

    if (isset($_POST['save_rdap'])) {
        $maxConcurrency = filter_var(
            $_POST['rdap_max_concurrency'] ?? '',
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 10]]
        );
        $queueWait = filter_var(
            $_POST['rdap_queue_wait_ms'] ?? '',
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0, 'max_range' => 5000]]
        );
        $cacheTtl = filter_var(
            $_POST['rdap_cache_ttl_seconds'] ?? '',
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0, 'max_range' => 86400]]
        );
        $timeout = filter_var(
            $_POST['rdap_timeout_seconds'] ?? '',
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 60]]
        );
        if ($maxConcurrency === false || $queueWait === false || $cacheTtl === false || $timeout === false) {
            $error = $view->t('settings.rdap_invalid');
        } else {
            $settings->set('rdap_max_concurrency', (string) $maxConcurrency);
            $settings->set('rdap_queue_wait_ms', (string) $queueWait);
            $settings->set('rdap_cache_ttl_seconds', (string) $cacheTtl);
            $settings->set('rdap_timeout_seconds', (string) $timeout);
            $settings->forget();
            Session::flash('success', $view->t('settings.saved'));
            header('Location: settings.php', true, 303);
            exit;
        }
    }

    if (isset($_POST['save_alerts'])) {
        $enabled = isset($_POST['alerts_enabled']) ? '1' : '0';
        $recipients = trim((string) ($_POST['alert_recipients'] ?? ''));
        $emails = [];
        foreach (preg_split('/[\s,;]+/', $recipients, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $candidate) {
            if (preg_match('/[^<>\s]+@[^<>\s]+/', $candidate, $match) === 1 && filter_var($match[0], FILTER_VALIDATE_EMAIL)) {
                $emails[] = $match[0];
            }
        }
        $thresholds = array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,;]+/', (string) ($_POST['alert_domain_days'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: []), static fn (int $d): bool => $d > 0 && $d <= 3650)));
        rsort($thresholds);
        $silent = (int) ($_POST['alert_ddns_silent_hours'] ?? 0);
        $repeat = (int) ($_POST['alert_repeat_hours'] ?? 0);
        $expired = (int) ($_POST['alert_expired_repeat_days'] ?? 0);

        if ($enabled === '1' && $emails === [] && ALERT_TO === '') {
            $error = $view->t('settings.recipients_required');
        } elseif ($thresholds === []) {
            $error = $view->t('settings.thresholds_invalid');
        } elseif ($silent < 1 || $silent > 8760 || $repeat < 1 || $repeat > 8760 || $expired < 1 || $expired > 3650) {
            $error = $view->t('settings.intervals_invalid');
        } else {
            $settings->set('alerts_enabled', $enabled);
            $settings->set('alert_recipients', implode(',', $emails));
            $settings->set('alert_domain_days', implode(',', $thresholds));
            $settings->set('alert_ddns_silent_hours', (string) $silent);
            $settings->set('alert_repeat_hours', (string) $repeat);
            $settings->set('alert_expired_repeat_days', (string) $expired);
            $settings->forget();
            Session::flash('success', $view->t('settings.saved'));
            header('Location: settings.php', true, 303);
            exit;
        }
    }

    if (isset($_POST['save_smtp'])) {
        $host = trim((string) ($_POST['smtp_host'] ?? ''));
        $port = (int) ($_POST['smtp_port'] ?? 0);
        $encryption = (string) ($_POST['smtp_encryption'] ?? 'tls');
        $username = trim((string) ($_POST['smtp_username'] ?? ''));
        $password = (string) ($_POST['smtp_password'] ?? '');
        $fromEmail = trim((string) ($_POST['smtp_from_email'] ?? ''));
        $fromName = trim((string) ($_POST['smtp_from_name'] ?? ''));
        $clearPassword = isset($_POST['clear_smtp_password']);

        if ($port < 1 || $port > 65535) {
            $error = $view->t('settings.port_invalid');
        } elseif (!in_array($encryption, ['tls', 'ssl', 'none'], true)) {
            $error = $view->t('settings.encryption_invalid');
        } elseif ($fromEmail !== '' && !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            $error = $view->t('settings.from_invalid');
        } elseif ($password !== '' && !Crypto::isConfigured()) {
            $error = $view->t('settings.secret_required');
        } else {
            try {
                $settings->set('smtp_host', $host);
                $settings->set('smtp_port', (string) $port);
                $settings->set('smtp_encryption', $encryption);
                $settings->set('smtp_username', $username);
                $settings->set('smtp_from_email', $fromEmail);
                $settings->set('smtp_from_name', $fromName);
                if ($clearPassword) {
                    $settings->setSecret('smtp_password', '');
                } elseif ($password !== '') {
                    $settings->setSecret('smtp_password', $password);
                }
                $settings->forget();
                Session::flash('success', $view->t('settings.saved'));
                header('Location: settings.php', true, 303);
                exit;
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
        }
    }

    if (isset($_POST['test_email'])) {
        $to = trim((string) ($_POST['test_email_address'] ?? ''));
        $result = $factory->alerts()->sendTest($to);
        Session::flash($result['ok'] ? 'success' : 'error', $result['message']);
        header('Location: settings.php', true, 303);
        exit;
    }
}

$smtpConfigured = MailerFactory::isConfigured($settings);
$smtpSecret = $settings->secret('smtp_password');
$migrationCount = (int) ($app->db->scalar('SELECT COUNT(*) FROM schema_migrations') ?? 0);
$registrarMeta = $factory->registrarPool()->metadata();

$view->head($view->t('settings.title'), 'app-page');
$view->nav('settings', $user);
?>
<main class="container">
<?php
$view->pageHeader($view->t('settings.title'), $view->t('settings.subtitle'));
$view->flashes();
if (isset($error)) {
    $view->alert('error', $error);
}
if (!Crypto::isConfigured()) {
    $view->alert('warning', $view->t('settings.secret_required'));
}
?>


<div class="grid-two">
    <section class="card">
        <div class="card-header"><h2><?= $view->e($view->t('settings.general')) ?></h2></div>
        <form method="post" action="settings.php" class="stack">
            <?= $view->csrfField() ?>
            <label for="default_locale"><?= $view->e($view->t('settings.default_locale')) ?></label>
            <select id="default_locale" name="default_locale">
                <?php foreach (Translator::SUPPORTED as $code => $meta): ?>
                    <option value="<?= $view->e($code) ?>" <?= $settings->get('default_locale', 'en-US') === $code ? 'selected' : '' ?>><?= $view->e($meta['label']) ?> (<?= $view->e($code) ?>)</option>
                <?php endforeach; ?>
            </select>
            <label for="default_theme"><?= $view->e($view->t('settings.default_theme')) ?></label>
            <select id="default_theme" name="default_theme">
                <?php foreach (Theme::VALUES as $option): ?>
                    <option value="<?= $view->e($option) ?>" <?= $settings->get('default_theme', 'system') === $option ? 'selected' : '' ?>><?= $view->e($view->t('theme.' . $option)) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" name="save_general" value="1" class="btn btn-primary"><?= $view->e($view->t('common.save')) ?></button>
        </form>
        <p class="muted small"><?= $view->e($view->t('settings.personal_note')) ?></p>
    </section>

    <section class="card">
        <div class="card-header"><h2><?= $view->e($view->t('settings.alerts')) ?></h2></div>
        <form method="post" action="settings.php" class="stack">
            <?= $view->csrfField() ?>
            <label class="checkbox-row"><input type="checkbox" name="alerts_enabled" value="1" <?= $settings->bool('alerts_enabled', ALERTS_ENABLED) ? 'checked' : '' ?>> <?= $view->e($view->t('settings.alerts_enabled')) ?></label>
            <label for="alert_recipients"><?= $view->e($view->t('settings.recipients')) ?></label>
            <textarea id="alert_recipients" name="alert_recipients" rows="2" placeholder="ops@example.com, admin@example.com"><?= $view->e($settings->get('alert_recipients', '') ?? '') ?></textarea>
            <label for="alert_domain_days"><?= $view->e($view->t('settings.domain_days')) ?></label>
            <input id="alert_domain_days" name="alert_domain_days" value="<?= $view->e($settings->get('alert_domain_days', '30,14,7,3,1') ?? '') ?>">
            <p class="muted small"><?= $view->e($view->t('settings.domain_days_help')) ?></p>
            <div class="inline-fields">
                <div><label for="alert_ddns_silent_hours"><?= $view->e($view->t('settings.silent_hours')) ?></label><input id="alert_ddns_silent_hours" type="number" name="alert_ddns_silent_hours" min="1" value="<?= $view->e((string) $settings->int('alert_ddns_silent_hours', ALERT_DDNS_SILENT_HOURS)) ?>"></div>
                <div><label for="alert_repeat_hours"><?= $view->e($view->t('settings.repeat_hours')) ?></label><input id="alert_repeat_hours" type="number" name="alert_repeat_hours" min="1" value="<?= $view->e((string) $settings->int('alert_repeat_hours', ALERT_REPEAT_HOURS)) ?>"></div>
                <div><label for="alert_expired_repeat_days"><?= $view->e($view->t('settings.expired_repeat_days')) ?></label><input id="alert_expired_repeat_days" type="number" name="alert_expired_repeat_days" min="1" value="<?= $view->e((string) $settings->int('alert_expired_repeat_days', ALERT_EXPIRED_REPEAT_DAYS)) ?>"></div>
            </div>
            <button type="submit" name="save_alerts" value="1" class="btn btn-primary"><?= $view->e($view->t('common.save')) ?></button>
        </form>
    </section>
</div>


<section class="card">
    <div class="card-header">
        <h2><?= $view->e($view->t('settings.smtp')) ?></h2>
        <?= $smtpConfigured ? $view->badge($view->t('settings.smtp_ready'), 'success') : $view->badge($view->t('settings.smtp_incomplete'), 'warning') ?>
    </div>
    <form method="post" action="settings.php" class="grid-form">
        <?= $view->csrfField() ?>
        <div><label for="smtp_host"><?= $view->e($view->t('settings.smtp_host')) ?></label><input id="smtp_host" name="smtp_host" value="<?= $view->e($settings->get('smtp_host', '') ?? '') ?>" placeholder="smtp.example.com"></div>
        <div><label for="smtp_port"><?= $view->e($view->t('settings.smtp_port')) ?></label><input id="smtp_port" type="number" name="smtp_port" min="1" max="65535" value="<?= $view->e((string) $settings->int('smtp_port', SMTP_PORT)) ?>"></div>
        <div>
            <label for="smtp_encryption"><?= $view->e($view->t('settings.smtp_encryption')) ?></label>
            <select id="smtp_encryption" name="smtp_encryption">
                <?php foreach (['tls' => 'STARTTLS', 'ssl' => 'SSL/TLS', 'none' => $view->t('settings.none')] as $value => $label): ?>
                    <option value="<?= $view->e($value) ?>" <?= $settings->get('smtp_encryption', 'tls') === $value ? 'selected' : '' ?>><?= $view->e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div><label for="smtp_username"><?= $view->e($view->t('settings.smtp_username')) ?></label><input id="smtp_username" name="smtp_username" value="<?= $view->e($settings->get('smtp_username', '') ?? '') ?>" autocomplete="off"></div>
        <div>
            <label for="smtp_password"><?= $view->e($view->t('settings.smtp_password')) ?></label>
            <input id="smtp_password" type="password" name="smtp_password" autocomplete="new-password" placeholder="<?= $view->e($smtpSecret !== null && $smtpSecret !== '' ? $view->t('settings.password_keep') : '') ?>">
            <label class="checkbox-row small"><input type="checkbox" name="clear_smtp_password" value="1"> <?= $view->e($view->t('settings.clear_password')) ?></label>
        </div>
        <div><label for="smtp_from_email"><?= $view->e($view->t('settings.smtp_from_email')) ?></label><input id="smtp_from_email" type="email" name="smtp_from_email" value="<?= $view->e($settings->get('smtp_from_email', '') ?? '') ?>" placeholder="alerts@example.com"></div>
        <div><label for="smtp_from_name"><?= $view->e($view->t('settings.smtp_from_name')) ?></label><input id="smtp_from_name" name="smtp_from_name" value="<?= $view->e($settings->get('smtp_from_name', APP_NAME) ?? APP_NAME) ?>"></div>
        <div class="form-actions"><button type="submit" name="save_smtp" value="1" class="btn btn-primary"><?= $view->e($view->t('common.save')) ?></button></div>
    </form>
    <p class="muted small"><?= $view->e($view->t('settings.smtp_help')) ?></p>
    <form method="post" action="settings.php" class="inline-fields">
        <?= $view->csrfField() ?>
        <input type="email" name="test_email_address" placeholder="<?= $view->e($view->t('common.email')) ?>" required>
        <button type="submit" name="test_email" value="1" class="btn"><?= $view->e($view->t('settings.send_test')) ?></button>
    </form>
</section>


<section class="card">
    <div class="card-header"><h2><?= $view->e($view->t('settings.rdap')) ?></h2></div>
    <form method="post" action="settings.php" class="grid-form">
        <?= $view->csrfField() ?>
        <div>
            <label for="rdap_max_concurrency"><?= $view->e($view->t('settings.rdap_max_concurrency')) ?></label>
            <input id="rdap_max_concurrency" type="number" name="rdap_max_concurrency" min="1" max="10" value="<?= $view->e((string) $settings->int('rdap_max_concurrency', \DomainSolutions\Tools\RdapClient::DEFAULT_MAX_CONCURRENCY)) ?>" required>
            <p class="field-hint"><?= $view->e($view->t('settings.rdap_max_concurrency_help')) ?></p>
        </div>
        <div>
            <label for="rdap_queue_wait_ms"><?= $view->e($view->t('settings.rdap_queue_wait_ms')) ?></label>
            <input id="rdap_queue_wait_ms" type="number" name="rdap_queue_wait_ms" min="0" max="5000" value="<?= $view->e((string) $settings->int('rdap_queue_wait_ms', \DomainSolutions\Tools\RdapClient::DEFAULT_QUEUE_WAIT_MS)) ?>" required>
            <p class="field-hint"><?= $view->e($view->t('settings.rdap_queue_wait_ms_help')) ?></p>
        </div>
        <div>
            <label for="rdap_cache_ttl_seconds"><?= $view->e($view->t('settings.rdap_cache_ttl_seconds')) ?></label>
            <input id="rdap_cache_ttl_seconds" type="number" name="rdap_cache_ttl_seconds" min="0" max="86400" value="<?= $view->e((string) $settings->int('rdap_cache_ttl_seconds', \DomainSolutions\Tools\RdapClient::DEFAULT_CACHE_TTL_SECONDS)) ?>" required>
            <p class="field-hint"><?= $view->e($view->t('settings.rdap_cache_ttl_seconds_help')) ?></p>
        </div>
        <div>
            <label for="rdap_timeout_seconds"><?= $view->e($view->t('settings.rdap_timeout_seconds')) ?></label>
            <input id="rdap_timeout_seconds" type="number" name="rdap_timeout_seconds" min="1" max="60" value="<?= $view->e((string) $settings->int('rdap_timeout_seconds', \DomainSolutions\Tools\RdapClient::DEFAULT_TIMEOUT_SECONDS)) ?>" required>
            <p class="field-hint"><?= $view->e($view->t('settings.rdap_timeout_seconds_help')) ?></p>
        </div>
        <div class="form-actions">
            <button type="submit" name="save_rdap" value="1" class="btn btn-primary"><?= $view->e($view->t('common.save')) ?></button>
        </div>
    </form>
    <p class="muted small"><?= $view->e($view->t('settings.rdap_help')) ?></p>
</section>

<section class="card">
    <div class="card-header"><h2><?= $view->e($view->t('settings.registrar_sync')) ?></h2></div>
    <form method="post" action="settings.php" class="grid-form">
        <?= $view->csrfField() ?>
        <div>
            <label class="checkbox-row">
                <input type="checkbox" name="registrar_sync_enabled" value="1" <?= $settings->bool('registrar_sync_enabled', false) ? 'checked' : '' ?>>
                <?= $view->e($view->t('settings.registrar_sync_enabled')) ?>
            </label>
            <p class="field-hint"><?= $view->e($view->t('settings.registrar_sync_help')) ?></p>
        </div>
        <div>
            <label for="registrar_sync_interval_hours"><?= $view->e($view->t('settings.registrar_sync_interval')) ?></label>
            <input id="registrar_sync_interval_hours" type="number" name="registrar_sync_interval_hours" min="1" max="720" value="<?= $view->e((string) $settings->int('registrar_sync_interval_hours', 24)) ?>" required>
            <p class="field-hint"><?= $view->e($view->t('settings.registrar_sync_interval_help')) ?></p>
        </div>
        <div>
            <label for="registrar_rdap_delay_seconds"><?= $view->e($view->t('settings.registrar_rdap_delay')) ?></label>
            <input id="registrar_rdap_delay_seconds" type="number" name="registrar_rdap_delay_seconds" min="1" max="300" value="<?= $view->e((string) $settings->int('registrar_rdap_delay_seconds', 5)) ?>" required>
            <p class="field-hint"><?= $view->e($view->t('settings.registrar_rdap_delay_help')) ?></p>
        </div>
        <div class="form-actions">
            <button type="submit" name="save_registrar_sync" value="1" class="btn btn-primary"><?= $view->e($view->t('common.save')) ?></button>
        </div>
    </form>
    <p class="muted small"><?= $view->e($view->t('settings.registrar_sync_cron')) ?></p>
</section>

<div class="grid-two">
    <section class="card">
        <div class="card-header"><h2><?= $view->e($view->t('settings.registrars')) ?></h2></div>
        <p class="muted small"><?= $view->e($view->t('settings.registrars_help')) ?></p>
        <dl class="detail-list">
            <?php foreach ($registrarMeta as $provider): ?>
                <?php if (!empty($provider['manual'])) { continue; } ?>
                <dt><?= $view->e($view->providerName($provider['id'])) ?><?php if ($provider['beta']): ?> <?= $view->badge($view->t('registrars.beta'), 'warning') ?><?php endif; ?></dt>
                <dd><?= $provider['configured'] ? $view->badge($view->t('registrars.configured'), 'success') : $view->badge($view->t('registrars.not_configured'), 'neutral') ?></dd>
            <?php endforeach; ?>
        </dl>
        <p class="muted small"><?= $view->e($view->t('settings.registrars_manual_note')) ?></p>
        <p class="muted small mono">ENOM_UID, ENOM_API_TOKEN, OPENSRS_USERNAME, OPENSRS_API_KEY, OPENPROVIDER_USERNAME, OPENPROVIDER_PASSWORD, DOMAIN101_API_TOKEN, AWS_REGISTRAR_ACCESS_KEY_ID, AWS_REGISTRAR_SECRET_ACCESS_KEY, AWS_REGISTRAR_SESSION_TOKEN, AWS_REGISTRAR_USE_DDNS_CREDENTIALS, AWS_REGISTRAR_USE_DEFAULT_CREDENTIALS</p>
    </section>

    <section class="card">
        <div class="card-header"><h2><?= $view->e($view->t('settings.about')) ?></h2></div>
        <dl class="detail-list">
            <dt><?= $view->e($view->t('settings.app_version')) ?></dt><dd><?= $view->e(APP_VERSION) ?></dd>
            <dt><?= $view->e($view->t('settings.php_version')) ?></dt><dd class="mono"><?= $view->e(PHP_VERSION) ?></dd>
            <dt><?= $view->e($view->t('settings.timezone')) ?></dt><dd class="mono"><?= $view->e(APP_TIMEZONE) ?></dd>
            <dt><?= $view->e($view->t('settings.environment')) ?></dt><dd class="mono"><?= $view->e(APP_ENV) ?></dd>
            <dt><?= $view->e($view->t('settings.migrations')) ?></dt><dd><?= $view->e((string) $migrationCount) ?></dd>
            <dt><?= $view->e($view->t('settings.encryption')) ?></dt><dd><?= Crypto::isConfigured() ? $view->badge($view->t('common.yes'), 'success') : $view->badge($view->t('common.no'), 'danger') ?></dd>
            <dt><?= $view->e($view->t('settings.setup_token')) ?></dt><dd><?= SETUP_TOKEN !== '' ? $view->badge($view->t('common.yes'), 'success') : $view->badge($view->t('common.no'), 'warning') ?></dd>
        </dl>
        <p><a class="btn btn-sm" href="health.php" target="_blank" rel="noopener"><?= $view->e($view->t('settings.health')) ?></a></p>
    </section>
</div>
</main>
<?php $view->footer(); ?>

