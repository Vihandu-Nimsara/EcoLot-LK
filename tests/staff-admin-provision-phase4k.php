<?php
declare(strict_types=1);
/** Phase 4K-A: disposable DB only; test a POST controller directly, never over live HTTP. */
$root = dirname(__DIR__);
define('APP_ROOT', $root);
require_once $root . '/app/autoload.php';
require_once $root . '/tests/support/TestDatabase.php';
// Prevent CLI test output from breaking repeated session ID regeneration.
ob_start();

function kCheck(bool $yes, string $message): void
{
    if (!$yes) throw new RuntimeException('FAIL: ' . $message);
    echo 'PASS: ' . $message . PHP_EOL;
}
function kPost(AdminController $controller, string $id, array $post): array
{
    $_POST = $post;
    http_response_code(200);
    ob_start();
    try {
        $controller->provisionStaffRequest($id);
        $raw = (string) ob_get_clean();
    } catch (Throwable $e) {
        ob_end_clean();
        throw $e;
    }
    $response = json_decode($raw, true);
    if (!is_array($response)) throw new RuntimeException('Controller returned invalid JSON.');
    return [(int)http_response_code(), $response, $raw];
}
function kRequest(PDO $db, string $key, string $name, string $email, string $mobile, string $role): int
{
    $s = $db->prepare("INSERT INTO staff_account_requests
      (source_response_key,submitted_at,full_name,email,mobile_number,
       requested_role,organization_name,employee_reference)
      VALUES (:key, CURRENT_TIMESTAMP, :name, :email, :mobile, :role, 'Fictional Council', 'TEST-4K')");
    $s->execute(['key' => hash('sha256', $key), 'name' => $name,
        'email' => $email, 'mobile' => $mobile, 'role' => $role]);
    return (int)$db->lastInsertId();
}

$name = 'ecolot_test_staff_admin_k_' . bin2hex(random_bytes(6));
if (preg_match('/^ecolot_test_staff_admin_k_[0-9a-f]{12}$/D', $name) !== 1) {
    throw new LogicException('Invalid disposable DB name.');
}
$flagKeys = ['ECOLOT_STAFF_ADMIN_PROVISION_TEST','ECOLOT_STAFF_ONBOARDING_STAGE',
    'ECOLOT_STAFF_ONBOARDING_DB','ECOLOT_STAFF_SMS_OUTBOX_KEY_B64',
    'ECOLOT_STAFF_DISPATCH_SEND','ECOLOT_STAFF_SMS_SEND'];
$saved = [];
foreach ($flagKeys as $flag) { $saved[$flag] = getenv($flag); putenv($flag); }
$server = null;
$db = null;
$created = false;
$exitCode = 0;
try {
    $cfg = require $root . '/config/database.php';
    $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false];
    $server = new PDO(sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $cfg['host'], $cfg['port']),
        (string)$cfg['username'], (string)$cfg['password'], $opts);
    $server->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created = true;
    $db = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $cfg['host'], $cfg['port'], $name),
        (string)$cfg['username'], (string)$cfg['password'], $opts);
    $db->exec("SET time_zone = '+05:30'");
    kCheck($db->query('SELECT DATABASE()')->fetchColumn() === $name, 'Disposable DB verified');
    TestDatabase::loadSchema($db);
    foreach (['20261122_staff_account_requests.sql', '20261122_staff_activation_tokens.sql',
              '20261122_staff_activation_sms_outbox.sql'] as $file) {
        $sql = file_get_contents($root . '/database/migrations/' . $file);
        if (!is_string($sql)) throw new RuntimeException('Missing test migration.');
        $db->exec($sql);
    }
    kCheck((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0,
        'No real accounts in disposable schema');
    $db->exec("INSERT INTO users (user_id,full_name,mobile_number,password_hash,role,account_status)
        VALUES (1,'Fictional Admin','0710001001','unused','ADMIN','ACTIVE'),
               (2,'Inactive Admin','0710001002','unused','ADMIN','SUSPENDED'),
               (3,'Other Person','0710001003','unused','PUBLIC_USER','ACTIVE')");
    $db->exec('INSERT INTO administrators(user_id) VALUES (1),(2)');
    $officer = kRequest($db, 'k-officer', 'Fictional Officer', 'staff-officer@example.test', '0770000101', 'MUNICIPAL_OFFICER');
    $collector = kRequest($db, 'k-collector', 'Fictional Collector', 'staff-collector@example.test', '0770000202', 'COLLECTOR');

    $controller = new AdminController($db); // No production connection involved.
    Auth::login(['id' => 1, 'role' => 'ADMIN']);
    $token = Csrf::token();
    $valid = ['_csrf_token' => $token, 'confirm_provision' => 'PROVISION_TEST_STAFF'];
    kCheck(kPost($controller, (string)$officer, $valid)[0] === 503, 'Default disabled before staging');
    putenv('ECOLOT_STAFF_ADMIN_PROVISION_TEST=1');
    putenv('ECOLOT_STAFF_ONBOARDING_STAGE=1');
    putenv('ECOLOT_STAFF_ONBOARDING_DB=ecolot_lk');
    kCheck(kPost($controller, (string)$officer, $valid)[0] === 503, 'Real DB name forbidden');
    putenv('ECOLOT_STAFF_ONBOARDING_DB=' . $name);
    putenv('ECOLOT_STAFF_SMS_OUTBOX_KEY_B64=' . base64_encode(random_bytes(32)));
    kCheck(kPost($controller, 'not-an-id', $valid)[0] === 404, 'Malformed ID blocked');
    kCheck(kPost($controller, (string)$officer, ['_csrf_token'=>'invalid',
         'confirm_provision'=>'PROVISION_TEST_STAFF'])[0] === 403, 'CSRF blocked');
    kCheck(kPost($controller, (string)$officer, ['_csrf_token'=>$token])[0] === 400,
        'Explicit confirmation required');
    kCheck(kPost($controller, (string)$officer, $valid)[0] === 409, 'Unreviewed request denied');
    kCheck((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 3,
        'No user created after denials');

    $review = new AdminStaffRequestReviewService($db);
    $review->review($officer, 1, 'APPROVE', 'Verified fictional officer appointment by independent source', true);
    $review->review($collector, 1, 'APPROVE', 'Verified fictional collector appointment by independent source', true);
    Auth::login(['id'=>2, 'role'=>'ADMIN']);
    $valid['_csrf_token'] = Csrf::token();
    kCheck(kPost($controller, (string)$officer, $valid)[0] === 409, 'Inactive Admin denied by DB');
    Auth::login(['id'=>3, 'role'=>'ADMIN']);
    $valid['_csrf_token'] = Csrf::token();
    kCheck(kPost($controller, (string)$officer, $valid)[0] === 409,
        'Forged Admin session denied by DB');
    Auth::login(['id'=>1, 'role'=>'ADMIN']);
    $valid['_csrf_token'] = Csrf::token();
    $success = kPost($controller, (string)$officer, $valid);
    kCheck($success[0] === 201 && $success[1]['account_status'] === 'PENDING'
        && $success[1]['sms_outbox_status'] === 'STAGED_NOT_SENT',
        'Approved request staged through controller');
    kCheck(!str_contains($success[2], 'activation_code')
        && !str_contains($success[2], 'encrypted_code')
        && !str_contains($success[2], 'key'), 'No credential or key in response');
    $uid = (int)$success[1]['user_id'];
    $s = $db->query("SELECT u.account_status,u.must_change_password,t.code_hash,o.state,
      r.sms_delivery_status,r.created_user_id FROM users u
      JOIN staff_account_requests r ON r.created_user_id=u.user_id
      JOIN staff_activation_tokens t ON t.user_id=u.user_id
      JOIN staff_activation_sms_outbox o ON o.user_id=u.user_id WHERE u.user_id={$uid}")
        ->fetch(PDO::FETCH_ASSOC);
    kCheck(is_array($s) && $s['account_status']==='PENDING'
        && (int)$s['must_change_password']===1 && $s['state']==='PENDING'
        && $s['sms_delivery_status']==='NOT_QUEUED',
        'Atomic PENDING user, token and encrypted outbox; no SMS dispatch');
    kCheck(kPost($controller, (string)$officer, $valid)[0] === 409,
        'Repeated POST does not reprovision');
    kCheck((int)$db->query("SELECT COUNT(*) FROM staff_activation_sms_outbox WHERE request_id={$officer}")->fetchColumn() === 1,
        'Exactly one outbox job after repeat');

    // Forged approval status must not be accepted without review audit.
    $forged = kRequest($db, 'k-forged', 'Forged Approval', 'forged@example.test', '0770000303', 'COLLECTOR');
    $db->exec("UPDATE staff_account_requests SET request_status='APPROVED',
      reviewed_by_admin_user_id=1, reviewed_at=CURRENT_TIMESTAMP,
      review_note='Manually edited test status' WHERE request_id={$forged}");
    kCheck(kPost($controller, (string)$forged, $valid)[0] === 409,
        'Forged approval missing audit blocked');

    // All provisioning writes MUST roll back if outbox staging fails.
    $before = (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $db->exec("CREATE TRIGGER phase_k_fail_outbox BEFORE INSERT ON staff_activation_sms_outbox
      FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Injected test failure'");
    kCheck(kPost($controller, (string)$collector, $valid)[0] === 503,
        'Injected outbox failure returns safe server response');
    kCheck((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === $before
        && $db->query("SELECT created_user_id FROM staff_account_requests WHERE request_id={$collector}")
          ->fetchColumn() === null,
        'Injected failure rolled back new account and request link');
    kCheck((int)$db->query("SELECT COUNT(*) FROM audit_logs WHERE entity_id={$collector}
      AND action_type IN ('STAFF_REQUEST_PROVISIONED','STAFF_SMS_OUTBOX_STAGED')")->fetchColumn() === 0,
        'Injected failure rolled back provisioning audit');
    $db->exec('DROP TRIGGER phase_k_fail_outbox');
    kCheck(kPost($controller, (string)$collector, $valid)[0] === 201,
        'Collector also staged after rollback');

    $dup = kRequest($db, 'k-dup', 'Duplicate Contact', 'dup@example.test', '0770000101', 'COLLECTOR');
    $review->review($dup, 1, 'APPROVE', 'Verified fictional duplicate contact application for tests', true);
    kCheck(kPost($controller, (string)$dup, $valid)[0] === 409,
        'Existing applicant mobile cannot be reused');
    putenv('ECOLOT_STAFF_ONBOARDING_DB=ecolot_test_other_bind');
    kCheck(kPost($controller, (string)$dup, $valid)[0] === 409,
        'Mismatched actual DB refused by staging service');
    putenv('ECOLOT_STAFF_ONBOARDING_DB=' . $name);
    putenv('ECOLOT_STAFF_ADMIN_PROVISION_TEST');
    kCheck(kPost($controller, (string)$dup, $valid)[0] === 503,
        'Disabling route flag immediately blocks later POST');
    echo "ALL PHASE 4K-A ADMIN PROVISION INTEGRATION TESTS PASSED. NO REAL SMS USED.\n";
} catch (Throwable $error) {
    $exitCode = 1;
    fwrite(STDERR, 'STOP: ' . $error->getMessage() . PHP_EOL);
} finally {
    $_POST = [];
    Auth::logout();
    foreach ($saved as $flag => $value) {
        if ($value === false) putenv($flag);
        else putenv($flag . '=' . $value);
    }
    $db = null;
    if ($created && $server instanceof PDO) {
        try {
            // The exact name was generated within this process from a fixed test-only prefix.
            $server->exec("DROP DATABASE `{$name}`");
            echo 'Cleaned up disposable database: ' . $name . PHP_EOL;
        } catch (Throwable $error) {
            $exitCode = 1;
            fwrite(STDERR, 'WARNING: Cleanup failed for ' . $name . ': ' . $error->getMessage() . PHP_EOL);
        }
    }
}
exit($exitCode);
