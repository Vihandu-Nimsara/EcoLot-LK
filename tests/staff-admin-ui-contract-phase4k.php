<?php
declare(strict_types=1);
/** Phase 4K-B no-database rendering, URL validation and UI-flag tests. */
$root = dirname(__DIR__);
define('APP_ROOT', $root);
require_once $root . '/app/Core/Controller.php';
require_once $root . '/app/Controllers/AuthController.php';
require_once $root . '/app/Controllers/AdminController.php';
final class Session { public static function pullFlash(string $key): mixed { return null; } }
final class Csrf { public static function token(): string { return 'fixture-csrf'; } }
final class PhaseKUiStatement extends PDOStatement {
    public function __construct(private string $name) {}
    public function fetchColumn(int $column = 0): mixed { return $this->name; }
}
final class PhaseKUiPdo extends PDO {
    public function __construct(private string $dbName) {}
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        if ($query !== 'SELECT DATABASE()') throw new LogicException('Unexpected mock DB query');
        return new PhaseKUiStatement($this->dbName);
    }
}
function phaseKUiAssert(bool $condition, string $description): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $description);
    echo 'PASS: ' . $description . PHP_EOL;
}
function phaseKUiRenderLogin(?string $staffApplicationFormUrl): string {
    global $root;
    $basePath = '/EcoLot-LK/public'; $csrfToken = 'fixture-csrf';
    $error = null; $success = null; $oldMobile = '';
    ob_start(); require $root . '/app/Views/auth/login.php'; return (string) ob_get_clean();
}
function phaseKUiRenderRequest(string $status, bool $enabled, ?int $created = null): string {
    global $root;
    $staffProvisionTestUiEnabled = $enabled;
    $basePath = '/EcoLot-LK/public'; $userUrl = $basePath . '/admin/users';
    $h = static fn ($value): string => htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
    $requestData = ['state'=>'ready', 'summary'=>['total'=>1,'pending'=>0,'approved'=>1,'rejected'=>0],
        'listing'=>['rows'=>[[
            'request_id'=>42, 'request_status'=>$status, 'created_user_id'=>$created,
            'sms_delivery_status'=>'NOT_QUEUED', 'full_name'=>'<script>bad()</script>',
            'email'=>'safe@example.test', 'mobile_number'=>'0770000101',
            'requested_role'=>'COLLECTOR', 'organization_name'=>'Fictional Council',
            'employee_reference'=>'TEST-FICTIONAL', 'submitted_at'=>'2026-11-23 12:00:00',
            'review_note'=>'Verified in test fixture']], 'page'=>1,'pages'=>1,'filtered_total'=>1]];
    ob_start(); require $root . '/app/Views/admin/staff-account-requests-live.php'; return (string) ob_get_clean();
}

$formEnv = 'ECOLOT_STAFF_APPLICATION_FORM_URL';
$formPrevious = getenv($formEnv);
$keys=['ECOLOT_STAFF_ADMIN_PROVISION_TEST','ECOLOT_STAFF_ONBOARDING_STAGE','ECOLOT_STAFF_ONBOARDING_DB',
    'ECOLOT_STAFF_SMS_OUTBOX_KEY_B64','ECOLOT_STAFF_DISPATCH_SEND','ECOLOT_STAFF_SMS_SEND'];
