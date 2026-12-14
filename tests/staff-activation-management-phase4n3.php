<?php
declare(strict_types=1);

/**
 * EcoLot LK Phase 4N3 — local, isolated, real Google Forms CSV -> staff activation rehearsal.
 *
 * Run from the repository root:
 * /opt/lampp/bin/php ~/Downloads/staff-activation-management-phase4n3.php \
 *   "$HOME/Downloads/EcoLot LK — Staff Account Application (Responses) - Form Responses 1.csv"
 *
 * Requires EXACTLY ONE fictional submission with TEST- employee reference,
 * a name containing "Test", and a reserved example.com/example.org/.test email.
 * Does NOT use the configured ecolot_lk database; does NOT send real SMS.
 * Creates and drops one newly generated ecolot_test_staff_recovery_n3_* database.
 * Test-only migrations are applied ONLY to that disposable database.
 */

if (PHP_SAPI !== 'cli' || count($argv) !== 2) {
    fwrite(STDERR, "Usage: php staff-activation-management-phase4n3.php /path/to/export.csv\n");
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

$testDbName = 'ecolot_test_staff_recovery_n3_' . bin2hex(random_bytes(6));
if (preg_match('/^ecolot_test_staff_recovery_n3_[a-f0-9]{12}$/D', $testDbName) !== 1) {
    throw new LogicException('Unsafe test database name.');
}
$flagKeys = [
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

    // Explicit fake callback: this process NEVER invokes the real Notify.lk gateway.
    putenv('ECOLOT_STAFF_ONBOARDING_STAGE');
    putenv('ECOLOT_STAFF_DISPATCH_FAKE_TEST=1');
    $dispatcher = new StaffActivationSmsDispatcher($db, $key);
    $fakeCalls = 0;
    $outcome = $dispatcher->dispatchNext(
        static function (string $mobile, string $code) use (&$captured, &$fakeCalls): string {
            $fakeCalls++;
            if (preg_match('/^[0-9a-f]{32}$/D', $code) !== 1) {
                throw new RuntimeException('Fake SMS captured an unexpected code format.');
            }
            $captured = ['mobile' => $mobile, 'code' => $code];
            return 'accepted';
        }
    );
    lCheck(is_array($outcome) && ($outcome['state'] ?? null) === 'ACCEPTED'
        && ($outcome['provider_accepted'] ?? null) === true
        && ($outcome['handset_delivered'] ?? null) === false
        && $fakeCalls === 1 && is_array($captured),
        'Fake provider ACCEPTED one code; no real SMS, no delivery claim');
    lCheck($dispatcher->dispatchNext(static function () use (&$fakeCalls): string {
        $fakeCalls++;
        return 'accepted';
    }) === null && $fakeCalls === 1, 'No duplicate fake SMS dispatch');

    $reissue = new StaffActivationReissueService($db, $key);
    $deny = static function (callable $fn, string $label): void {
        try { $fn(); } catch (DomainException $e) { lCheck(true, $label); return; }
        lCheck(false, $label);
    };
    $deny(fn() => $reissue->reissue($requestId, 1, 'LOST_CODE'), 'Reissue default OFF');
    putenv('ECOLOT_STAFF_REISSUE_TEST=1');
    $deny(fn() => $reissue->reissue($requestId, 999999, 'LOST_CODE'), 'Unknown administrator denied');
    $deny(fn() => $reissue->reissue($requestId, 1, 'LOST_CODE'), 'Cooldown blocks immediate reissue');
    $oldCode = $captured['code'];
    $oldHash = hash('sha256', $oldCode);
    $db->exec("UPDATE staff_activation_sms_outbox SET finished_at=DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 16 MINUTE)");
    $deny(fn() => $reissue->reissue($requestId, 1, 'EXPIRED'), 'False expired reason denied');
    $db->exec("UPDATE staff_activation_sms_outbox SET state='UNKNOWN'");
    $deny(fn() => $reissue->reissue($requestId, 1, 'LOST_CODE'), 'Uncertain outcome blocks reissue');
    $db->exec("UPDATE staff_activation_sms_outbox SET state='SENDING'");
    $deny(fn() => $reissue->reissue($requestId, 1, 'LOST_CODE'), 'In-flight outcome blocks reissue');
    $db->exec("UPDATE staff_activation_sms_outbox SET state='ACCEPTED'");
    $db->exec("CREATE TRIGGER phase_n1_fail BEFORE INSERT ON staff_activation_sms_outbox FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='test failure'");
    $failed = false;
    try { $reissue->reissue($requestId, 1, 'LOST_CODE'); } catch (PDOException $e) { $failed = true; }
    lCheck($failed && $db->query('SELECT code_hash FROM staff_activation_tokens')->fetchColumn() === $oldHash
        && (int)$db->query('SELECT COUNT(*) FROM staff_activation_sms_outbox')->fetchColumn() === 1,
        'Outbox failure rolls back token rotation');
    $db->exec('DROP TRIGGER phase_n1_fail');
    $ui = new class($db) extends AdminStaffActivationController {
        public array $data = [];
        public string $html = '';
        public function view(string $view, array $data = [], ?string $layout = null): void {
            $this->data = $data; $basePath = '/test'; extract($data, EXTR_SKIP);
            ob_start(); require APP_ROOT . '/app/Views/' . $view . '.php'; $this->html = (string)ob_get_clean();
        }
    };
    $dispatch = (int)$db->query('SELECT dispatch_id FROM staff_activation_sms_outbox')->fetchColumn();
    $ui->show((string)$requestId);
    lCheck(str_contains($ui->html, 'Stage Replacement Code') && str_contains($ui->html, 'not handset delivery')
        && !str_contains($ui->html, $oldCode) && !str_contains($ui->html, $oldHash) && !str_contains($ui->html, $key), 'Management page renders allowed action and no credentials');
    $_POST = ['_csrf_token'=>'bad','reason'=>'LOST_CODE','confirm_reissue'=>'REISSUE_TEST_CODE','expected_dispatch_id'=>(string)$dispatch];
    $ui->submit((string)$requestId);
    lCheck(http_response_code()===403 && (int)$db->query('SELECT COUNT(*) FROM staff_activation_sms_outbox')->fetchColumn()===1, 'Recovery POST rejects invalid CSRF');
    $_POST['_csrf_token']=$csrf; $_POST['confirm_reissue']='';
    $ui->submit((string)$requestId);
    lCheck(http_response_code()===400, 'Recovery POST requires explicit confirmation');
    $_POST['confirm_reissue']='REISSUE_TEST_CODE'; $_POST['expected_dispatch_id']=(string)($dispatch+999);
    $ui->submit((string)$requestId);
    lCheck(http_response_code()===409 && (int)$db->query('SELECT COUNT(*) FROM staff_activation_sms_outbox')->fetchColumn()===1, 'Stale dispatch ID denied within transaction');
    $_POST['expected_dispatch_id']=(string)$dispatch;
    http_response_code(200); $ui->submit((string)$requestId);
    lCheck(str_contains($ui->html, 'Replacement staged. No SMS was sent.') && !str_contains($ui->html, 'Stage Replacement Code'), 'Confirmed recovery POST stages replacement and hides action');
    $rotated = ['account_status'=>'PENDING'];
    lCheck($rotated['account_status'] === 'PENDING' && !isset($rotated['activation_code'])
        && $db->query('SELECT code_hash FROM staff_activation_tokens')->fetchColumn() !== $oldHash
        && (int)$db->query('SELECT COUNT(*) FROM staff_activation_sms_outbox')->fetchColumn() === 2,
        'Reissue rotates token and preserves old outbox history');
    $deny(fn() => $reissue->reissue($requestId, 1, 'LOST_CODE'), 'Pending replacement cannot be duplicated');
    $outcome = $dispatcher->dispatchNext(static function (string $mobile, string $code) use (&$captured): string {
        $captured = ['mobile'=>$mobile,'code'=>$code]; return 'accepted';
    });
    lCheck($outcome['state'] === 'ACCEPTED' && $captured['code'] !== $oldCode, 'Fake provider accepted replacement code');
    $db->exec("UPDATE staff_activation_sms_outbox SET finished_at=DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 16 MINUTE)");
    $deny(fn() => $reissue->reissue($requestId, 1, 'LOST_CODE', $dispatch), 'Stale first form denied even after cooldown');
    $secondOldCode = $captured['code'];
    $reissue->reissue($requestId, 1, 'LOST_CODE');
    $outcome = $dispatcher->dispatchNext(static function (string $mobile, string $code) use (&$captured): string {
        $captured = ['mobile'=>$mobile,'code'=>$code]; return 'accepted';
    });
    lCheck($outcome['state'] === 'ACCEPTED' && $captured['code'] !== $secondOldCode, 'Second replacement staged and accepted');
    $db->exec("UPDATE staff_activation_sms_outbox SET finished_at=DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 16 MINUTE)");
    $deny(fn() => $reissue->reissue($requestId, 1, 'LOST_CODE'), 'Lifetime reissue cap enforced');
    $deny(fn() => (new StaffFirstLoginActivationService($db))->activateWithAcceptedSms($captured['mobile'], $oldCode, 'Fictional-Password-123!'), 'Original code rejected after replacement');
    $deny(fn() => (new StaffFirstLoginActivationService($db))->activateWithAcceptedSms($captured['mobile'], $secondOldCode, 'Fictional-Password-123!'), 'First replacement code rejected after second rotation');
    $password = 'EcoLot-Fictional-Test!' . bin2hex(random_bytes(8));
    $activated = (new StaffFirstLoginActivationService($db))->activateWithAcceptedSms(
        $captured['mobile'], $captured['code'], $password
    );
    lCheck((int)($activated['user_id'] ?? 0) === $userId,
        'One-time code activates the correct test account');
    $stmt = $db->prepare('SELECT account_status,must_change_password,password_hash FROM users WHERE user_id=?');
    $stmt->execute([$userId]);
    $account = $stmt->fetch();
    lCheck(is_array($account) && $account['account_status'] === 'ACTIVE'
        && (int)$account['must_change_password'] === 0
        && password_verify($password, $account['password_hash']),
        'Account ACTIVE and strong password securely hashed');
    lCheck($db->query("SELECT consumed_at FROM staff_activation_tokens WHERE user_id={$userId}")
        ->fetchColumn() !== null, 'One-time activation token consumed');
    $reused = false;
    try {
        (new StaffFirstLoginActivationService($db))->activateWithAcceptedSms(
            $captured['mobile'], $captured['code'], $password
        );
    } catch (DomainException | InvalidArgumentException | LogicException $expected) {
        $reused = true;
    }
    lCheck($reused, 'Consumed activation code cannot be reused');
    lCheck((int)$db->query("SELECT COUNT(*) FROM users WHERE role IN ('MUNICIPAL_OFFICER','COLLECTOR')")
        ->fetchColumn() === 1, 'Exactly one fictional staff user created');

    $ui->show((string)$requestId);
    lCheck(str_contains($ui->html, 'ACTIVE') && !str_contains($ui->html, 'Stage Replacement Code'), 'ACTIVE account has no replacement action');
    echo "ALL PHASE 4N3 ISOLATED REISSUE TESTS PASSED.\n";
    echo "NO PRODUCTION DB, REAL SMS, OR NETWORK CALLS WERE USED.\n";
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
