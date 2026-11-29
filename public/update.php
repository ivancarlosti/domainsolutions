<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use DomainSolutions\Security\Security;
use DomainSolutions\ServiceFactory;

Security::sendHeaders(false);
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

$hostname = isset($_GET['hostname']) && is_string($_GET['hostname']) ? $_GET['hostname'] : '';
$myip = isset($_GET['myip']) && is_string($_GET['myip']) ? $_GET['myip'] : '';
$password = isset($_SERVER['PHP_AUTH_PW']) && is_string($_SERVER['PHP_AUTH_PW']) ? $_SERVER['PHP_AUTH_PW'] : null;

if ($password === null) {
    $authorization = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? (function_exists('getallheaders') ? (getallheaders()['Authorization'] ?? null) : null);
    if (is_string($authorization) && preg_match('/^Basic\s+(.+)$/i', $authorization, $match)) {
        $decoded = base64_decode($match[1], true);
        if ($decoded !== false && str_contains($decoded, ':')) {
            [, $password] = explode(':', $decoded, 2);
        }
    }
}

$factory = new ServiceFactory($app);
$limiter = $factory->rateLimiter();

if ($password === null || $password === '') {
    if ($limiter->tooMany(Security::clientIp())) {
        http_response_code(429);
        echo 'abuse';
        exit;
    }
    $limiter->record(Security::clientIp());
    http_response_code(401);
    header('WWW-Authenticate: Basic realm="Domain Solutions DDNS"');
    echo 'badauth';
    exit;
}

$service = $factory->ddns();
$result = $service->update($hostname, $myip, $password, Security::clientIp());

http_response_code($result->httpStatus);
if ($result->httpStatus === 401) {
    header('WWW-Authenticate: Basic realm="Domain Solutions DDNS"');
}
echo $result->code;
