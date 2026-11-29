<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require_once $root . '/dbconfig.php';

date_default_timezone_set(APP_TIMEZONE);
error_reporting(E_ALL);
ini_set('display_errors', '1');

try {
    \DomainSolutions\Auth\AuthConfig::assertValid();
} catch (\DomainSolutions\Auth\AuthConfigException $e) {
    fwrite(STDERR, 'Domain Solutions is misconfigured: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

$app = \DomainSolutions\App::boot($root);
$db = $app->db;
