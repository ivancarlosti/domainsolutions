<?php

declare(strict_types=1);

namespace DomainSolutions\Auth;

use DomainSolutions\I18n\Translator;
use DomainSolutions\Security\Security;
use DomainSolutions\Theme\Theme;

final class Preferences
{
    public static function handle(): void
    {
        if (!isset($_GET['lang']) && !isset($_GET['theme'])) {
            return;
        }

        $query = $_GET;
        if (isset($_GET['lang']) && is_string($_GET['lang']) && isset(Translator::SUPPORTED[$_GET['lang']])) {
            self::cookie(Theme::LOCALE_COOKIE, $_GET['lang']);
        }
        unset($query['lang']);

        if (isset($_GET['theme']) && is_string($_GET['theme']) && Theme::isValid($_GET['theme'])) {
            self::cookie(Theme::COOKIE, $_GET['theme']);
        }
        unset($query['theme']);

        $path = parse_url($_SERVER['REQUEST_URI'] ?? 'index.php', PHP_URL_PATH) ?: 'index.php';
        $location = $path . ($query !== [] ? '?' . http_build_query($query) : '');
        header('Location: ' . $location, true, 303);
        exit;
    }

    private static function cookie(string $name, string $value): void
    {
        setcookie($name, $value, [
            'expires' => time() + 31536000,
            'path' => '/',
            'secure' => SESSION_COOKIE_SECURE || Security::isHttps(),
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
    }
}
