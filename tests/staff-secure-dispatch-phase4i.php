<?php
declare(strict_types=1);

/** Phase 4I isolated MariaDB integration. FAKE provider ONLY; no network calls. */
$root = dirname(__DIR__);
define('APP_ROOT', $root);
require_once $root . '/app/autoload.php';
require_once $root . '/tests/support/TestDatabase.php';

function phaseICheck(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . PHP_EOL;
}
function phaseIDenied(callable $action, string $label): void
{
    try { $action(); }
    catch (DomainException|InvalidArgumentException|LogicException $error) {
        phaseICheck(true, $label);
        return;
    }
    throw new RuntimeException('FAIL: ' . $label . ' was unexpectedly allowed.');
}

$name = 'ecolot_test_staff_dispatch_i_' . bin2hex(random_bytes(6));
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
    if (preg_match('/^ecolot_test_staff_dispatch_i_[a-f0-9]{12}$/D', $name) !== 1) {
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
    phaseICheck($db->query('SELECT DATABASE()')->fetchColumn() === $name,
        'Isolated disposable test database confirmed');
    TestDatabase::loadSchema($db);
    foreach (['20261122_staff_account_requests.sql',
        '20261122_staff_activation_tokens.sql',
        '20261122_staff_activation_sms_outbox.sql'] as $file) {
        $sql = file_get_contents($root . '/database/migrations/' . $file);
        if (!is_string($sql)) throw new RuntimeException('Missing migration fixture.');
        $db->exec($sql);
    }
    phaseICheck((int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0,
        'No real users copied into test database');
    $db->exec("INSERT INTO users (user_id,full_name,mobile_number,password_hash,role,account_status)
        VALUES (1,'Fictional Admin','0710001001','unused','ADMIN','ACTIVE')");
    $db->exec('INSERT INTO administrators (user_id) VALUES (1)');
    $importer = new StaffAccountRequestCsvImporter();
    phaseICheck($importer->import(
        $root . '/docs/samples/staff-account-requests-sample.csv', $db)['inserted'] === 2,
        'Imported two fictional staff requests');
    foreach ([3, 4] as $n) {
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
    phaseICheck(count($ids) === 4, 'Four distinct fictional requests ready');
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
        phaseICheck(!array_key_exists('activation_code', $staged),
            'No plaintext activation secret returned for request ' . $id);
        $jobs[] = (int) $staged['dispatch_id'];
    }
    putenv('ECOLOT_STAFF_ONBOARDING_STAGE');
    $dispatcher = new StaffActivationSmsDispatcher($db, $key);

    $fakeCalls = 0;
    phaseIDenied(fn() => $dispatcher->dispatchNext(
        static function () use (&$fakeCalls): string { $fakeCalls++; return 'accepted'; }),
        'Default OFF refuses even fake transport');
    putenv('ECOLOT_STAFF_DISPATCH_FAKE_TEST=1');
    putenv('ECOLOT_STAFF_ONBOARDING_DB=ecolot_lk');
    phaseIDenied(fn() => $dispatcher->dispatchNext(
        static function () use (&$fakeCalls): string { $fakeCalls++; return 'accepted'; }),
        'Wrong database binding blocks SMS dispatch');
    putenv('ECOLOT_STAFF_ONBOARDING_DB=' . $name);
    phaseIDenied(fn() => $dispatcher->dispatchNext(),
        'Live gateway path disabled even in fake test environment');
    phaseICheck($fakeCalls === 0, 'No fake or real submission on denied operations');

    $wrongKey = new StaffActivationSmsDispatcher($db, base64_encode(random_bytes(32)));
    phaseIDenied(fn() => $wrongKey->dispatchNext(
        static function () use (&$fakeCalls): string { $fakeCalls++; return 'accepted'; }),
        'Wrong AES-GCM key blocks before submission');
    phaseICheck($fakeCalls === 0 && $db->query(
        'SELECT state FROM staff_activation_sms_outbox WHERE dispatch_id=' . $jobs[0]
    )->fetchColumn() === 'PENDING', 'Wrong key cannot consume the outbox job');

    $accept = $dispatcher->dispatchNext(
        static function (string $mobile, string $code) use (&$fakeCalls): string {
            $fakeCalls++;
            phaseICheck(MobileNumber::normalize($mobile) !== null
                && preg_match('/^[0-9a-f]{32}$/D', $code) === 1,
                'Fake provider receives valid transient payload');
            return 'accepted';
        });
    phaseICheck(is_array($accept) && $accept['dispatch_id'] === $jobs[0]
        && $accept['state'] === 'ACCEPTED'
        && $accept['provider_accepted'] === true
        && $accept['handset_delivered'] === false,
        'Provider acceptance is not handset-delivery confirmation');

    $reject = $dispatcher->dispatchNext(
        static function () use (&$fakeCalls): string { $fakeCalls++; return 'rejected'; });
    phaseICheck(is_array($reject) && $reject['dispatch_id'] === $jobs[1]
        && $reject['state'] === 'REJECTED',
        'Definitive fake provider rejection recorded once');

    $unknown = $dispatcher->dispatchNext(
        static function () use (&$fakeCalls): string {
            $fakeCalls++;
            throw new RuntimeException('Simulated ambiguous provider timeout');
        });
    phaseICheck(is_array($unknown) && $unknown['dispatch_id'] === $jobs[2]
        && $unknown['state'] === 'UNKNOWN',
        'Ambiguous transport failure parked UNKNOWN, not retried');

    $db->exec('UPDATE staff_activation_tokens SET expires_at=DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 1 MINUTE)
        WHERE request_id=' . $ids[3]);
    $cancel = $dispatcher->dispatchNext(
        static function () use (&$fakeCalls): string {
            $fakeCalls++;
            throw new RuntimeException('Expired code must never reach fake provider');
        });
    phaseICheck(is_array($cancel) && $cancel['dispatch_id'] === $jobs[3]
        && $cancel['state'] === 'CANCELLED',
        'Expired activation cancelled before provider submission');
    phaseICheck($fakeCalls === 3,
        'Exactly three fake transport calls; no auto retry or expired sends');
    phaseICheck($dispatcher->dispatchNext(
        static function () use (&$fakeCalls): string { $fakeCalls++; return 'accepted'; }) === null,
        'No ACCEPTED/REJECTED/UNKNOWN/CANCELLED job automatically resent');
    phaseICheck($fakeCalls === 3, 'Second dispatch pass performed no provider call');

    $states = $db->query('SELECT state, attempt_count FROM staff_activation_sms_outbox ORDER BY dispatch_id')
        ->fetchAll(PDO::FETCH_ASSOC);
    phaseICheck(array_column($states, 'state') === ['ACCEPTED','REJECTED','UNKNOWN','CANCELLED'],
        'Persisted states represent all four outcomes');
    phaseICheck(array_map('intval', array_column($states, 'attempt_count')) === [1,1,1,0],
        'No duplicate attempts; cancelled job was never sent');
    $status = $db->query('SELECT sms_delivery_status FROM staff_account_requests ORDER BY request_id')
        ->fetchAll(PDO::FETCH_COLUMN);
    phaseICheck($status === ['QUEUED','FAILED','QUEUED','FAILED'],
        'Legacy UI status records provider workflow, never handset delivery');
    phaseICheck((int) $db->query("SELECT COUNT(*) FROM users WHERE account_status='ACTIVE'")
        ->fetchColumn() === 1, 'All provisioned staff accounts still PENDING');
    phaseICheck((int) $db->query("SELECT COUNT(*) FROM audit_logs
        WHERE action_type='STAFF_SMS_OUTBOX_OUTCOME'")->fetchColumn() === 3,
        'Three provider outcomes audited without plaintext credentials');
    phaseICheck((int) $db->query("SELECT COUNT(*) FROM audit_logs
        WHERE action_type='STAFF_SMS_OUTBOX_CANCELLED'")->fetchColumn() === 1,
        'Expired job cancellation audited');
    echo "\nALL PHASE 4I FAKE SMS DISPATCH INTEGRATION TESTS PASSED.\n";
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
