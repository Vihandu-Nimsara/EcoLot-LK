<?php
declare(strict_types=1);
/**
 * Phase 4B isolated integration checks. Creates/drops one random ecolot_test_* database.
 * Does not connect to or alter the real ecolot_lk database.
 */
$root = dirname(__DIR__);
define('APP_ROOT', $root);
require_once $root . '/app/autoload.php';
require_once $root . '/tests/support/TestDatabase.php';

function activationCheck(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo 'PASS: ' . $label . PHP_EOL;
}
function activationReject(callable $fn, string $label): void
{
    try {
        $fn();
    } catch (DomainException | InvalidArgumentException $expected) {
        activationCheck(true, $label);
        return;
    }
    throw new RuntimeException('FAIL: Unexpectedly allowed ' . $label);
}

$name = 'ecolot_test_staff_activate_' . bin2hex(random_bytes(6));
if (preg_match('/^ecolot_test_staff_activate_[0-9a-f]{12}$/D', $name) !== 1) {
    throw new RuntimeException('Unsafe database name.');
}
$server = null;
$db = null;
$created = false;
$exitCode = 0;
try {
    $cfg = require $root . '/config/database.php';
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    $dsn = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $cfg['host'], $cfg['port']);
    $server = new PDO($dsn, (string) $cfg['username'], (string) $cfg['password'], $options);
    $server->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created = true;
    echo 'Created disposable database: ' . $name . PHP_EOL;
    $db = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $cfg['host'], $cfg['port'], $name),
        (string) $cfg['username'], (string) $cfg['password'], $options
    );
    $db->exec("SET time_zone = '+05:30'");
    activationCheck($db->query('SELECT DATABASE()')->fetchColumn() === $name, 'Connected only to disposable database');
    TestDatabase::loadSchema($db);
    foreach (['20261122_staff_account_requests.sql', '20261122_staff_activation_tokens.sql'] as $file) {
        $content = file_get_contents($root . '/database/migrations/' . $file);
        if ($content === false) {
            throw new RuntimeException('Missing migration ' . $file);
        }
        $db->exec($content);
    }
    activationCheck((int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0, 'No real user accounts copied');
    $db->exec("INSERT INTO users (user_id, full_name, mobile_number, password_hash, role, account_status)
        VALUES (1, 'Demo CEA Admin', '0710001001', 'unused', 'ADMIN', 'ACTIVE')");
    $db->exec('INSERT INTO administrators (user_id) VALUES (1)');

    $importer = new StaffAccountRequestCsvImporter();
    $result = $importer->import($root . '/docs/samples/staff-account-requests-sample.csv', $db);
    activationCheck($result['inserted'] === 2, 'Fictional requests imported');
    $ids = array_map('intval', $db->query('SELECT request_id FROM staff_account_requests ORDER BY request_id')->fetchAll(PDO::FETCH_COLUMN));
    [$officerRequest, $collectorRequest] = $ids;
    $reviewer = new AdminStaffRequestReviewService($db);
    $provisioner = new AdminApprovedStaffProvisioningService($db);
    $activator = new StaffFirstLoginActivationService($db);
    $reviewer->review($officerRequest, 1, 'APPROVE', 'Verified fictional staff appointment for isolated testing', true);
    $reviewer->review($collectorRequest, 1, 'APPROVE', 'Verified fictional collector appointment for isolated testing', true);
    $officer = $provisioner->provision($officerRequest, 1);
    $collector = $provisioner->provision($collectorRequest, 1);
    $userLookup = $db->prepare('SELECT mobile_number, password_hash, account_status, must_change_password FROM users WHERE user_id = ?');
    $userLookup->execute([$officer['user_id']]);
    $pending = $userLookup->fetch(PDO::FETCH_ASSOC);
    activationCheck($pending !== false && $pending['account_status'] === 'PENDING', 'Account starts PENDING');
    $phone = (string) $pending['mobile_number'];
    $secret = (string) $officer['activation_code'];
    $password = 'StrongTestPassword-2026!';

    activationReject(fn () => $activator->activate($phone, $secret, 'short'), 'Weak password rejected');
    activationReject(fn () => $activator->activate('0770000999', $secret, $password), 'Unknown mobile rejected');
    $bad = str_repeat('f', 32) === $secret ? str_repeat('e', 32) : str_repeat('f', 32);
    activationReject(fn () => $activator->activate($phone, $bad, $password), 'Incorrect activation code rejected');
    $tokenLookup = $db->prepare('SELECT attempt_count, consumed_at, expires_at FROM staff_activation_tokens WHERE user_id = ?');
    $tokenLookup->execute([$officer['user_id']]);
    $token = $tokenLookup->fetch(PDO::FETCH_ASSOC);
    activationCheck($token !== false && (int) $token['attempt_count'] === 1
        && $token['consumed_at'] === null, 'Failed attempt recorded persistently');
    $userLookup->execute([$officer['user_id']]);
    $stillPending = $userLookup->fetch(PDO::FETCH_ASSOC);
    activationCheck($stillPending['account_status'] === 'PENDING'
        && $stillPending['password_hash'] === $pending['password_hash'], 'Rejected attempts never activate account or change password');

    $activated = $activator->activate($phone, $secret, $password);
    activationCheck($activated['user_id'] === $officer['user_id']
        && $activated['role'] === 'MUNICIPAL_OFFICER', 'Valid one-time code activates correct staff member');
    $userLookup->execute([$officer['user_id']]);
    $active = $userLookup->fetch(PDO::FETCH_ASSOC);
    activationCheck($active['account_status'] === 'ACTIVE'
        && (int) $active['must_change_password'] === 0
        && password_verify($password, (string) $active['password_hash'])
        && $active['password_hash'] !== $password, 'Strong password hashed and mandatory setup completed');
    $tokenLookup->execute([$officer['user_id']]);
    $used = $tokenLookup->fetch(PDO::FETCH_ASSOC);
    activationCheck($used['consumed_at'] !== null, 'Activation credential marked consumed');
    activationReject(fn () => $activator->activate($phone, $secret, $password), 'Reusing one-time activation is denied');
    activationCheck((int) $db->query("SELECT COUNT(*) FROM audit_logs WHERE action_type='STAFF_ACCOUNT_ACTIVATED'")->fetchColumn() === 1,
        'Exactly one self-activation audit event');

    $collectorId = (int) $collector['user_id'];
    $expire = $db->prepare('UPDATE staff_activation_tokens SET expires_at = DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 1 MINUTE) WHERE user_id = ?');
    $expire->execute([$collectorId]);
    $userLookup->execute([$collectorId]);
    $collectorInfo = $userLookup->fetch(PDO::FETCH_ASSOC);
    activationReject(fn () => $activator->activate((string) $collectorInfo['mobile_number'], (string) $collector['activation_code'], $password), 'Expired token denied');
    $userLookup->execute([$collectorId]);
    activationCheck($userLookup->fetch(PDO::FETCH_ASSOC)['account_status'] === 'PENDING', 'Expired token does not activate account');

    // Helper for extra fictional approved requests.
    $create = $db->prepare("INSERT INTO staff_account_requests
       (source_response_key, submitted_at, full_name, email, mobile_number,
        requested_role, organization_name, employee_reference)
       VALUES (:hash, '2026-11-22 14:00:00', :full_name, :email, :mobile,
               'COLLECTOR', 'Fictional Local Authority', 'TEST-REF')");
    $make = static function (string $tag, string $mobile) use ($db, $create, $reviewer, $provisioner): array {
        $create->execute([
            'hash' => hash('sha256', 'staff-activate-' . $tag),
            'full_name' => 'Fictional ' . $tag,
            'email' => strtolower($tag) . '@example.test',
            'mobile' => $mobile,
        ]);
        $id = (int) $db->lastInsertId();
        $reviewer->review($id, 1, 'APPROVE', 'Fictional independent appointment verification for test', true);
        return $provisioner->provision($id, 1);
    };
    $locked = $make('Lockout', '0770000990');
    $userLookup->execute([$locked['user_id']]);
    $lockedMobile = (string) $userLookup->fetch(PDO::FETCH_ASSOC)['mobile_number'];
    $incorrect = str_repeat('f', 32) === $locked['activation_code'] ? str_repeat('e', 32) : str_repeat('f', 32);
    for ($i = 0; $i < 5; $i++) {
        activationReject(fn () => $activator->activate($lockedMobile, $incorrect, $password), 'Wrong code attempt ' . ($i + 1) . ' rejected');
    }
    $tokenLookup->execute([$locked['user_id']]);
    activationCheck((int) $tokenLookup->fetch(PDO::FETCH_ASSOC)['attempt_count'] === 5, 'Maximum failed attempts reached');
    activationReject(fn () => $activator->activate($lockedMobile, (string) $locked['activation_code'], $password), 'Correct code denied after lockout');
    $userLookup->execute([$locked['user_id']]);
    activationCheck($userLookup->fetch(PDO::FETCH_ASSOC)['account_status'] === 'PENDING', 'Locked user remains PENDING');

    $rollback = $make('AuditRollback', '0770000991');
    $userLookup->execute([$rollback['user_id']]);
    $rollbackInfo = $userLookup->fetch(PDO::FETCH_ASSOC);
    $db->exec("CREATE TRIGGER test_activation_fail_audit BEFORE INSERT ON audit_logs
        FOR EACH ROW
        BEGIN
          IF NEW.action_type = 'STAFF_ACCOUNT_ACTIVATED' THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Disposable test: activation audit disabled';
          END IF;
        END");
    try {
        $activator->activate((string) $rollbackInfo['mobile_number'], (string) $rollback['activation_code'], $password);
        throw new RuntimeException('FAIL: Audit failure did not block activation.');
    } catch (PDOException $expected) {
        $userLookup->execute([$rollback['user_id']]);
        $unchanged = $userLookup->fetch(PDO::FETCH_ASSOC);
        $tokenLookup->execute([$rollback['user_id']]);
        $unchangedToken = $tokenLookup->fetch(PDO::FETCH_ASSOC);
        activationCheck($unchanged['account_status'] === 'PENDING'
            && $unchanged['password_hash'] === $rollbackInfo['password_hash']
            && (int) $unchanged['must_change_password'] === 1
            && $unchangedToken['consumed_at'] === null, 'Audit failure atomically rolls back password and token');
    }

    activationCheck($db->query("SELECT COUNT(*) FROM users WHERE role = 'MUNICIPAL_OFFICER' AND account_status = 'ACTIVE'")->fetchColumn() === 1,
        'Only validated staff activation produced an ACTIVE officer');
    activationCheck($db->query("SELECT COUNT(*) FROM staff_account_requests WHERE sms_delivery_status != 'NOT_QUEUED'")->fetchColumn() === 0,
        'No SMS provider or delivery state touched');
    echo PHP_EOL . 'ALL STAFF ACTIVATION INTEGRATION TESTS PASSED.' . PHP_EOL;
} catch (Throwable $error) {
    $exitCode = 1;
    fwrite(STDERR, 'STOP: ' . $error->getMessage() . PHP_EOL);
} finally {
    $db = null;
    if ($created && $server instanceof PDO) {
        try {
            $server->exec("DROP DATABASE `{$name}`");
            echo 'Cleaned up disposable database: ' . $name . PHP_EOL;
        } catch (Throwable $error) {
            $exitCode = 1;
            fwrite(STDERR, 'WARNING: Could not clean disposable database ' . $name . ': ' . $error->getMessage() . PHP_EOL);
        }
    }
}
exit($exitCode);
