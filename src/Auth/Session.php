<?php

declare(strict_types=1);

namespace DomainSolutions\Auth;

use DomainSolutions\Security\Security;

final class Session
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            self::touch();
            return;
        }

        $secure = SESSION_COOKIE_SECURE || Security::isHttps();
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name('DS_SESSION');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        self::enforceMethod();
        self::touch();
    }

    /**
     * Drop sessions issued under a different AUTH_METHOD.
     *
     * Without this a visitor signed in with a local password would keep access
     * after the deployment switched to Keycloak (or to `none`), and a session
     * created before the upgrade carries no method at all.
     */
    private static function enforceMethod(): void
    {
        if (!isset($_SESSION['loggedin'])) {
            return;
        }

        $issued = $_SESSION['auth_method'] ?? null;
        if (is_string($issued) && $issued === AuthConfig::method()) {
            return;
        }

        self::destroy(false);
        $_SESSION['flash'][] = ['type' => 'warning', 'message' => 'The sign-in method changed. Please sign in again.'];
    }

    public static function touch(): void
    {
        if (isset($_SESSION['last_activity']) && (int) $_SESSION['last_activity'] > 0) {
            if (time() - (int) $_SESSION['last_activity'] > SESSION_IDLE_TIMEOUT) {
                self::destroy(true);
                $_SESSION['flash'][] = ['type' => 'warning', 'message' => 'Your session expired. Please sign in again.'];
                $_SESSION['last_activity'] = time();
                return;
            }
        }
        $_SESSION['last_activity'] = time();
    }

    public static function isLoggedIn(): bool
    {
        return isset($_SESSION['loggedin']) && $_SESSION['loggedin'] === true;
    }

    public static function user(): ?array
    {
        if (!self::isLoggedIn()) {
            return null;
        }

        return [
            'id' => (int) ($_SESSION['id'] ?? 0),
            'username' => (string) ($_SESSION['username'] ?? ''),
        ];
    }

    /**
     * @param array{id: int|string, username: string} $user
     */
    public static function login(array $user, ?string $method = null): void
    {
        session_regenerate_id(true);
        $_SESSION['loggedin'] = true;
        $_SESSION['id'] = (int) $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['auth_method'] = $method ?? AuthConfig::method();
        $_SESSION['last_activity'] = time();
    }

    /**
     * Sign in the virtual administrator used when AUTH_METHOD=none.
     *
     * There is no users row: id 0 marks an environment identity and no page
     * stores per-user data, so the dashboard works without a database account.
     */
    public static function loginOpen(): void
    {
        if (self::isLoggedIn() && self::authMethod() === AuthConfig::NONE) {
            return;
        }

        self::login(['id' => 0, 'username' => 'Administrator'], AuthConfig::NONE);
        error_log('[domain-solutions] AUTH_METHOD=none: the dashboard is open to every visitor.');
    }

    public static function authMethod(): ?string
    {
        return isset($_SESSION['auth_method']) && is_string($_SESSION['auth_method'])
            ? $_SESSION['auth_method']
            : null;
    }

    public static function logout(): void
    {
        $idToken = $_SESSION['id_token'] ?? null;
        self::destroy(false);
        if (is_string($idToken)) {
            $_SESSION['id_token'] = $idToken;
        }
    }

    public static function destroy(bool $keepFlashes = false): void
    {
        $flashes = $keepFlashes ? ($_SESSION['flash'] ?? []) : [];
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }
        session_destroy();
        session_start();
        session_regenerate_id(true);
        if ($flashes !== []) {
            $_SESSION['flash'] = $flashes;
        }
        $_SESSION['last_activity'] = time();
    }

    public static function csrfToken(): string
    {
        if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['csrf'];
    }

    public static function validCsrf(?string $token): bool
    {
        return is_string($token) && $token !== '' && isset($_SESSION['csrf'])
            && hash_equals((string) $_SESSION['csrf'], $token);
    }

    public static function requireCsrf(?string $token): void
    {
        if (!self::validCsrf($token)) {
            http_response_code(400);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Invalid CSRF token. Reload the page and try again.';
            exit;
        }
    }

    public static function flash(string $type, string $message): void
    {
        $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
    }

    /**
     * @return list<array{type: string, message: string}>
     */
    public static function flashes(): array
    {
        $flashes = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);

        return is_array($flashes) ? $flashes : [];
    }

    public static function idToken(): ?string
    {
        return isset($_SESSION['id_token']) && is_string($_SESSION['id_token']) ? $_SESSION['id_token'] : null;
    }
}
