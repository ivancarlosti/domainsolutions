<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

\DomainSolutions\Security\Security::sendHeaders(false);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$checks = [
    'status' => 'ok',
    'app' => APP_NAME,
    'version' => APP_VERSION,
    'php' => PHP_VERSION,
    'database' => 'ok',
    'migrations' => 0,
    'time' => gmdate('c'),
];

try {
    $checks['database'] = ((int) $app->db->scalar('SELECT 1')) === 1 ? 'ok' : 'error';
    $checks['migrations'] = (int) $app->db->scalar('SELECT COUNT(*) FROM schema_migrations');
} catch (\Throwable $e) {
    $checks['status'] = 'error';
    $checks['database'] = 'error';
    http_response_code(503);
}

echo json_encode($checks, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
