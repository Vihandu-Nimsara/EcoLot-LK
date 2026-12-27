<?php
declare(strict_types=1);
/**
 * Creates and drops ONLY a unique disposable MariaDB database.
 * Does not touch ecolot_lk, Admin UI, or real staff accounts.
 */
$root = dirname(__DIR__);
define('APP_ROOT', $root);
require_once $root . '/app/autoload.php';
require_once $root . '/tests/support/TestDatabase.php';

function provisionCheck(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo 'PASS: ' . $label . PHP_EOL;
}
function provisionReject(callable $operation, string $label): void
{
    try {
        $operation();
    } catch (DomainException | InvalidArgumentException $expected) {
        provisionCheck(true, $label);
        return;
    }
    throw new RuntimeException('FAIL: ' . $label . ' was unexpectedly accepted');
}

$databaseName = 'ecolot_test_staff_provision_' . bin2hex(random_bytes(6));
if (preg_match('/^ecolot_test_staff_provision_[a-f0-9]{12}$/', $databaseName) !== 1) {
    throw new RuntimeException('Unsafe database name.');
}
$server = null;
$db = null;
$created = false;
$exitCode = 0;
try {
    $cfg = require $root . '/config/database.php';
    $opts = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    $dsn = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $cfg['host'], $cfg['port']);
    $server = new PDO($dsn, (string) $cfg['username'], (string) $cfg['password'], $opts);
    $server->exec("CREATE DATABASE `{$databaseName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created = true;
    echo 'Created disposable database: ' . $databaseName . PHP_EOL;
    $db = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $cfg['host'], $cfg['port'], $databaseName),
        (string) $cfg['username'], (string) $cfg['password'], $opts
    );
    $db->exec("SET time_zone = '+05:30'");
    provisionCheck($db->query('SELECT DATABASE()')->fetchColumn() === $databaseName, 'Only disposable DB selected');

    TestDatabase::loadSchema($db);
    foreach ([
        '20261122_staff_account_requests.sql',
        '20261122_staff_activation_tokens.sql',
    ] as $migrationFile) {
        $migration = file_get_contents($root . '/database/migrations/' . $migrationFile);
        if ($migration === false) {
            throw new RuntimeException('Missing migration: ' . $migrationFile);
        }
        $db->exec($migration);
    }
    provisionCheck((int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0, 'No real users copied');

    $db->exec("INSERT INTO users (user_id, full_name, mobile_number, password_hash, role, account_status) VALUES
         (1, 'Active CEA Admin', '0710001001', 'unused', 'ADMIN', 'ACTIVE'),
         (2, 'Inactive CEA Admin', '0710001002', 'unused', 'ADMIN', 'SUSPENDED'),
         (3, 'Other User', '0710001003', 'unused', 'PUBLIC_USER', 'ACTIVE')");
    $db->exec('INSERT INTO administrators (user_id) VALUES (1), (2)');
    $importer = new StaffAccountRequestCsvImporter();
    $importResult = $importer->import($root . '/docs/samples/staff-account-requests-sample.csv', $db);
    provisionCheck($importResult['inserted'] === 2, 'Two fictional requests imported');
    $requestIds = array_map('intval', $db->query('SELECT request_id FROM staff_account_requests ORDER BY request_id')->fetchAll(PDO::FETCH_COLUMN));
    [$officerRequestId, $collectorRequestId] = $requestIds;
    $reviewer = new AdminStaffRequestReviewService($db);
    $provisioner = new AdminApprovedStaffProvisioningService($db);

    provisionReject(fn () => $provisioner->provision($officerRequestId, 1), 'PENDING request cannot create user');
    $reviewer->review($officerRequestId, 1, 'APPROVE', 'Verified test officer against fictional appointment record', true);
    provisionReject(fn () => $provisioner->provision($officerRequestId, 3), 'Non-admin cannot provision');
    provisionReject(fn () => $provisioner->provision($officerRequestId, 2), 'Inactive admin cannot provision');
    provisionCheck((int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 3, 'Denied operations create no users');

    $officer = $provisioner->provision($officerRequestId, 1);
    provisionCheck($officer['role'] === 'MUNICIPAL_OFFICER'
        && preg_match('/^[0-9a-f]{32}$/', $officer['activation_code']) === 1, 'Officer provisioned with random one-time secret');
    $newOfficer = (int) $officer['user_id'];
    $users = $db->query("SELECT user_id, role, account_status, must_change_password, password_hash
                         FROM users WHERE role = 'MUNICIPAL_OFFICER'")->fetch(PDO::FETCH_ASSOC);
    provisionCheck($users !== false && (int) $users['user_id'] === $newOfficer
        && $users['account_status'] === 'PENDING'
        && (int) $users['must_change_password'] === 1
        && !password_verify($officer['activation_code'], (string) $users['password_hash']),
        'New officer cannot login before activation');
    provisionCheck((int) $db->query("SELECT COUNT(*) FROM municipal_officers WHERE user_id = {$newOfficer}")->fetchColumn() === 1,
        'Officer profile created');
    $tokenStmt = $db->prepare('SELECT code_hash, expires_at, consumed_at, attempt_count FROM staff_activation_tokens WHERE user_id = :id');
    $tokenStmt->execute(['id' => $newOfficer]);
    $officerToken = $tokenStmt->fetch(PDO::FETCH_ASSOC);
    provisionCheck($officerToken !== false
        && hash('sha256', $officer['activation_code']) === $officerToken['code_hash']
        && $officerToken['code_hash'] !== $officer['activation_code']
        && $officerToken['consumed_at'] === null
        && (int) $officerToken['attempt_count'] === 0
        && $officerToken['expires_at'] === $officer['expires_at'],
        'Only hash stored; activation has expiry and no uses');
    provisionCheck($db->query("SELECT sms_delivery_status FROM staff_account_requests WHERE request_id = {$officerRequestId}")->fetchColumn() === 'NOT_QUEUED',
        'No SMS queued or sent');
    provisionReject(fn () => $provisioner->provision($officerRequestId, 1), 'Duplicate provisioning denied');
    provisionCheck((int) $db->query("SELECT COUNT(*) FROM audit_logs WHERE action_type = 'STAFF_REQUEST_PROVISIONED'")->fetchColumn() === 1,
        'Exactly one provisioning audit event');

    $reviewer->review($collectorRequestId, 1, 'APPROVE', 'Verified test collector against fictional appointment record', true);
    $collector = $provisioner->provision($collectorRequestId, 1);
    provisionCheck($collector['role'] === 'COLLECTOR'
        && (int) $db->query("SELECT COUNT(*) FROM collectors WHERE user_id = " . (int) $collector['user_id'])->fetchColumn() === 1,
        'Collector profile created under correct table');
    provisionCheck((int) $db->query("SELECT COUNT(*) FROM users WHERE account_status = 'PENDING' AND must_change_password = 1")->fetchColumn() === 2,
        'Both new staff accounts remain PENDING');

    $writeRequest = $db->prepare("INSERT INTO staff_account_requests
       (source_response_key, submitted_at, full_name, email, mobile_number,
        requested_role, organization_name, employee_reference)
       VALUES (:key, '2026-11-22 14:00:00', :name, :email, :mobile,
        'COLLECTOR', 'Fictional Council', 'TEST-STAFF-1')");
    $writeRequest->execute([
        'key' => hash('sha256', 'test-staff-duplicate-contact'),
        'name' => 'Duplicate Contact',
        'email' => 'another@example.test',
        'mobile' => '0770000101', // Existing new officer mobile.
    ]);
    $dupId = (int) $db->lastInsertId();
    $reviewer->review($dupId, 1, 'APPROVE', 'Verified separately using fictional employment reference', true);
    provisionReject(fn () => $provisioner->provision($dupId, 1), 'Existing mobile cannot be reused');
    provisionCheck($db->query("SELECT created_user_id FROM staff_account_requests WHERE request_id = {$dupId}")->fetchColumn() === null,
        'Failed duplicate has no linked account');

    // Guard against a request changed directly in the DB without Phase 3 audit history.
    $writeRequest->execute([
        'key' => hash('sha256', 'test-staff-forged-review'),
        'name' => 'No Audit Actor',
        'email' => 'no-audit@example.test',
        'mobile' => '0770000900',
    ]);
    $forgedId = (int) $db->lastInsertId();
    $db->exec("UPDATE staff_account_requests
              SET request_status='APPROVED', reviewed_by_admin_user_id=1,
                  reviewed_at=CURRENT_TIMESTAMP, review_note='Test data manually altered'
              WHERE request_id={$forgedId}");
    provisionReject(fn () => $provisioner->provision($forgedId, 1), 'Missing review audit blocks provisioning');

    // Inject failure AFTER profile + activation + request link and verify full rollback.
    $writeRequest->execute([
        'key' => hash('sha256', 'test-staff-audit-failure'),
        'name' => 'Rollback Test',
        'email' => 'rollback@example.test',
        'mobile' => '0770000901',
    ]);
    $rollbackId = (int) $db->lastInsertId();
    $reviewer->review($rollbackId, 1, 'APPROVE', 'Verified fictional appointment for rollback scenario', true);
    $beforeUsers = (int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $beforeTokens = (int) $db->query('SELECT COUNT(*) FROM staff_activation_tokens')->fetchColumn();
    // Block INSERT only: leave the existing approval audit SELECT working.
    $db->exec("CREATE TRIGGER staff_test_fail_audit BEFORE INSERT ON audit_logs
                FOR EACH ROW SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Disposable test: audit insert blocked'");
    try {
        $provisioner->provision($rollbackId, 1);
        throw new RuntimeException('Expected audit insert failure but provisioning succeeded.');
    } catch (PDOException $expected) {
        provisionCheck((int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === $beforeUsers
            && (int) $db->query('SELECT COUNT(*) FROM staff_activation_tokens')->fetchColumn() === $beforeTokens
            && $db->query("SELECT created_user_id FROM staff_account_requests WHERE request_id = {$rollbackId}")->fetchColumn() === null,
            'Audit failure rolls back user, profile, code and request linkage');
    }

    echo PHP_EOL . 'ALL STAFF PROVISIONING INTEGRATION TESTS PASSED.' . PHP_EOL;
} catch (Throwable $error) {
    $exitCode = 1;
    fwrite(STDERR, 'STOP: ' . $error->getMessage() . PHP_EOL);
} finally {
    $db = null;
    if ($created && $server instanceof PDO) {
        try {
            $server->exec("DROP DATABASE `{$databaseName}`");
            echo 'Cleaned up disposable database: ' . $databaseName . PHP_EOL;
        } catch (Throwable $error) {
            $exitCode = 1;
            fwrite(STDERR, 'WARNING: Could not clean disposable database ' . $databaseName . ': ' . $error->getMessage() . PHP_EOL);
        }
    }
}
exit($exitCode);
