<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

\DomainSolutions\Auth\Session::start();
\DomainSolutions\Auth\Preferences::handle();

if (!\DomainSolutions\Auth\Session::isLoggedIn()) {
    header('Location: index.php', true, 303);
    exit;
}

\DomainSolutions\Security\Security::sendHeaders(true);

$user = \DomainSolutions\Auth\Session::user();
$view = new \DomainSolutions\View\View($app->translator, $app->theme, '', APP_NAME, APP_VERSION);
