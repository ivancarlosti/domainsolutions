<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require_once $root . '/dbconfig.php';

date_default_timezone_set(APP_TIMEZONE);
error_reporting(E_ALL);
ini_set('display_errors', APP_DEBUG ? '1' : '0');
ini_set('log_errors', '1');

try {
    \DomainSolutions\Auth\AuthConfig::assertValid();
    $app = \DomainSolutions\App::boot($root);
    $db = $app->db;
} catch (\Throwable $e) {
    error_log('[domain-solutions] bootstrap failure: ' . $e->getMessage());
    http_response_code(503);

    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'Domain Solutions could not start: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }

    $configError = $e instanceof \DomainSolutions\Auth\AuthConfigException;
    header('Content-Type: text/html; charset=utf-8');
    $name = htmlspecialchars(defined('APP_NAME') ? APP_NAME : 'Domain Solutions', ENT_QUOTES, 'UTF-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>' . $name . ' unavailable</title><style>body{font-family:system-ui,sans-serif;background:#0f172a;color:#e2e8f0;padding:3rem;max-width:48rem;margin:auto}code{background:#1e293b;padding:.2rem .4rem;border-radius:.3rem}</style></head><body>';
    echo '<h1>' . $name . ' is unavailable</h1>';
    if ($configError) {
        // Authentication problems are always shown: they are actionable, contain
        // no secrets and the operator cannot fix them without the message.
        echo '<p>The authentication configuration is invalid.</p>';
        echo '<pre>' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</pre>';
        echo '<p>Fix <code>AUTH_METHOD</code>, <code>ACCOUNT_*</code>, <code>RECAPTCHA_*</code> or <code>KEYCLOAK_*</code> in your environment, then restart.</p>';
    } else {
        echo '<p>The application could not connect to its database or complete migrations.</p>';
        if (defined('APP_DEBUG') && APP_DEBUG) {
            echo '<pre>' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</pre>';
        }
        echo '<p>Check <code>DB_*</code> and migration logs, then reload.</p>';
    }
    echo '</body></html>';
    exit;
}

