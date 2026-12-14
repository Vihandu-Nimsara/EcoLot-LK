<?php
declare(strict_types=1);

/** Phase 4H: disposable MariaDB integration; never writes to ecolot_lk. */
$root = dirname(__DIR__);
define('APP_ROOT', $root);
require_once $root . '/app/autoload.php';
require_once $root . '/tests/support/TestDatabase.php';

function stageHCheck(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . PHP_EOL;
}
function stageHDenied(callable $fn, string $label): void {
    try { $fn(); }
    catch (DomainException | InvalidArgumentException | LogicException $e) {
        stageHCheck(true, $label); return;
    }
    throw new RuntimeException('FAIL: ' . $label . ' was unexpectedly allowed');
}

$dbName = 'ecolot_test_staff_stage_h_' . bin2hex(random_bytes(6));
if (preg_match('/^ecolot_test_staff_stage_h_[a-f0-9]{12}$/D', $dbName) !== 1) {
    throw new LogicException('Invalid disposable database name.');
}
$savedStage = getenv('ECOLOT_STAFF_ONBOARDING_STAGE');
$savedDb = getenv('ECOLOT_STAFF_ONBOARDING_DB');
$server = null;
$db = null;
$created = false;
$exitCode = 0;
try {
    $cfg = require $root . '/config/database.php';
    $opts = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
             PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
             PDO::ATTR_EMULATE_PREPARES=>false];
    $server = new PDO(sprintf('mysql:host=%s;port=%s;charset=utf8mb4',
        $cfg['host'], $cfg['port']), (string)$cfg['username'], (string)$cfg['password'], $opts);
    $server->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created = true;
    echo "Created disposable database: {$dbName}\n";
    $db = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $cfg['host'], $cfg['port'], $dbName),
        (string)$cfg['username'], (string)$cfg['password'], $opts);
    $db->exec("SET time_zone = '+05:30'");
    stageHCheck($db->query('SELECT DATABASE()')->fetchColumn() === $dbName,
        'Only disposable database selected');
    TestDatabase::loadSchema($db);
    foreach ([
        '20261122_staff_account_requests.sql',
        '20261122_staff_activation_tokens.sql',
        '20261122_staff_activation_sms_outbox.sql',
    ] as $migration) {
        $sql = file_get_contents($root . '/database/migrations/' . $migration);
        if (!is_string($sql)) throw new RuntimeException('Missing migration: ' . $migration);
        $db->exec($sql);
    }
    stageHCheck((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0,
        'No actual accounts copied');
    $db->exec("INSERT INTO users (user_id,full_name,mobile_number,password_hash,role,account_status)
               VALUES (1,'Fictional Admin','0710001001','unused','ADMIN','ACTIVE')");
    $db->exec('INSERT INTO administrators(user_id) VALUES (1)');
    $importer = new StaffAccountRequestCsvImporter();
    stageHCheck($importer->import($root . '/docs/samples/staff-account-requests-sample.csv', $db)['inserted'] === 2,
        'Two fictional staff requests imported');
    $ids = array_map('intval', $db->query('SELECT request_id FROM staff_account_requests ORDER BY request_id')
        ->fetchAll(PDO::FETCH_COLUMN));
    $review = new AdminStaffRequestReviewService($db);
    $service = new AdminApprovedStaffProvisioningService($db);
    $keyBytes = random_bytes(32);
    $key = base64_encode($keyBytes);

    putenv('ECOLOT_STAFF_ONBOARDING_STAGE');
    putenv('ECOLOT_STAFF_ONBOARDING_DB');
    stageHDenied(fn() => $service->stageApprovedWithEncryptedSms($ids[0], 1, $key),
        'Default OFF blocks staging');
    putenv('ECOLOT_STAFF_ONBOARDING_STAGE=1');
    stageHDenied(fn() => $service->stageApprovedWithEncryptedSms($ids[0], 1, $key),
        'Missing explicit DB binding blocks staging');
    putenv('ECOLOT_STAFF_ONBOARDING_DB=ecolot_lk');
    stageHDenied(fn() => $service->stageApprovedWithEncryptedSms($ids[0], 1, $key),
        'Wrong DB binding blocks staging');
    putenv('ECOLOT_STAFF_ONBOARDING_DB=' . $dbName);
    stageHDenied(fn() => $service->stageApprovedWithEncryptedSms($ids[0], 1, 'badkey'),
        'Invalid encryption key blocks staging');
    stageHDenied(fn() => $service->stageApprovedWithEncryptedSms($ids[0], 1, $key),
        'Unapproved request denied');

    $review->review($ids[0], 1, 'APPROVE', 'Verified fictional officer appointment for integration testing', true);
    $review->review($ids[1], 1, 'APPROVE', 'Verified fictional collector appointment for integration testing', true);
    stageHDenied(fn() => $service->stageApprovedWithEncryptedSms($ids[0], 999, $key),
        'Non-admin denied');
    stageHCheck((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1,
        'Denied staging created no accounts');

    $createdOfficer = $service->stageApprovedWithEncryptedSms($ids[0], 1, $key);
    stageHCheck(!isset($createdOfficer['activation_code']),
        'One-time secret never returned to caller');
    stageHCheck($createdOfficer['role'] === 'MUNICIPAL_OFFICER',
        'Approved officer created via production-candidate method');
    $uid = (int)$createdOfficer['user_id'];
    $dispatch = (int)$createdOfficer['dispatch_id'];
    $sql = "SELECT u.account_status,u.must_change_password,r.created_user_id,r.sms_delivery_status,
                   t.activation_id,t.code_hash,d.state,d.encrypted_code_b64,d.nonce_b64,d.tag_b64
            FROM users u JOIN staff_account_requests r ON r.created_user_id=u.user_id
            JOIN staff_activation_tokens t ON t.user_id=u.user_id
            JOIN staff_activation_sms_outbox d ON d.user_id=u.user_id WHERE u.user_id={$uid}";
    $row = $db->query($sql)->fetch(PDO::FETCH_ASSOC);
    stageHCheck(is_array($row) && $row['account_status'] === 'PENDING'
        && (int)$row['must_change_password'] === 1 && (int)$row['created_user_id'] === $uid,
        'Account, request linkage, and token persisted atomically');
    stageHCheck($row['state'] === 'PENDING' && $row['sms_delivery_status'] === 'NOT_QUEUED',
        'SMS staged only: no delivery performed');
    $aad = 'EcoLotStaffSmsOutboxV1|' . $ids[0] . '|' . $uid . '|' . (int)$row['activation_id'];
    $clear = openssl_decrypt(base64_decode($row['encrypted_code_b64'], true), 'aes-256-gcm',
        $keyBytes, OPENSSL_RAW_DATA,
        base64_decode($row['nonce_b64'], true), base64_decode($row['tag_b64'], true), $aad);
    stageHCheck(is_string($clear) && preg_match('/^[0-9a-f]{32}$/D', $clear) === 1
        && hash('sha256', $clear) === $row['code_hash'],
        'AES-GCM decrypts only with matching AAD and secret matches hash');
    stageHCheck((int)$db->query("SELECT COUNT(*) FROM municipal_officers WHERE user_id={$uid}")->fetchColumn() === 1,
        'Officer profile persisted');
    stageHCheck((int)$db->query("SELECT COUNT(*) FROM audit_logs WHERE entity_id={$ids[0]} AND
        action_type IN ('STAFF_REQUEST_PROVISIONED','STAFF_SMS_OUTBOX_STAGED')")->fetchColumn() === 2,
        'Provisioning and SMS staging audited');
    stageHDenied(fn() => $service->stageApprovedWithEncryptedSms($ids[0], 1, $key),
        'Repeated provisioning denied');

    $beforeUsers = (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $beforeJobs = (int)$db->query('SELECT COUNT(*) FROM staff_activation_sms_outbox')->fetchColumn();
    $db->exec("CREATE TRIGGER stage_h_fail_outbox BEFORE INSERT ON staff_activation_sms_outbox
        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Injected outbox failure'");
    try {
        $service->stageApprovedWithEncryptedSms($ids[1], 1, $key);
        throw new RuntimeException('FAIL: Outbox failure unexpectedly committed.');
    } catch (PDOException $expected) {
        stageHCheck((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === $beforeUsers
            && (int)$db->query('SELECT COUNT(*) FROM staff_activation_sms_outbox')->fetchColumn() === $beforeJobs,
            'Outbox failure rolled back account and outbox job');
        stageHCheck($db->query("SELECT created_user_id FROM staff_account_requests WHERE request_id={$ids[1]}")
            ->fetchColumn() === null, 'Failed staging left no request link');
        stageHCheck((int)$db->query("SELECT COUNT(*) FROM audit_logs WHERE entity_id={$ids[1]}
            AND action_type IN ('STAFF_REQUEST_PROVISIONED','STAFF_SMS_OUTBOX_STAGED')")->fetchColumn() === 0,
            'Both audit writes rolled back after outbox failure');
    }
    $db->exec('DROP TRIGGER stage_h_fail_outbox');
    $collector = $service->stageApprovedWithEncryptedSms($ids[1], 1, $key);
    stageHCheck($collector['role'] === 'COLLECTOR' &&
        (int)$db->query('SELECT COUNT(*) FROM collectors WHERE user_id=' . (int)$collector['user_id'])
            ->fetchColumn() === 1, 'Collector profile staged after rollback test');
    stageHCheck((int)$db->query("SELECT COUNT(*) FROM users WHERE account_status='ACTIVE'")->fetchColumn() === 1,
        'Only fictional Admin is ACTIVE');
    stageHCheck((int)$db->query('SELECT COUNT(*) FROM staff_activation_sms_outbox')->fetchColumn() === 2,
        'Exactly one outbox job per provisioned request');
    echo "\nALL STAFF PHASE 4H ATOMIC STAGING TESTS PASSED.\n";
    echo "NO NETWORK OR REAL SMS WAS USED.\n";
} catch (Throwable $error) {
    $exitCode = 1;
    fwrite(STDERR, 'STOP: ' . $error->getMessage() . PHP_EOL);
} finally {
    foreach (['ECOLOT_STAFF_ONBOARDING_STAGE'=>$savedStage,
              'ECOLOT_STAFF_ONBOARDING_DB'=>$savedDb] as $k=>$v) {
        if ($v === false) putenv($k); else putenv($k . '=' . $v);
    }
    $db = null;
    if ($created && $server instanceof PDO) {
        try {
            $server->exec("DROP DATABASE `{$dbName}`");
            echo "Cleaned up disposable database: {$dbName}\n";
        } catch (Throwable $error) {
            $exitCode = 1;
            fwrite(STDERR, 'WARNING: Could not clean disposable database: ' . $error->getMessage() . PHP_EOL);
        }
    }
}
exit($exitCode);
