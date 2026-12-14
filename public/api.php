<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use DomainSolutions\Security\Security;
use DomainSolutions\ServiceFactory;

Security::sendHeaders(false);

$factory = new ServiceFactory($app);
$router = $factory->apiRouter();

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

$path = '';
if (isset($_GET['path']) && is_string($_GET['path']) && str_starts_with($_GET['path'], '/')) {
    $path = $_GET['path'];
} else {
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/api/v1/meta');
    $parsed = parse_url($uri, PHP_URL_PATH);
    $path = is_string($parsed) && $parsed !== '' ? $parsed : '/api/v1/meta';
}

$headers = [];
foreach ($_SERVER as $key => $value) {
    if (is_string($value) && str_starts_with($key, 'HTTP_')) {
        $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
    }
}
$clientIp = Security::clientIp();

$result = $router->handle($method, $path, $headers, $clientIp);

http_response_code($result->status);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
foreach ($result->headers as $name => $value) {
    header($name . ': ' . $value);
}
echo $result->json();
