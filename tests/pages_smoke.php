<?php

declare(strict_types=1);

// Smoke check: renders an admin page with AUTH_METHOD=none and fails when the
// markup is missing, a PHP warning leaks into the output or a form action does
// not reach the database.
//
// Usage: php tests/pages_smoke.php [tools.php|manage_api.php|dashboard.php] [get|post]
$page = $argv[1] ?? 'tools.php';
$mode = $argv[2] ?? 'get';
$allowed = ['tools.php', 'manage_api.php', 'dashboard.php', 'registrars.php', 'settings.php'];
if (!in_array($page, $allowed, true)) {
    fwrite(STDERR, "Unknown page {$page}\n");
    exit(2);
}
if (!in_array($mode, ['get', 'post'], true)) {
    fwrite(STDERR, "Unknown mode {$mode}\n");
    exit(2);
}

require_once __DIR__ . '/../public/bootstrap.php';

$_SERVER['REQUEST_METHOD'] = strtoupper($mode);
$_SERVER['REQUEST_URI'] = '/' . $page;
$_SERVER['SCRIPT_NAME'] = '/' . $page;
$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
$_GET = [];
$_POST = [];

session_name('DS_SESSION');
session_start();
$_SESSION['csrf'] = bin2hex(random_bytes(16));
session_write_close();

if ($mode === 'post') {
    $_POST['csrf'] = $_SESSION['csrf'];
    if ($page === 'tools.php') {
        // A scheme-prefixed target is rejected before any network call.
        $_POST['tool'] = 'dig';
        $_POST['params'] = ['target' => 'https://example.com/path', 'type' => 'A'];
    }
    if ($page === 'manage_api.php') {
        // Idempotent: remove leftovers from an interrupted earlier run.
        $GLOBALS['app']->db->execute('DELETE FROM api_keys WHERE label = ?', ['Smoke key']);
        $_POST['create_key'] = '1';
        $_POST['label'] = 'Smoke key';
        $_POST['allowed_ips'] = '203.0.113.0/24';
    }
}

if ($mode === 'post' && $page === 'manage_api.php') {
    // manage_api.php redirects after POST, so the assertions run at shutdown.
    register_shutdown_function(static function (): void {
        global $app;
        $problems = [];
        $secret = $_SESSION['api_new_secret'] ?? null;
        if (!is_string($secret) || preg_match('/^ds_[a-f0-9]{48}$/', $secret) !== 1) {
            $problems[] = 'the new secret was not stored in the session';
        }
        $created = (int) ($app->db->scalar('SELECT COUNT(*) FROM api_keys WHERE label = ?', ['Smoke key']) ?? 0);
        if ($created !== 1) {
            $problems[] = 'the key row was not created';
        }
        $flash = $_SESSION['flash'][0] ?? [];
        if (($flash['type'] ?? '') !== 'success') {
            $problems[] = 'no success message was queued';
        }
        $app->db->execute('DELETE FROM api_keys WHERE label = ?', ['Smoke key']);

        if ($problems !== []) {
            fwrite(STDERR, 'FAIL  manage_api.php (post): ' . implode('; ', $problems) . "\n");
            exit(1);
        }

        echo "PASS  manage_api.php creates a key and redirects\n";
    });

    require __DIR__ . '/../public/' . $page;
    exit(0);
}

ob_start();
require __DIR__ . '/../public/' . $page;
$html = (string) ob_get_clean();

$failures = [];
if (!str_contains($html, '</html>')) {
    $failures[] = 'page did not render a full document';
}
if (preg_match('/(Warning|Notice|Deprecated|Fatal error|Parse error):/', $html) === 1) {
    $failures[] = 'PHP diagnostics leaked into the markup';
}
if ($mode === 'post' && $page === 'tools.php' && !str_contains($html, 'invalid_target')) {
    $failures[] = 'the invalid target was not reported';
}
if (strlen($html) < 2000) {
    $failures[] = 'page output is suspiciously small (' . strlen($html) . ' bytes)';
}

if ($failures !== []) {
    fwrite(STDERR, 'FAIL  ' . $page . ' (' . $mode . '): ' . implode('; ', $failures) . "\n");
    exit(1);
}

echo 'PASS  ' . $page . ' renders (' . strlen($html) . " bytes)\n";
