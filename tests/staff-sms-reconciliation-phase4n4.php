<?php
declare(strict_types=1);

/**
 * EcoLot LK Phase 4N4 — local, isolated, real Google Forms CSV -> staff activation rehearsal.
 *
 * Run from the repository root:
 * /opt/lampp/bin/php ~/Downloads/staff-sms-reconciliation-phase4n4.php \
 *   "$HOME/Downloads/EcoLot LK — Staff Account Application (Responses) - Form Responses 1.csv"
 *
 * Requires EXACTLY ONE fictional submission with TEST- employee reference,
 * a name containing "Test", and a reserved example.com/example.org/.test email.
 * Does NOT use the configured ecolot_lk database; does NOT send real SMS.
 * Creates and drops one newly generated ecolot_test_staff_reconcile_n4_* database.
 * Test-only migrations are applied ONLY to that disposable database.
 */

if (PHP_SAPI !== 'cli' || count($argv) !== 2) {
    fwrite(STDERR, "Usage: php staff-sms-reconciliation-phase4n4.php /path/to/export.csv\n");
    exit(2);
}
$root = getcwd();
if (!is_file($root . '/app/autoload.php') || !is_file($root . '/tests/support/TestDatabase.php')) {
    fwrite(STDERR, "STOP: Run from the EcoLot-LK repository root.\n");
    exit(2);
}
$csv = realpath($argv[1]);
if ($csv === false || !is_file($csv) || !is_readable($csv) || strtolower(pathinfo($csv, PATHINFO_EXTENSION)) !== 'csv') {
    fwrite(STDERR, "STOP: Supply an existing, readable CSV file.\n");
    exit(2);
}

define('APP_ROOT', $root);
require_once $root . '/app/autoload.php';
require_once $root . '/tests/support/TestDatabase.php';

// The controller sets headers. Buffer CLI output to avoid headers-already-sent warnings.
ob_start();
function lCheck(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo 'PASS: ' . $label . PHP_EOL;
}
function lPost(AdminController $controller, int $requestId, array $payload): array
{
    $_POST = $payload;
    http_response_code(200);
    ob_start();
    try {
        $controller->provisionStaffRequest((string)$requestId);
        $raw = (string)ob_get_clean();
    } catch (Throwable $error) {
        ob_end_clean();
        throw $error;
    }
    $json = json_decode($raw, true);
    if (!is_array($json)) {
        throw new RuntimeException('Provisioning controller returned invalid JSON.');
    }
    return [(int)http_response_code(), $json, $raw];
}

// Fail closed before ANY database connection if an applicant may be real.
$importer = new StaffAccountRequestCsvImporter();
$preview = $importer->preview($csv);
if (count($preview['errors'] ?? []) !== 0 || count($preview['records'] ?? []) !== 1) {
    fwrite(STDERR, "STOP: CSV must contain exactly one valid fictional test application.\n");
    exit(2);
}
$record = $preview['records'][0];
$reference = trim((string)($record['employee_reference'] ?? ''));
$personName = trim((string)($record['full_name'] ?? ''));
$email = strtolower(trim((string)($record['email'] ?? '')));
$role = (string)($record['requested_role'] ?? '');
$isReservedEmail = (bool)preg_match('/@(?:[a-z0-9.-]+\.)?(?:example\.com|example\.org|example\.net)$/D', $email)
    || str_ends_with($email, '.test');
if (!str_starts_with(strtoupper($reference), 'TEST-')
    || stripos($personName, 'test') === false
    || !$isReservedEmail
    || !in_array($role, ['MUNICIPAL_OFFICER', 'COLLECTOR'], true)) {
    fwrite(STDERR, "STOP: Refusing non-fictional application. Use TEST- reference, Test name and reserved example email.\n");
    exit(2);
}
lCheck(true, 'Real Google Forms CSV preview: 1 valid fictional application, 0 errors');

