<?php
declare(strict_types=1);
/** Phase 4J default-off contract. NEVER contacts a database or provider. */
// Retain CLI output until all response headers have been exercised.
ob_start();
$root = dirname(__DIR__);
define('APP_ROOT', $root);
require_once $root . '/app/autoload.php';

$keys = ['ECOLOT_TEST_STAFF_ACTIVATION','ECOLOT_STAFF_ACTIVATION_LIVE',
    'ECOLOT_STAFF_ACTIVATION_REVIEWED','ECOLOT_STAFF_ONBOARDING_DB','DB_DATABASE'];
$original = [];
foreach ($keys as $key) { $original[$key] = getenv($key); putenv($key); }
$oldHttps = $_SERVER['HTTPS'] ?? null;
try {
    $controller = new StaffActivationController();
    $_POST = ['_csrf_token' => Csrf::token()];
    http_response_code(200);
    ob_start(); $controller->submit(); $html = (string)ob_get_clean();
    if (http_response_code() !== 503 || !str_contains($html, 'not yet available')) {
        throw new RuntimeException('Default OFF failed.');
    }
    echo "PASS: Disabled activation does not access DB\n";

    putenv('ECOLOT_STAFF_ACTIVATION_LIVE=1');
    putenv('DB_DATABASE=ecolot_lk');
    putenv('ECOLOT_STAFF_ONBOARDING_DB=ecolot_lk');
    $_SERVER['HTTPS'] = 'on';
    http_response_code(200);
    ob_start(); $controller->submit(); $html = (string)ob_get_clean();
    if (http_response_code() !== 503 || !str_contains($html, 'not enabled')) {
        throw new RuntimeException('Missing release sign-off was not denied.');
    }
    echo "PASS: Live mode requires independent review flag\n";

    putenv('ECOLOT_STAFF_ACTIVATION_REVIEWED=1');
    putenv('ECOLOT_STAFF_ONBOARDING_DB=other_database');
    http_response_code(200);
    ob_start(); $controller->submit(); $html = (string)ob_get_clean();
    if (http_response_code() !== 503 || !str_contains($html, 'not enabled')) {
        throw new RuntimeException('Database-binding mismatch was not denied.');
    }
    echo "PASS: Live mode requires exact database binding\n";

    putenv('ECOLOT_STAFF_ONBOARDING_DB=ecolot_lk');
    $_SERVER['HTTPS'] = 'off';
    http_response_code(200);
    ob_start(); $controller->submit(); $html = (string)ob_get_clean();
    if (http_response_code() !== 503 || !str_contains($html, 'not enabled')) {
        throw new RuntimeException('Non-HTTPS environment was not denied.');
    }
    echo "PASS: Live mode refuses non-HTTPS transport\n";

    putenv('ECOLOT_TEST_STAFF_ACTIVATION=1');
    $_SERVER['HTTPS'] = 'on';
    http_response_code(200);
    ob_start(); $controller->submit(); $html = (string)ob_get_clean();
    if (http_response_code() !== 503 || !str_contains($html, 'isolated test environment')) {
        throw new RuntimeException('Mixing live and test modes was not denied.');
    }
    echo "PASS: Live + test flags cannot be combined\n";

    echo "ALL PHASE 4J DEFAULT-OFF CONTRACT TESTS PASSED. NO DB OR SMS ACCESSED.\n";
} finally {
    foreach ($original as $key=>$value) {
        if ($value === false) putenv($key); else putenv($key.'='.$value);
    }
    if ($oldHttps === null) unset($_SERVER['HTTPS']); else $_SERVER['HTTPS'] = $oldHttps;
    ob_end_flush();
}
