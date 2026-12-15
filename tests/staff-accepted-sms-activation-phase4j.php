<?php
declare(strict_types=1);

/** Phase 4J isolated SMS-to-activation integration. FAKE provider ONLY; no network calls. */
$root = dirname(__DIR__);
define('APP_ROOT', $root);
require_once $root . '/app/autoload.php';
require_once $root . '/tests/support/TestDatabase.php';

function phaseJCheck(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . PHP_EOL;
}
function phaseJDenied(callable $action, string $label): void
{
    try { $action(); }
    catch (DomainException|InvalidArgumentException|LogicException $error) {
        phaseJCheck(true, $label);
        return;
    }
    throw new RuntimeException('FAIL: ' . $label . ' was unexpectedly allowed.');
}

$name = 'ecolot_test_staff_activate_j_' . bin2hex(random_bytes(6));
$old = [];
foreach (['ECOLOT_STAFF_ONBOARDING_STAGE', 'ECOLOT_STAFF_ONBOARDING_DB',
    'ECOLOT_STAFF_DISPATCH_FAKE_TEST', 'ECOLOT_STAFF_DISPATCH_SEND',
    'ECOLOT_STAFF_SMS_SEND', 'ECOLOT_STAFF_DISPATCH_REVIEWED'] as $flag) {
    $old[$flag] = getenv($flag);
    putenv($flag);
}
$server = null;
$db = null;
$created = false;
$exitCode = 0;
try {
    if (preg_match('/^ecolot_test_staff_activate_j_[a-f0-9]{12}$/D', $name) !== 1) {
        throw new LogicException('Refusing non-disposable database name.');
    }
    $config = require $root . '/config/database.php';
    $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false];
    $server = new PDO(sprintf('mysql:host=%s;port=%s;charset=utf8mb4',
        $config['host'], $config['port']),
        (string) $config['username'], (string) $config['password'], $opts);
    $server->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created = true;
    echo "Created disposable database: {$name}\n";
    $db = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $config['host'], $config['port'], $name),
        (string) $config['username'], (string) $config['password'], $opts);
    $db->exec("SET time_zone = '+05:30'");
    phaseJCheck($db->query('SELECT DATABASE()')->fetchColumn() === $name,
        'Isolated disposable test database confirmed');
    TestDatabase::loadSchema($db);
    foreach (['20261122_staff_account_requests.sql',
        '20261122_staff_activation_tokens.sql',
        '20261122_staff_activation_sms_outbox.sql'] as $file) {
        $sql = file_get_contents($root . '/database/migrations/' . $file);
        if (!is_string($sql)) throw new RuntimeException('Missing migration fixture.');
        $db->exec($sql);
    }
    phaseJCheck((int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0,
        'No real users copied into test database');
    $db->exec("INSERT INTO users (user_id,full_name,mobile_number,password_hash,role,account_status)
        VALUES (1,'Fictional Admin','0710001001','unused','ADMIN','ACTIVE')");
    $db->exec('INSERT INTO administrators (user_id) VALUES (1)');
    [$native, $nativeErrors] = StaffApplicationService::validate([
        'full_name' => 'Fictional Online Collector', 'email' => 'ONLINE@example.test',
        'mobile_number' => '0770000003', 'requested_role' => 'COLLECTOR',
        'organization_name' => 'Fictional Council', 'employee_reference' => 'ONLINE-FIXTURE',
    ]);
    phaseJCheck($nativeErrors === [], 'Native application normalizes valid applicant details');
    $intake = new StaffApplicationService();
    $submission = bin2hex(random_bytes(32));
    $intake->submit($db, $native, $submission);
    $intake->submit($db, $native, $submission);
    $intake->submit($db, $native, bin2hex(random_bytes(32)));
    $nativeId = (int) $db->query("SELECT request_id FROM staff_account_requests
        WHERE source_system='NATIVE_WEB' AND request_status='PENDING' AND email='online@example.test'")->fetchColumn();
    phaseJCheck($nativeId > 0 && (int) $db->query("SELECT COUNT(*) FROM staff_account_requests WHERE source_system='NATIVE_WEB'")->fetchColumn() === 1
        && (int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1
        && (int) $db->query('SELECT COUNT(*) FROM staff_activation_tokens')->fetchColumn() === 0
        && (int) $db->query('SELECT COUNT(*) FROM staff_activation_sms_outbox')->fetchColumn() === 0,
        'Native intake and replays create one pending request without credentials or SMS');
    phaseJDenied(fn() => (new AdminStaffRequestReviewService($db))->review(
        $nativeId, 1, 'APPROVE', 'Fictional request without verification', false),
        'Native request still requires independent appointment verification');
    $importer = new StaffAccountRequestCsvImporter();
    phaseJCheck($importer->import(
        $root . '/docs/samples/staff-account-requests-sample.csv', $db)['inserted'] === 2,
        'Imported two fictional staff requests');
    foreach ([4] as $n) {
        $insert = $db->prepare(
            "INSERT INTO staff_account_requests
             (source_response_key, submitted_at, full_name, email, mobile_number,
              requested_role, organization_name, employee_reference)
             VALUES (:source, '2026-11-22 09:40:00', :name, :email, :mobile,
                     'COLLECTOR', 'Fictional Council', :ref)"
        );
        $insert->execute([
            'source' => hash('sha256', 'phase4i-fixture-' . $n),
            'name' => 'Fictional Collector ' . $n,
            'email' => 'fictional.' . $n . '@example.test',
            'mobile' => '0770000' . sprintf('%03d', $n),
            'ref' => 'PHASE4I-TEST-' . $n,
        ]);
    }
    $ids = array_map('intval', $db->query(
        'SELECT request_id FROM staff_account_requests ORDER BY request_id'
    )->fetchAll(PDO::FETCH_COLUMN));
    phaseJCheck(count($ids) === 4, 'Four distinct fictional requests ready');
    $review = new AdminStaffRequestReviewService($db);
    foreach ($ids as $id) {
        $review->review($id, 1, 'APPROVE',
            'Fictional test verification only, never use for real employment', true);
    }

    $key = base64_encode(random_bytes(32));
    $stager = new AdminApprovedStaffProvisioningService($db);
    putenv('ECOLOT_STAFF_ONBOARDING_STAGE=1');
    putenv('ECOLOT_STAFF_ONBOARDING_DB=' . $name);
    $jobs = [];
    foreach ($ids as $id) {
        $staged = $stager->stageApprovedWithEncryptedSms($id, 1, $key);
        phaseJCheck(!array_key_exists('activation_code', $staged),
            'No plaintext activation secret returned for request ' . $id);
        $jobs[] = (int) $staged['dispatch_id'];
    }
    putenv('ECOLOT_STAFF_ONBOARDING_STAGE');
    $dispatcher = new StaffActivationSmsDispatcher($db, $key);

    $fakeCalls = 0;
    $captured = []; // Test-only transient credentials, never logged or persisted.
    phaseJDenied(fn() => $dispatcher->dispatchNext(
        static function () use (&$fakeCalls): string { $fakeCalls++; return 'accepted'; }),
        'Default OFF refuses even fake transport');
    putenv('ECOLOT_STAFF_DISPATCH_FAKE_TEST=1');
    putenv('ECOLOT_STAFF_ONBOARDING_DB=ecolot_lk');
    phaseJDenied(fn() => $dispatcher->dispatchNext(
        static function () use (&$fakeCalls): string { $fakeCalls++; return 'accepted'; }),
        'Wrong database binding blocks SMS dispatch');
    putenv('ECOLOT_STAFF_ONBOARDING_DB=' . $name);
    phaseJDenied(fn() => $dispatcher->dispatchNext(),
        'Live gateway path disabled even in fake test environment');
    phaseJCheck($fakeCalls === 0, 'No fake or real submission on denied operations');

    $wrongKey = new StaffActivationSmsDispatcher($db, base64_encode(random_bytes(32)));
    phaseJDenied(fn() => $wrongKey->dispatchNext(
        static function () use (&$fakeCalls): string { $fakeCalls++; return 'accepted'; }),
        'Wrong AES-GCM key blocks before submission');
    phaseJCheck($fakeCalls === 0 && $db->query(
        'SELECT state FROM staff_activation_sms_outbox WHERE dispatch_id=' . $jobs[0]
    )->fetchColumn() === 'PENDING', 'Wrong key cannot consume the outbox job');

    $accept = $dispatcher->dispatchNext(
        static function (string $mobile, string $code) use (&$fakeCalls, &$captured): string {
            $fakeCalls++;
            $captured[$mobile] = $code;
            phaseJCheck(MobileNumber::normalize($mobile) !== null
                && preg_match('/^[0-9a-f]{32}$/D', $code) === 1,
                'Fake provider receives valid transient payload');
            return 'accepted';
        });
    phaseJCheck(is_array($accept) && $accept['dispatch_id'] === $jobs[0]
        && $accept['state'] === 'ACCEPTED'
        && $accept['provider_accepted'] === true
        && $accept['handset_delivered'] === false,
        'Provider acceptance is not handset-delivery confirmation');

    $reject = $dispatcher->dispatchNext(
        static function (string $mobile, string $code) use (&$fakeCalls, &$captured): string {
            $fakeCalls++;
            $captured[$mobile] = $code;
            return 'rejected';
        });
    phaseJCheck(is_array($reject) && $reject['dispatch_id'] === $jobs[1]
        && $reject['state'] === 'REJECTED',
        'Definitive fake provider rejection recorded once');

    $unknown = $dispatcher->dispatchNext(
        static function (string $mobile, string $code) use (&$fakeCalls, &$captured): string {
            $fakeCalls++;
            $captured[$mobile] = $code;
            throw new RuntimeException('Simulated ambiguous provider timeout');
        });
    phaseJCheck(is_array($unknown) && $unknown['dispatch_id'] === $jobs[2]
        && $unknown['state'] === 'UNKNOWN',
        'Ambiguous transport failure parked UNKNOWN, not retried');

    $db->exec('UPDATE staff_activation_tokens SET expires_at=DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 1 MINUTE)
        WHERE request_id=' . $ids[3]);
    $cancel = $dispatcher->dispatchNext(
        static function () use (&$fakeCalls): string {
            $fakeCalls++;
            throw new RuntimeException('Expired code must never reach fake provider');
        });
    phaseJCheck(is_array($cancel) && $cancel['dispatch_id'] === $jobs[3]
        && $cancel['state'] === 'CANCELLED',
        'Expired activation cancelled before provider submission');
    phaseJCheck($fakeCalls === 3,
        'Exactly three fake transport calls; no auto retry or expired sends');
    phaseJCheck($dispatcher->dispatchNext(
        static function () use (&$fakeCalls): string { $fakeCalls++; return 'accepted'; }) === null,
        'No ACCEPTED/REJECTED/UNKNOWN/CANCELLED job automatically resent');
    phaseJCheck($fakeCalls === 3, 'Second dispatch pass performed no provider call');

    $states = $db->query('SELECT state, attempt_count FROM staff_activation_sms_outbox ORDER BY dispatch_id')
        ->fetchAll(PDO::FETCH_ASSOC);
    phaseJCheck(array_column($states, 'state') === ['ACCEPTED','REJECTED','UNKNOWN','CANCELLED'],
        'Persisted states represent all four outcomes');
    phaseJCheck(array_map('intval', array_column($states, 'attempt_count')) === [1,1,1,0],
        'No duplicate attempts; cancelled job was never sent');
    $status = $db->query('SELECT sms_delivery_status FROM staff_account_requests ORDER BY request_id')
        ->fetchAll(PDO::FETCH_COLUMN);
    phaseJCheck($status === ['QUEUED','FAILED','QUEUED','FAILED'],
        'Legacy UI status records provider workflow, never handset delivery');
    phaseJCheck((int) $db->query("SELECT COUNT(*) FROM users WHERE account_status='ACTIVE'")
        ->fetchColumn() === 1, 'All provisioned staff accounts still PENDING');
    phaseJCheck((int) $db->query("SELECT COUNT(*) FROM audit_logs
        WHERE action_type='STAFF_SMS_OUTBOX_OUTCOME'")->fetchColumn() === 3,
        'Three provider outcomes audited without plaintext credentials');
    phaseJCheck((int) $db->query("SELECT COUNT(*) FROM audit_logs
        WHERE action_type='STAFF_SMS_OUTBOX_CANCELLED'")->fetchColumn() === 1,
        'Expired job cancellation audited');
    // Phase 4J: only a provider-ACCEPTED invitation may be redeemed.
    // We capture secrets only in this fake transport inside the disposable DB test.
    $phone = $db->prepare(
        'SELECT u.mobile_number, u.user_id FROM staff_account_requests r
         JOIN users u ON u.user_id=r.created_user_id WHERE r.request_id=?'
    );
    $phone->execute([$ids[0]]);
    $acceptedUser = $phone->fetch(PDO::FETCH_ASSOC);
    $phone->execute([$ids[1]]);
    $rejectedUser = $phone->fetch(PDO::FETCH_ASSOC);
    $phone->execute([$ids[2]]);
    $unknownUser = $phone->fetch(PDO::FETCH_ASSOC);
    phaseJCheck(is_array($acceptedUser) && is_array($rejectedUser) && is_array($unknownUser),
        'Three fictional pending accounts located');
    $acceptedMobile = (string)$acceptedUser['mobile_number'];
    $rejectedMobile = (string)$rejectedUser['mobile_number'];
    $unknownMobile = (string)$unknownUser['mobile_number'];
    phaseJCheck(isset($captured[$acceptedMobile], $captured[$rejectedMobile], $captured[$unknownMobile]),
        'Fake provider captured all three codes in process memory only');
    $password = 'Phase4J-UniquePassword!2026';
    $activate = new StaffFirstLoginActivationService($db);

    // Simulate an accepted job later parked for reconciliation: deny it.
    $db->prepare("UPDATE staff_activation_sms_outbox SET state='UNKNOWN' WHERE dispatch_id=?")
        ->execute([$jobs[0]]);
    phaseJDenied(static fn() => $activate->activateWithAcceptedSms(
        $acceptedMobile, $captured[$acceptedMobile], $password),
        'UNKNOWN outbox state cannot activate user even with valid code');
    $db->prepare("UPDATE staff_activation_sms_outbox SET state='ACCEPTED' WHERE dispatch_id=?")
        ->execute([$jobs[0]]);

    phaseJDenied(static fn() => $activate->activateWithAcceptedSms(
        $rejectedMobile, $captured[$rejectedMobile], $password),
        'REJECTED provider result cannot activate staff even with matching code');
    phaseJDenied(static fn() => $activate->activateWithAcceptedSms(
        $unknownMobile, $captured[$unknownMobile], $password),
        'UNKNOWN provider result cannot activate staff even with matching code');
    phaseJCheck((int)$db->query("SELECT COUNT(*) FROM users WHERE account_status='ACTIVE'")
        ->fetchColumn() === 1, 'Denied activations left all staff PENDING');

    $wrong = str_repeat('f', 32) === $captured[$acceptedMobile]
        ? str_repeat('e', 32) : str_repeat('f', 32);
    phaseJDenied(static fn() => $activate->activateWithAcceptedSms(
        $acceptedMobile, $wrong, $password),
        'Wrong code rejected even for accepted outbox job');
    $activated = $activate->activateWithAcceptedSms(
        $acceptedMobile, $captured[$acceptedMobile], $password);
    phaseJCheck((int)$activated['user_id'] === (int)$acceptedUser['user_id'],
        'Provider-accepted staff activation redeemed correctly');
    $checkUser = $db->prepare('SELECT account_status, must_change_password, password_hash FROM users WHERE user_id=?');
    $checkUser->execute([$acceptedUser['user_id']]);
    $active = $checkUser->fetch(PDO::FETCH_ASSOC);
    phaseJCheck($active['account_status'] === 'ACTIVE'
        && (int)$active['must_change_password'] === 0
        && password_verify($password, (string)$active['password_hash']),
        'Password stored securely and account activated exactly once');
    phaseJDenied(static fn() => $activate->activateWithAcceptedSms(
        $acceptedMobile, $captured[$acceptedMobile], $password),
        'Consumed code cannot activate twice');
    phaseJCheck((int)$db->query("SELECT COUNT(*) FROM audit_logs WHERE action_type='STAFF_ACCOUNT_ACTIVATED'")
        ->fetchColumn() === 1, 'Exactly one staff activation audit event');
    $db->prepare('UPDATE staff_activation_tokens SET expires_at=DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 1 MINUTE)
        WHERE request_id=?')->execute([$ids[1]]);
    phaseJDenied(static fn() => $activate->activateWithAcceptedSms(
        $rejectedMobile, $captured[$rejectedMobile], $password),
        'Expired code cannot activate after provider rejection');
    unset($captured, $wrong, $password);
    echo "\nALL PHASE 4J ACCEPTED-OUTBOX ACTIVATION TESTS PASSED.\n";
    echo "NO NETWORK OR REAL SMS WAS USED.\n";
} catch (Throwable $error) {
    $exitCode = 1;
    fwrite(STDERR, 'STOP: ' . $error->getMessage() . PHP_EOL);
} finally {
    foreach ($old as $key => $value) {
        if ($value === false) putenv($key); else putenv($key . '=' . $value);
    }
    $db = null;
    if ($created && $server instanceof PDO) {
        try {
            $server->exec("DROP DATABASE `{$name}`");
            echo "Cleaned up disposable database: {$name}\n";
        } catch (Throwable $error) {
            $exitCode = 1;
            fwrite(STDERR, 'WARNING: Could not clean test DB: ' . $error->getMessage() . PHP_EOL);
        }
    }
}
exit($exitCode);