$previous=[];
foreach ($keys as $key) { $previous[$key]=getenv($key); putenv($key); }
try {
    $auth = new AuthController();
    $getFormUrl = new ReflectionMethod(AuthController::class, 'staffApplicationFormUrl');
    phaseKUiAssert($getFormUrl->invoke($auth) === null, 'Default-off Google Form link');
    $link='https://docs.google.com/forms/d/e/1FAIpQLAbC_def-12/viewform?usp=sf_link';
    putenv($formEnv . '=' . $link);
    phaseKUiAssert($getFormUrl->invoke($auth) === $link, 'Allow official Google Forms view link');
    $short='https://forms.gle/Abc123_X';
    putenv($formEnv . '=' . $short);
    phaseKUiAssert($getFormUrl->invoke($auth) === $short, 'Allow official short Google Forms link');
    foreach ([
        'http://docs.google.com/forms/d/e/xyz/viewform',
        'https://docs.google.com.evil.test/forms/d/e/xyz/viewform',
        'https://docs.google.com@evil.test/forms/d/e/xyz/viewform',
        'https://forms.gle/abc#fragment',
        'https://forms.gle/abc?redirect=evil.test',
        'https://docs.google.com/forms/d/e/xyz/edit',
        'javascript:alert(1)',
    ] as $unsafe) {
        putenv($formEnv . '=' . $unsafe);
        phaseKUiAssert($getFormUrl->invoke($auth) === null, 'Unsafe form URL rejected');
    }
    $login=phaseKUiRenderLogin($link);
    phaseKUiAssert(str_contains($login, htmlspecialchars($link, ENT_QUOTES, 'UTF-8'))
        && str_contains($login, 'Open Google Form') && str_contains($login, 'target="_blank"')
        && str_contains($login, 'Enter one-time activation code'), 'Login form entry and activation-code link');
    $noLink=phaseKUiRenderLogin(null);
    phaseKUiAssert(!str_contains($noLink, 'Open Google Form')
        && str_contains($noLink, 'Application form not yet configured'), 'Missing Google Form is not a clickable fake link');
    $disabled=phaseKUiRenderRequest('APPROVED', false);
    phaseKUiAssert(str_contains($disabled, 'Create Staff Account (Unavailable)')
        && !str_contains($disabled, 'data-srl-stage-form'), 'Admin test staging UI default OFF');
    $enabled=phaseKUiRenderRequest('APPROVED', true);
    phaseKUiAssert(str_contains($enabled, 'data-srl-stage-form')
        && str_contains($enabled, 'name="_csrf_token"')
        && str_contains($enabled, 'name="confirm_provision"')
        && str_contains($enabled, '/admin/staff-requests/42/provision'), 'Approved test request includes secure provisioning form');
    phaseKUiAssert(!str_contains(phaseKUiRenderRequest('PENDING', true), 'data-srl-stage-form')
        && !str_contains(phaseKUiRenderRequest('REJECTED', true), 'data-srl-stage-form')
        && !str_contains(phaseKUiRenderRequest('APPROVED', true, 100), 'data-srl-stage-form'),
        'No staging form for pending, rejected or already-provisioned requests');
    phaseKUiAssert(str_contains($enabled, '&lt;script&gt;bad()&lt;/script&gt;')
        && !str_contains($enabled, '<script>bad()</script>'), 'Applicant data is HTML escaped');
    phaseKUiAssert(str_contains($enabled, 'data-srl-readiness-url')
        && str_contains($enabled, 'staff-provisioning-readiness.js'), 'Read-only readiness remains intact');
    $getFlag=new ReflectionMethod(AdminController::class, 'staffProvisionTestUiAllowed');
    $admin=new AdminController(new PhaseKUiPdo('ecolot_test_ui_fixture'));
    phaseKUiAssert($getFlag->invoke($admin) === false, 'Disabled env prevents test action without DB access');
    putenv('ECOLOT_STAFF_ADMIN_PROVISION_TEST=1');
    putenv('ECOLOT_STAFF_ONBOARDING_STAGE=1');
    putenv('ECOLOT_STAFF_ONBOARDING_DB=ecolot_test_ui_fixture');
    putenv('ECOLOT_STAFF_SMS_OUTBOX_KEY_B64=' . base64_encode(random_bytes(32)));
    phaseKUiAssert($getFlag->invoke($admin) === true, 'Flags, key, and exact isolated DB allow test UI');
    phaseKUiAssert($getFlag->invoke(new AdminController(new PhaseKUiPdo('ecolot_lk'))) === false,
        'Real DB never allows test UI');
    putenv('ECOLOT_STAFF_DISPATCH_SEND=1');
    phaseKUiAssert($getFlag->invoke($admin) === false, 'SMS send flag blocks test UI');
    putenv('ECOLOT_STAFF_DISPATCH_SEND');
    putenv('ECOLOT_STAFF_SMS_OUTBOX_KEY_B64');
    phaseKUiAssert($getFlag->invoke($admin) === false, 'Missing key blocks test UI');
    echo 'ALL PHASE 4K-B UI CONTRACT TESTS PASSED. NO DATABASE OR SMS USED.' . PHP_EOL;
} finally {
    if ($formPrevious === false) putenv($formEnv); else putenv($formEnv . '=' . $formPrevious);
    foreach ($previous as $key=>$value) { if ($value === false) putenv($key); else putenv($key.'='.$value); }
}
