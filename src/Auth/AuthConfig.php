<?php

declare(strict_types=1);

namespace DomainSolutions\Auth;

/**
 * Reads and validates the AUTH_METHOD family of environment variables.
 *
 * The application supports three mutually exclusive sign-in methods:
 *
 *   none       no sign-in at all; only for trusted networks/proxies
 *   account    one e-mail + password pair taken from the environment
 *   keycloak   OpenID Connect through Keycloak
 *
 * Every value is read once in dbconfig.php as a constant, so this class keeps
 * the rules (length, placeholder rejection, required key pairs) in one place.
 */
final class AuthConfig
{
    public const NONE = 'none';
    public const ACCOUNT = 'account';
    public const KEYCLOAK = 'keycloak';

    public const METHODS = [self::NONE, self::ACCOUNT, self::KEYCLOAK];

    public const MIN_PASSWORD_LENGTH = 12;

    /**
     * Passwords published in this repository, its templates or the screenshot
     * scripts. They must never protect a running instance.
     */
    private const PUBLISHED_PLACEHOLDERS = [
        'admin123',
        'changeme',
        'password',
        'password123',
        'secret',
        'yoursecret',
    ];

    public static function method(): string
    {
        return self::env('AUTH_METHOD', self::ACCOUNT);
    }

    public static function isOpen(): bool
    {
        return self::method() === self::NONE;
    }

    public static function usesAccount(): bool
    {
        return self::method() === self::ACCOUNT;
    }

    public static function usesKeycloak(): bool
    {
        return self::method() === self::KEYCLOAK;
    }

    public static function accountLogin(): string
    {
        return self::env('ACCOUNT_LOGIN');
    }

    public static function accountPassword(): string
    {
        return self::env('ACCOUNT_PASSWORD');
    }

    public static function accountConfigured(): bool
    {
        return self::accountLogin() !== '' && self::accountPassword() !== '';
    }

    /**
     * Compare submitted credentials with the environment pair.
     *
     * Both comparisons always run so the response time does not reveal whether
     * the login or the password was the wrong half.
     */
    public static function loginMatches(string $login, string $password): bool
    {
        $expectedLogin = self::accountLogin();
        $expectedPassword = self::accountPassword();
        if ($expectedLogin === '' || $expectedPassword === '') {
            return false;
        }

        $loginOk = hash_equals($expectedLogin, strtolower(trim($login)));
        $passwordOk = hash_equals($expectedPassword, $password);

        return $loginOk && $passwordOk;
    }

    public static function accounts(): string
    {
        return self::env('KEYCLOAK_ACCOUNTS');
    }

    public static function keycloakConfigured(): bool
    {
        return self::env('KEYCLOAK_BASE_URL') !== ''
            && self::env('KEYCLOAK_REALM') !== ''
            && self::env('KEYCLOAK_CLIENT_ID') !== ''
            && self::env('KEYCLOAK_CLIENT_SECRET') !== ''
            && self::env('KEYCLOAK_REDIRECT_URI') !== '';
    }

    public static function keycloakRedirectUri(): string
    {
        return self::env('KEYCLOAK_REDIRECT_URI');
    }

    public static function captchaEnabled(): bool
    {
        return self::captchaSiteKey() !== '' && self::captchaSecret() !== '';
    }

    public static function captchaSiteKey(): string
    {
        return self::env('RECAPTCHA_CLIENTID');
    }

    public static function captchaSecret(): string
    {
        return self::env('RECAPTCHA_CLIENTSECRET');
    }

    /**
     * Every problem found in the current configuration.
     *
     * @return list<string>
     */
    public static function problems(): array
    {
        $problems = [];
        $method = self::method();

        if (!in_array($method, self::METHODS, true)) {
            $problems[] = sprintf(
                'AUTH_METHOD must be one of %s (got "%s").',
                implode(', ', self::METHODS),
                $method
            );
        }

        if ($method === self::ACCOUNT) {
            array_push($problems, ...self::accountProblems());
            array_push($problems, ...self::captchaProblems());
        }

        if ($method === self::KEYCLOAK) {
            array_push($problems, ...self::keycloakProblems());
        }

        return $problems;
    }

    /**
     * @throws AuthConfigException when the configuration cannot be used
     */
    public static function assertValid(): void
    {
        $problems = self::problems();
        if ($problems === []) {
            return;
        }

        error_log('[domain-solutions] invalid authentication configuration: ' . implode(' ', $problems));

        throw new AuthConfigException(implode(' ', $problems));
    }

    /**
     * @return list<string>
     */
    private static function accountProblems(): array
    {
        $problems = [];
        $login = self::accountLogin();
        $password = self::accountPassword();

        if ($login === '') {
            $problems[] = 'ACCOUNT_LOGIN is required when AUTH_METHOD=account.';
        } elseif (filter_var($login, FILTER_VALIDATE_EMAIL) === false) {
            $problems[] = 'ACCOUNT_LOGIN must be a valid e-mail address.';
        }

        if ($password === '') {
            $problems[] = 'ACCOUNT_PASSWORD is required when AUTH_METHOD=account.';
        } else {
            if (strlen($password) < self::MIN_PASSWORD_LENGTH) {
                $problems[] = sprintf(
                    'ACCOUNT_PASSWORD must have at least %d characters.',
                    self::MIN_PASSWORD_LENGTH
                );
            }
            if (in_array(strtolower($password), self::PUBLISHED_PLACEHOLDERS, true)) {
                $problems[] = 'ACCOUNT_PASSWORD is a published default and must be changed.';
            }
            if ($login !== '' && hash_equals($login, strtolower($password))) {
                $problems[] = 'ACCOUNT_PASSWORD must differ from ACCOUNT_LOGIN.';
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private static function captchaProblems(): array
    {
        $siteKey = self::captchaSiteKey();
        $secret = self::captchaSecret();

        if ($siteKey === '' && $secret === '') {
            return [];
        }

        if ($siteKey === '' || $secret === '') {
            return [
                'RECAPTCHA_CLIENTID and RECAPTCHA_CLIENTSECRET must be set together, or both left empty to disable the captcha.',
            ];
        }

        if (in_array(strtolower($secret), self::PUBLISHED_PLACEHOLDERS, true)) {
            return ['RECAPTCHA_CLIENTSECRET is a published default and must be changed.'];
        }

        return [];
    }

    /**
     * @return list<string>
     */
    private static function keycloakProblems(): array
    {
        $problems = [];

        foreach (['KEYCLOAK_BASE_URL', 'KEYCLOAK_REALM', 'KEYCLOAK_CLIENT_ID', 'KEYCLOAK_CLIENT_SECRET'] as $name) {
            if (self::env($name) === '') {
                $problems[] = sprintf('%s is required when AUTH_METHOD=keycloak.', $name);
            }
        }

        if (self::env('KEYCLOAK_REDIRECT_URI') === '') {
            $problems[] = 'KEYCLOAK_REDIRECT_URI is empty and could not be derived; set APP_URL or the redirect URI explicitly.';
        }

        return $problems;
    }

    private static function env(string $name, string $default = ''): string
    {
        if (!defined($name)) {
            return $default;
        }

        $value = constant($name);

        return is_string($value) ? $value : (string) $value;
    }
}
