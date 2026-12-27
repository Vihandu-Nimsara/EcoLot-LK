<?php
declare(strict_types=1);
/** Phase 4K-A contract test. NEVER connects to a database or sends an SMS. */
$root = dirname(__DIR__);
define('APP_ROOT', $root);
require_once $root . '/app/autoload.php';
// Keep CLI test output buffered so response headers can be re-set per case.
ob_start();

function phaseKRouteAssert(bool $valid, string $label): void
{
    if (!$valid) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo 'PASS: ' . $label . PHP_EOL;
}
function phaseKRouteInvoke(AdminController $controller, string $id, array $post): array
{
    $_POST = $post;
    http_response_code(200);
    ob_start();
    try {
        $controller->provisionStaffRequest($id);
        $raw = (string) ob_get_clean();
    } catch (Throwable $error) {
        ob_end_clean();
        throw $error;
    }
    return [http_response_code(), json_decode($raw, true), $raw];
}

$keys = ['ECOLOT_STAFF_ADMIN_PROVISION_TEST','ECOLOT_STAFF_ONBOARDING_STAGE',
    'ECOLOT_STAFF_ONBOARDING_DB','ECOLOT_STAFF_SMS_OUTBOX_KEY_B64',
    'ECOLOT_STAFF_DISPATCH_SEND','ECOLOT_STAFF_SMS_SEND'];
$saved = [];
foreach ($keys as $key) {
    $saved[$key] = getenv($key);
    putenv($key);
}
try {
    // No PDO needed: all these denial checks must happen BEFORE DB connection.
    Auth::login(['id' => 1, 'role' => 'ADMIN']);
    $token = Csrf::token();
    $valid = ['_csrf_token' => $token, 'confirm_provision' => 'PROVISION_TEST_STAFF'];
    $controller = new AdminController();
    $response = phaseKRouteInvoke($controller, '1', $valid);
    phaseKRouteAssert($response[0] === 503, 'Default OFF blocks POST before DB access');
    $response = phaseKRouteInvoke($controller, '1', ['_csrf_token' => 'invalid', 'confirm_provision' => 'PROVISION_TEST_STAFF']);
    phaseKRouteAssert($response[0] === 403, 'Invalid CSRF denied');
    $response = phaseKRouteInvoke($controller, 'abc', $valid);
    phaseKRouteAssert($response[0] === 404, 'Malformed request ID denied');
    $response = phaseKRouteInvoke($controller, '1', ['_csrf_token' => $token]);
    phaseKRouteAssert($response[0] === 400, 'Missing confirmation denied');
    putenv('ECOLOT_STAFF_ADMIN_PROVISION_TEST=1');
    putenv('ECOLOT_STAFF_ONBOARDING_STAGE=1');
    putenv('ECOLOT_STAFF_ONBOARDING_DB=ecolot_lk');
    $response = phaseKRouteInvoke($controller, '1', $valid);
    phaseKRouteAssert($response[0] === 503, 'Real DB binding denied before DB access');
    putenv('ECOLOT_STAFF_ONBOARDING_DB=ecolot_test_route_contract');
    $response = phaseKRouteInvoke($controller, '1', $valid);
    phaseKRouteAssert($response[0] === 503, 'Missing key denied before DB access');
    putenv('ECOLOT_STAFF_SMS_OUTBOX_KEY_B64=' . base64_encode(random_bytes(32)));
    putenv('ECOLOT_STAFF_DISPATCH_SEND=1');
    $response = phaseKRouteInvoke($controller, '1', $valid);
    phaseKRouteAssert($response[0] === 503, 'Dispatch send flag blocks test route');
    $routes = (string) file_get_contents($root . '/routes/web.php');
    phaseKRouteAssert(str_contains($routes, "'/staff-requests/{id}/provision', 'AdminController@provisionStaffRequest'"),
        'POST route registered');
    $view = (string) file_get_contents($root . '/app/Views/admin/staff-account-requests-live.php');
    $js = (string) file_get_contents($root . '/public/assets/js/admin/staff-provisioning-readiness.js');
    phaseKRouteAssert(str_contains($view, 'srl-provision-disabled') && str_contains($view, 'disabled'),
        'Live account creation UI remains disabled');
    phaseKRouteAssert(str_contains($js, 'data.can_create_account !== false'),
        'Readiness API still expected to deny account creation');
    echo "ALL PHASE 4K-A ROUTE CONTRACT TESTS PASSED. NO DB OR SMS USED.\n";
} finally {
    foreach ($saved as $key => $value) {
        if ($value === false) putenv($key);
        else putenv($key . '=' . $value);
    }
    $_POST = [];
    Auth::logout();
}
