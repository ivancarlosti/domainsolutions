<?php
/**
 * Runtime configuration for Domain Solutions.
 *
 * Every value can be supplied either directly as an environment variable or
 * through a Docker secret file by appending `_FILE` to the variable name.
 */

if (!function_exists('ds_env')) {
    function ds_env(string $key, ?string $default = null): ?string
    {
        $file = getenv($key . '_FILE');
        if (is_string($file) && $file !== '') {
            $value = @file_get_contents($file);
            if ($value !== false) {
                return trim($value);
            }
        }

        $value = getenv($key);
        if ($value === false || $value === '') {
            return $default;
        }

        return $value;
    }
}

if (!function_exists('ds_env_bool')) {
    function ds_env_bool(string $key, bool $default = false): bool
    {
        $value = ds_env($key);
        if ($value === null) {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }
}

if (!function_exists('ds_env_int')) {
    function ds_env_int(string $key, int $default): int
    {
        $value = ds_env($key);
        if ($value === null || !is_numeric($value)) {
            return $default;
        }

        return (int) $value;
    }
}

$manifest = @json_decode((string) @file_get_contents(__DIR__ . '/manifest.json'), true);
$manifestVersion = is_array($manifest) && isset($manifest['version']) && is_string($manifest['version'])
    ? $manifest['version']
    : '8.0.0';

define('APP_NAME', ds_env('APP_NAME', 'Domain Solutions'));
define('APP_URL', rtrim((string) ds_env('APP_URL', ''), '/'));
define('APP_VERSION', $manifestVersion);
define('APP_TIMEZONE', ds_env('APP_TIMEZONE', 'UTC'));
define('APP_ENV', ds_env('APP_ENV', 'production'));
define('APP_DEBUG', ds_env_bool('APP_DEBUG', false));
define('APP_SECRET', (string) ds_env('APP_SECRET', ''));

/*
 * Sign-in method: none | account | keycloak.
 *
 * `none` opens the dashboard to everyone (only behind a trusted network or an
 * authenticating proxy), `account` compares the submitted credentials with
 * ACCOUNT_LOGIN/ACCOUNT_PASSWORD and `keycloak` delegates to OpenID Connect.
 * Validation happens in AuthConfig::assertValid() during bootstrap.
 */
define('AUTH_METHOD', strtolower(trim((string) ds_env('AUTH_METHOD', 'account'))));
define('ACCOUNT_LOGIN', strtolower(trim((string) ds_env('ACCOUNT_LOGIN', ''))));
define('ACCOUNT_PASSWORD', (string) ds_env('ACCOUNT_PASSWORD', ''));
define('RECAPTCHA_CLIENTID', (string) ds_env('RECAPTCHA_CLIENTID', ''));
define('RECAPTCHA_CLIENTSECRET', (string) ds_env('RECAPTCHA_CLIENTSECRET', ''));

define('DB_SERVER', ds_env('DB_SERVER', 'localhost'));
define('DB_NAME', ds_env('DB_NAME', ''));
define('DB_USERNAME', ds_env('DB_USERNAME', ''));
define('DB_PASSWORD', (string) ds_env('DB_PASSWORD', ''));

define('KEYCLOAK_BASE_URL', rtrim((string) ds_env('KEYCLOAK_BASE_URL', ''), '/'));
define('KEYCLOAK_REALM', ds_env('KEYCLOAK_REALM', ''));
define('KEYCLOAK_CLIENT_ID', ds_env('KEYCLOAK_CLIENT_ID', ''));
define('KEYCLOAK_CLIENT_SECRET', (string) ds_env('KEYCLOAK_CLIENT_SECRET', ''));
// Defaults to <APP_URL>/index.php, the callback registered in Keycloak.
define('KEYCLOAK_REDIRECT_URI', (string) ds_env(
    'KEYCLOAK_REDIRECT_URI',
    APP_URL !== '' ? APP_URL . '/index.php' : ''
));
// Canonical allow-list name. RESTRICT_USERS is the deprecated alias read when
// KEYCLOAK_ACCOUNTS is empty, so existing deployments keep working.
define('KEYCLOAK_ACCOUNTS', (string) ds_env('KEYCLOAK_ACCOUNTS', (string) ds_env('RESTRICT_USERS', '')));
define('RESTRICT_USERS', KEYCLOAK_ACCOUNTS);

define('SETUP_TOKEN', (string) ds_env('SETUP_TOKEN', ''));
define('DS_AUTO_MIGRATE', ds_env_bool('DS_AUTO_MIGRATE', true));
define('SESSION_COOKIE_SECURE', ds_env_bool('SESSION_COOKIE_SECURE', false));
define('SESSION_IDLE_TIMEOUT', ds_env_int('SESSION_IDLE_TIMEOUT', 7200));
define('TRUSTED_PROXIES', (string) ds_env('TRUSTED_PROXIES', ''));
// Alternative to TRUSTED_PROXIES when the proxy address is not fixed: trust the
// last N hops of X-Forwarded-For. Only safe when the application cannot be
// reached directly; TRUSTED_PROXIES takes precedence when both are set.
define('TRUSTED_PROXY_HOPS', max(0, ds_env_int('TRUSTED_PROXY_HOPS', 0)));
define('LOG_RETENTION_DAYS', ds_env_int('LOG_RETENTION_DAYS', 30));

define('ENOM_UID', (string) ds_env('ENOM_UID', ''));
// ENOM_API_TOKEN is the preferred name: an API token replaces the password in
// the `pw` parameter. ENOM_PW (a password) is still read as a fallback.
define('ENOM_API_TOKEN', (string) ds_env('ENOM_API_TOKEN', ''));
define('ENOM_PW', (string) ds_env('ENOM_PW', ''));
define('ENOM_API_URL', ds_env('ENOM_API_URL', 'https://reseller.enom.com/interface.asp'));
define('OPENSRS_USERNAME', (string) ds_env('OPENSRS_USERNAME', ''));
define('OPENSRS_API_KEY', (string) ds_env('OPENSRS_API_KEY', ''));
// OpenSRS: rr-n1-tor is the live RWI endpoint (requires IP whitelisting);
// horizon.opensrs.net is the test environment and never sees live domains.
define('OPENSRS_API_URL', ds_env('OPENSRS_API_URL', 'https://rr-n1-tor.opensrs.net:55443'));
define('OPENPROVIDER_USERNAME', (string) ds_env('OPENPROVIDER_USERNAME', ''));
define('OPENPROVIDER_PASSWORD', (string) ds_env('OPENPROVIDER_PASSWORD', ''));
define('OPENPROVIDER_API_URL', ds_env('OPENPROVIDER_API_URL', 'https://api.openprovider.eu'));
define('DOMAIN101_API_TOKEN', (string) ds_env('DOMAIN101_API_TOKEN', ''));
define('DOMAIN101_API_URL', ds_env('DOMAIN101_API_URL', 'https://api.101domain.com'));
define('REGISTRAR_TIMEOUT', ds_env_int('REGISTRAR_TIMEOUT', 30));

define('ALERTS_ENABLED', ds_env_bool('ALERTS_ENABLED', false));
define('ALERT_TO', (string) ds_env('ALERT_TO', ''));
define('ALERT_DOMAIN_DAYS', ds_env('ALERT_DOMAIN_DAYS', '30,14,7,3,1'));
define('ALERT_DDNS_SILENT_HOURS', ds_env_int('ALERT_DDNS_SILENT_HOURS', 48));
define('ALERT_REPEAT_HOURS', ds_env_int('ALERT_REPEAT_HOURS', 24));
define('ALERT_EXPIRED_REPEAT_DAYS', ds_env_int('ALERT_EXPIRED_REPEAT_DAYS', 7));

define('SMTP_HOST', (string) ds_env('SMTP_HOST', ''));
define('SMTP_PORT', ds_env_int('SMTP_PORT', 587));
define('SMTP_ENCRYPTION', ds_env('SMTP_ENCRYPTION', 'tls'));
define('SMTP_USERNAME', (string) ds_env('SMTP_USERNAME', ''));
define('SMTP_PASSWORD', (string) ds_env('SMTP_PASSWORD', ''));
define('SMTP_FROM_EMAIL', (string) ds_env('SMTP_FROM_EMAIL', ''));
define('SMTP_FROM_NAME', (string) ds_env('SMTP_FROM_NAME', APP_NAME));
