<?php
/**
 * AUTH_METHOD configuration matrix.
 *
 * Constants cannot be redefined inside one process, so every scenario runs in a
 * child PHP process started with its own environment. Run with:
 *   php tests/auth_test.php
 */

declare(strict_types=1);

use DomainSolutions\Auth\AuthConfig;
use DomainSolutions\Auth\AuthConfigException;

$root = dirname(__DIR__);

if (($argv[1] ?? '') === '--probe') {
    require $root . '/vendor/autoload.php';
    require_once $root . '/dbconfig.php';

    $assert = 'ok';
    try {
        AuthConfig::assertValid();
    } catch (AuthConfigException $e) {
        $assert = 'threw';
    }

    echo json_encode([
        'method' => AuthConfig::method(),
        'problems' => AuthConfig::problems(),
        'open' => AuthConfig::isOpen(),
        'account' => AuthConfig::usesAccount(),
        'keycloak' => AuthConfig::usesKeycloak(),
        'accounts' => AuthConfig::accounts(),
        'redirect' => KEYCLOAK_REDIRECT_URI,
        'captcha' => AuthConfig::captchaEnabled(),
        'login_ok' => AuthConfig::loginMatches('admin@example.com', 'correct horse battery'),
        'login_case' => AuthConfig::loginMatches(' ADMIN@Example.COM ', 'correct horse battery'),
        'login_bad_password' => AuthConfig::loginMatches('admin@example.com', 'wrong horse battery'),
        'login_bad_login' => AuthConfig::loginMatches('other@example.com', 'correct horse battery'),
        'assert' => $assert,
    ], JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(0);
}

$failures = 0;
$checks = 0;

function check(string $label, bool $condition, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;

    if ($condition) {
        echo "PASS  {$label}\n";
        return;
    }

    $failures++;
    echo "FAIL  {$label}\n";
    if ($detail !== '') {
        echo '      ' . str_replace("\n", "\n      ", $detail) . "\n";
    }
}

/**
 * Run the probe with the given overrides on top of a minimal environment.
 *
 * @param array<string, string> $env
 * @return array{method: string, problems: list<string>, open: bool, account: bool, keycloak: bool, accounts: string, redirect: string, captcha: bool, login_ok: bool, login_case: bool, login_bad_password: bool, login_bad_login: bool, assert: string}
 */
function probe(array $env): array
{
    $base = getenv();
    foreach (array_keys($base) as $name) {
        if (str_starts_with((string) $name, 'AUTH_')
            || str_starts_with((string) $name, 'ACCOUNT_')
            || str_starts_with((string) $name, 'RECAPTCHA_')
            || str_starts_with((string) $name, 'KEYCLOAK_')
            || in_array($name, ['RESTRICT_USERS', 'APP_URL'], true)
        ) {
            unset($base[$name]);
        }
    }
    $base['APP_SECRET'] = 'auth-test-secret-not-for-production';

    $process = proc_open(
        [PHP_BINARY, __FILE__, '--probe'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__),
        array_merge($base, $env)
    );
    if (!is_resource($process)) {
        return ['method' => '', 'problems' => ['could not start child process'], 'open' => false, 'account' => false,
            'keycloak' => false, 'accounts' => '', 'redirect' => '', 'captcha' => false, 'login_ok' => false,
            'login_case' => false, 'login_bad_password' => false, 'login_bad_login' => false, 'assert' => ''];
    }

    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    $decoded = json_decode(trim($stdout), true);
    if (!is_array($decoded)) {
        return ['method' => '', 'problems' => ['unexpected probe output: ' . trim($stdout . ' ' . $stderr)],
            'open' => false, 'account' => false, 'keycloak' => false, 'accounts' => '', 'redirect' => '',
            'captcha' => false, 'login_ok' => false, 'login_case' => false, 'login_bad_password' => false,
            'login_bad_login' => false, 'assert' => ''];
    }

    return $decoded;
}

/**
 * @param list<string> $problems
 */
function hasProblem(array $problems, string $needle): bool
{
    foreach ($problems as $problem) {
        if (str_contains($problem, $needle)) {
            return true;
        }
    }

    return false;
}

function problemList(array $result): string
{
    return $result['problems'] === [] ? '(none)' : implode("\n", $result['problems']);
}

$accountEnv = [
    'AUTH_METHOD' => 'account',
    'ACCOUNT_LOGIN' => 'admin@example.com',
    'ACCOUNT_PASSWORD' => 'correct horse battery',
];

// 1. A complete account configuration is valid and compares the pair.
$result = probe($accountEnv);
check('valid account config has no problems', $result['problems'] === [], problemList($result));
check('account method is detected', $result['method'] === 'account' && $result['account'] === true);
check('assertValid accepts the configuration', $result['assert'] === 'ok');
check('matching credentials sign in', $result['login_ok'] === true);
check('login comparison is case-insensitive and trimmed', $result['login_case'] === true);
check('wrong password is rejected', $result['login_bad_password'] === false);
check('wrong login is rejected', $result['login_bad_login'] === false);
check('captcha stays disabled without keys', $result['captcha'] === false);

// 2. Missing password.
$result = probe(['AUTH_METHOD' => 'account', 'ACCOUNT_LOGIN' => 'admin@example.com']);
check(
    'missing password is rejected',
    hasProblem($result['problems'], 'ACCOUNT_PASSWORD is required') && $result['assert'] === 'threw',
    problemList($result)
);

// 3. Password shorter than the minimum.
$result = probe(['AUTH_METHOD' => 'account', 'ACCOUNT_LOGIN' => 'admin@example.com', 'ACCOUNT_PASSWORD' => 'short']);
check('short password is rejected', hasProblem($result['problems'], 'at least 12 characters'), problemList($result));

// 4. Password equal to the login.
$result = probe(['AUTH_METHOD' => 'account', 'ACCOUNT_LOGIN' => 'admin@example.com', 'ACCOUNT_PASSWORD' => 'admin@example.com']);
check('password equal to login is rejected', hasProblem($result['problems'], 'must differ from ACCOUNT_LOGIN'), problemList($result));

// 5. Login that is not an e-mail address.
$result = probe(['AUTH_METHOD' => 'account', 'ACCOUNT_LOGIN' => 'not-an-email', 'ACCOUNT_PASSWORD' => 'correct horse battery']);
check('non-e-mail login is rejected', hasProblem($result['problems'], 'valid e-mail address'), problemList($result));

// 6. Published default password.
$result = probe(['AUTH_METHOD' => 'account', 'ACCOUNT_LOGIN' => 'admin@example.com', 'ACCOUNT_PASSWORD' => 'changeme']);
check('published default password is rejected', hasProblem($result['problems'], 'published default'), problemList($result));

// 7. Half-configured reCAPTCHA.
$result = probe($accountEnv + ['RECAPTCHA_CLIENTID' => 'site-key']);
check('half-configured captcha is rejected', hasProblem($result['problems'], 'must be set together'), problemList($result));

$result = probe($accountEnv + ['RECAPTCHA_CLIENTID' => 'site-key', 'RECAPTCHA_CLIENTSECRET' => 'secret-key']);
check('complete captcha pair is accepted', $result['problems'] === [] && $result['captcha'] === true, problemList($result));

// 8. Keycloak mode requires every value and derives the callback from APP_URL.
$keycloakEnv = [
    'AUTH_METHOD' => 'keycloak',
    'KEYCLOAK_BASE_URL' => 'https://sso.example.com',
    'KEYCLOAK_REALM' => 'main',
    'KEYCLOAK_CLIENT_ID' => 'domainsolutions',
    'KEYCLOAK_CLIENT_SECRET' => 'client-secret',
    'APP_URL' => 'https://domains.example.com',
];
$result = probe($keycloakEnv);
check('valid keycloak config has no problems', $result['problems'] === [], problemList($result));
check('keycloak method is detected', $result['method'] === 'keycloak' && $result['keycloak'] === true);
check(
    'redirect URI defaults to APP_URL/index.php',
    $result['redirect'] === 'https://domains.example.com/index.php',
    $result['redirect']
);

$result = probe(['AUTH_METHOD' => 'keycloak', 'KEYCLOAK_BASE_URL' => 'https://sso.example.com']);
check('missing keycloak values are reported', hasProblem($result['problems'], 'KEYCLOAK_CLIENT_SECRET is required'), problemList($result));
check('missing APP_URL is reported', hasProblem($result['problems'], 'KEYCLOAK_REDIRECT_URI is empty'), problemList($result));

// 9. Deprecated RESTRICT_USERS alias feeds KEYCLOAK_ACCOUNTS.
$result = probe(['RESTRICT_USERS' => '@corp.example'] + $keycloakEnv);
check('RESTRICT_USERS still populates KEYCLOAK_ACCOUNTS', $result['accounts'] === '@corp.example', $result['accounts']);

$result = probe(['KEYCLOAK_ACCOUNTS' => '@new.example', 'RESTRICT_USERS' => '@old.example'] + $keycloakEnv);
check('KEYCLOAK_ACCOUNTS wins over the alias', $result['accounts'] === '@new.example', $result['accounts']);

// 10. none opens the dashboard and needs no other value.
$result = probe(['AUTH_METHOD' => 'none']);
check('none has no problems', $result['problems'] === [], problemList($result));
check('none is detected as open', $result['open'] === true && $result['assert'] === 'ok');

// 11. Unknown method.
$result = probe(['AUTH_METHOD' => 'password']);
check('unknown method is rejected', hasProblem($result['problems'], 'AUTH_METHOD must be one of'), problemList($result));

echo "\n{$checks} checks, {$failures} failed.\n";
exit($failures === 0 ? 0 : 1);