$testDbName = 'ecolot_test_staff_reconcile_n4_' . bin2hex(random_bytes(6));
if (preg_match('/^ecolot_test_staff_reconcile_n4_[a-f0-9]{12}$/D', $testDbName) !== 1) {
    throw new LogicException('Unsafe test database name.');
}
$flagKeys = [
    'ECOLOT_STAFF_RECONCILIATION_TEST',
    'ECOLOT_STAFF_REISSUE_TEST',
    'ECOLOT_STAFF_ACTIVATION_LIVE',
    'ECOLOT_STAFF_ADMIN_PROVISION_TEST',
    'ECOLOT_STAFF_ONBOARDING_STAGE',
    'ECOLOT_STAFF_ONBOARDING_DB',
    'ECOLOT_STAFF_SMS_OUTBOX_KEY_B64',
    'ECOLOT_STAFF_DISPATCH_FAKE_TEST',
    'ECOLOT_STAFF_DISPATCH_SEND',
    'ECOLOT_STAFF_SMS_SEND',
    'ECOLOT_STAFF_DISPATCH_REVIEWED',
];
$oldEnv = [];
foreach ($flagKeys as $flag) {
    $oldEnv[$flag] = getenv($flag);
    putenv($flag); // CLI process only; does not change Apache config.
}
$server = null;
$db = null;
$created = false;
$exitCode = 0;
$captured = null;
$password = null;
try {
    $cfg = require $root . '/config/database.php';
    $host = (string)($cfg['host'] ?? '');
    if (!in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
        throw new LogicException('Refusing non-local database server.');
    }
    $opts = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    $server = new PDO(
        sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $host, $cfg['port']),
        (string)$cfg['username'],
        (string)$cfg['password'],
        $opts
    );
    // No IF NOT EXISTS: never claim ownership of a pre-existing DB.
    $server->exec("CREATE DATABASE `{$testDbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created = true;
    echo 'Created disposable database: ' . $testDbName . PHP_EOL;

    $db = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $cfg['port'], $testDbName),
        (string)$cfg['username'],
        (string)$cfg['password'],
        $opts
    );
    $db->exec("SET time_zone = '+05:30'");
    lCheck($db->query('SELECT DATABASE()')->fetchColumn() === $testDbName, 'Only disposable database selected');
    TestDatabase::loadSchema($db);
    foreach ([
        '20261122_staff_account_requests.sql',
        '20261122_staff_activation_tokens.sql',
        '20261122_staff_activation_sms_outbox.sql',
    ] as $file) {
        $sql = file_get_contents($root . '/database/migrations/' . $file);
        if (!is_string($sql)) {
            throw new RuntimeException('Missing local TEST-ONLY migration fixture.');
        }
        $db->exec($sql);
    }
    lCheck((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0, 'No existing accounts copied');

    // Fictional administrator solely within the disposable database.
    $db->exec("INSERT INTO users (user_id,full_name,mobile_number,password_hash,role,account_status)
        VALUES (1,'Fictional Test Admin','0710001001','unused','ADMIN','ACTIVE')");
    $db->exec('INSERT INTO administrators(user_id) VALUES (1)');

    $first = $importer->import($csv, $db);
    lCheck((int)($first['inserted'] ?? -1) === 1, 'Actual Google Forms CSV imported once');
    $second = $importer->import($csv, $db);
    lCheck((int)($second['inserted'] ?? -1) === 0
        && (int)($second['already_imported'] ?? -1) === 1,
        'Re-import is idempotent');
    lCheck((int)$db->query('SELECT COUNT(*) FROM staff_account_requests')->fetchColumn() === 1,
        'Exactly one test request persisted');

    $requestId = (int)$db->query('SELECT request_id FROM staff_account_requests LIMIT 1')->fetchColumn();
    $review = new AdminStaffRequestReviewService($db);
    $review->review($requestId, 1, 'APPROVE',
        'Simulated fictional test appointment only; NOT verified employment', true);
    lCheck((string)$db->query("SELECT request_status FROM staff_account_requests WHERE request_id={$requestId}")
        ->fetchColumn() === 'APPROVED', 'Test Admin review and approval persisted');

    $key = base64_encode(random_bytes(32));
    putenv('ECOLOT_STAFF_ADMIN_PROVISION_TEST=1');
    putenv('ECOLOT_STAFF_ONBOARDING_STAGE=1');
    putenv('ECOLOT_STAFF_ONBOARDING_DB=' . $testDbName);
    putenv('ECOLOT_STAFF_SMS_OUTBOX_KEY_B64=' . $key);

    $controller = new AdminController($db);
    Auth::login(['id' => 1, 'role' => 'ADMIN']);
    $csrf = Csrf::token();
    $post = ['_csrf_token' => $csrf, 'confirm_provision' => 'PROVISION_TEST_STAFF'];
    [$status, $json, $raw] = lPost($controller, $requestId, $post);
    lCheck($status === 201
        && ($json['account_status'] ?? null) === 'PENDING'
        && ($json['sms_outbox_status'] ?? null) === 'STAGED_NOT_SENT',
        'Admin POST staged PENDING account + encrypted SMS (not sent)');
    lCheck(!str_contains($raw, 'activation_code')
        && !str_contains($raw, 'encrypted_code')
        && !str_contains($raw, $key), 'HTTP response contains no one-time code or encryption key');
    $userId = (int)$json['user_id'];
    lCheck((int)$db->query("SELECT COUNT(*) FROM staff_activation_tokens WHERE user_id={$userId}")
        ->fetchColumn() === 1
        && (int)$db->query("SELECT COUNT(*) FROM staff_activation_sms_outbox WHERE user_id={$userId}")
        ->fetchColumn() === 1, 'Exactly one activation token and encrypted outbox row');
    lCheck(lPost($controller, $requestId, $post)[0] === 409, 'Repeated Admin POST cannot reprovision');

    putenv('ECOLOT_STAFF_DISPATCH_FAKE_TEST=1');
    $dispatcher = new StaffActivationSmsDispatcher($db, $key);
    $calls = 0;
    $fake = static function (string $mobile, string $code) use (&$captured, &$calls): string {
        $captured = ['mobile'=>$mobile,'code'=>$code]; $calls++; return 'unknown';
    };
    $outcome = $dispatcher->dispatchNext($fake);
    lCheck($outcome['state']==='UNKNOWN' && $calls===1 && !$outcome['handset_delivered'], 'Actual fake uncertain outcome parked');
    $dispatch = (int)$outcome['dispatch_id'];
    $original = $captured['code'];
    $service = new StaffActivationSmsReconciliationService($db);
    $deny = static function (callable $fn, string $label): void {
        try { $fn(); } catch (DomainException $e) { lCheck(true,$label); return; }
        lCheck(false,$label);
    };
    $resolve = fn() => $service->reconcile($requestId,$dispatch,1,'REJECTED','TEST-TICKET-001');
    $deny($resolve,'Reconciliation default OFF');
    putenv('ECOLOT_STAFF_RECONCILIATION_TEST=1');
    putenv('ECOLOT_STAFF_ONBOARDING_DB=ecolot_lk');
    $deny($resolve,'Production DB binding denied');
    putenv('ECOLOT_STAFF_ONBOARDING_DB='.$testDbName);
    $deny(fn()=>$service->reconcile($requestId,$dispatch,999999,'REJECTED','TEST-TICKET-001'),'Unknown Admin denied');
    $deny(fn()=>$service->reconcile($requestId,$dispatch+999,1,'REJECTED','TEST-TICKET-001'),'Stale dispatch denied');
    $deny(fn()=>$service->reconcile($requestId,$dispatch,1,'REJECTED',''),'Missing evidence denied');
    $deny(fn()=>$service->reconcile($requestId,$dispatch,1,'PENDING','TEST-TICKET-001'),'Cannot reset to retryable state');
    $db->exec("UPDATE staff_activation_sms_outbox SET state='SENDING' WHERE dispatch_id={$dispatch}");
    $deny($resolve,'SENDING cannot be reconciled by this API');
    $db->exec("UPDATE staff_activation_sms_outbox SET state='UNKNOWN' WHERE dispatch_id={$dispatch}");
    $db->exec("CREATE TRIGGER phase_n4_fail BEFORE INSERT ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='test failure'");
    $failed=false;
    try { $resolve(); } catch (PDOException $e) { $failed=true; }
    lCheck($failed && $db->query('SELECT state FROM staff_activation_sms_outbox')->fetchColumn()==='UNKNOWN'
        && $db->query('SELECT sms_delivery_status FROM staff_account_requests')->fetchColumn()==='QUEUED','Audit failure rolls back both status updates');
    $db->exec('DROP TRIGGER phase_n4_fail');
    $result=$resolve();
    lCheck($result['state']==='REJECTED' && !$result['handset_delivered'] && $db->query('SELECT sms_delivery_status FROM staff_account_requests')->fetchColumn()==='FAILED','Confirmed synthetic rejection recorded');
    $deny($resolve,'Repeat reconciliation denied');
    lCheck($dispatcher->dispatchNext($fake)===null && $calls===1,'Reconciliation does not resend');
    putenv('ECOLOT_STAFF_REISSUE_TEST=1');
    $db->exec("UPDATE staff_activation_sms_outbox SET finished_at=DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 16 MINUTE)");
    (new StaffActivationReissueService($db,$key))->reissue($requestId,1,'DELIVERY_FAILED',$dispatch);
    $second=$dispatcher->dispatchNext($fake);
    lCheck($second['state']==='UNKNOWN' && $calls===2 && $captured['code']!==$original,'Controlled replacement has separate uncertain dispatch');
    $accepted=$service->reconcile($requestId,(int)$second['dispatch_id'],1,'ACCEPTED','TEST-TICKET-002');
    lCheck($accepted['state']==='ACCEPTED' && !$accepted['handset_delivered'] && $db->query('SELECT sms_delivery_status FROM staff_account_requests')->fetchColumn()==='QUEUED','Confirmed synthetic acceptance recorded without delivery claim');
    lCheck((int)$db->query("SELECT COUNT(*) FROM audit_logs WHERE action_type='STAFF_SMS_OUTBOX_RECONCILED'")->fetchColumn()===2,'Exactly two successful reconciliation audits');
    lCheck($dispatcher->dispatchNext($fake)===null && $calls===2,'No automatic additional send');
    $activation = new StaffFirstLoginActivationService($db);
    $deny(fn()=>$activation->activateWithAcceptedSms($captured['mobile'],$original,'Fictional-Password-123!'),'Original code invalid after replacement');
    $password='EcoLot-Fictional-Test!'.bin2hex(random_bytes(8));
    $active=$activation->activateWithAcceptedSms($captured['mobile'],$captured['code'],$password);
    lCheck((int)$active['user_id']===$userId && $db->query("SELECT account_status FROM users WHERE user_id={$userId}")->fetchColumn()==='ACTIVE','Reconciled accepted replacement activates correct account');
    echo "ALL PHASE 4N4 ISOLATED RECONCILIATION TESTS PASSED.\nNO PRODUCTION DB, REAL SMS, OR NETWORK CALLS WERE USED.\n";
} catch (Throwable $error) {
    $exitCode = 1;
    // Do not echo database exceptions or applicant data to shared terminal logs.
    $safeDetail = $error instanceof RuntimeException
        && str_starts_with($error->getMessage(), 'FAIL: ')
        ? ': ' . $error->getMessage() : '';
    fwrite(STDERR, 'STOP: ' . $error::class . $safeDetail . PHP_EOL);
} finally {
    // Never retain credentials in terminal output or on disk.
    $captured = null;
    $password = null;
    $_POST = [];
    try { Auth::logout(); } catch (Throwable $ignored) {}
    foreach ($oldEnv as $flag => $oldValue) {
        if ($oldValue === false) {
            putenv($flag);
        } else {
            putenv($flag . '=' . $oldValue);
        }
    }
    $db = null;
    if ($created && $server instanceof PDO) {
        try {
            $server->exec("DROP DATABASE `{$testDbName}`");
            echo 'Cleaned up disposable database: ' . $testDbName . PHP_EOL;
        } catch (Throwable $cleanupError) {
            $exitCode = 1;
            fwrite(STDERR, 'WARNING: Cleanup failed for ' . $testDbName . ': '
                . $cleanupError::class . PHP_EOL);
        }
    }
}
exit($exitCode);
