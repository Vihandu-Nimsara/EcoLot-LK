<?php
declare(strict_types=1);
require_once __DIR__ . '/support/StaffActivationDeliverySimulation.php';

/** Disposable MariaDB integration test; never sends network SMS or changes ecolot_lk. */
$root = dirname(__DIR__);
define('APP_ROOT', $root);
require_once $root . '/app/autoload.php';
require_once $root . '/tests/support/TestDatabase.php';

function verifyStaffDelivery(bool $condition, string $label): void
{
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . PHP_EOL;
}
function expectStaffDeliveryDenied(callable $action, string $label): void
{
    try { $action(); }
    catch (DomainException | InvalidArgumentException $e) {
        verifyStaffDelivery(true, $label);
        return;
    }
    throw new RuntimeException('FAIL: ' . $label . ' was unexpectedly allowed');
}

$name = 'ecolot_test_staff_delivery_' . bin2hex(random_bytes(6));
$server = null;
$db = null;
$created = false;
$oldFlag = getenv('ECOLOT_STAFF_DELIVERY_SIMULATION');
$exit = 0;
try {
    $cfg = require $root . '/config/database.php';
    $opts = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES=>false];
    $server = new PDO(sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $cfg['host'], $cfg['port']),
        (string) $cfg['username'], (string) $cfg['password'], $opts);
    if (preg_match('/^ecolot_test_staff_delivery_[a-f0-9]{12}$/D', $name) !== 1) {
        throw new LogicException('Unexpected test database name.');
    }
    $server->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created = true;
    echo "Created disposable database: {$name}\n";
    $db = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $cfg['host'], $cfg['port'], $name),
        (string) $cfg['username'], (string) $cfg['password'], $opts);
    $db->exec("SET time_zone = '+05:30'");
    verifyStaffDelivery($db->query('SELECT DATABASE()')->fetchColumn() === $name, 'Only disposable database selected');
    TestDatabase::loadSchema($db);
    foreach (['20261122_staff_account_requests.sql', '20261122_staff_activation_tokens.sql'] as $filename) {
        $migration = file_get_contents($root . '/database/migrations/' . $filename);
        if ($migration === false) throw new RuntimeException('Missing migration: ' . $filename);
        $db->exec($migration);
    }
    verifyStaffDelivery((int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0,
        'No real accounts copied');
    $db->exec("INSERT INTO users (user_id, full_name, mobile_number, password_hash, role, account_status)
               VALUES (1, 'Demo Admin', '0710001001', 'unused', 'ADMIN', 'ACTIVE')");
    $db->exec('INSERT INTO administrators (user_id) VALUES (1)');
    $importer = new StaffAccountRequestCsvImporter();
    verifyStaffDelivery($importer->import($root . '/docs/samples/staff-account-requests-sample.csv', $db)['inserted'] === 2,
        'Two fictional staff requests imported');
    [$firstId, $secondId] = array_map('intval',
        $db->query('SELECT request_id FROM staff_account_requests ORDER BY request_id')->fetchAll(PDO::FETCH_COLUMN));
    $review = new AdminStaffRequestReviewService($db);
    $fakeOutcome = 'accepted';
    $transmissions = [];
    $fake = static function (string $mobile, string $code) use (&$fakeOutcome, &$transmissions): string {
        $transmissions[] = ['mobile'=>$mobile, 'code'=>$code]; // test memory only
        return $fakeOutcome;
    };
    $flow = new StaffActivationDeliverySimulation($db, $fake);
    putenv('ECOLOT_STAFF_DELIVERY_SIMULATION');
    expectStaffDeliveryDenied(fn () => $flow->provisionAndSimulate($firstId, 1),
        'Simulation OFF by default');
    verifyStaffDelivery(count($transmissions) === 0, 'Default-off guard blocks all sends');
    putenv('ECOLOT_STAFF_DELIVERY_SIMULATION=1');
    expectStaffDeliveryDenied(fn () => $flow->provisionAndSimulate($firstId, 1),
        'Pending unapproved request blocked');
    $review->review($firstId, 1, 'APPROVE', 'Independently verified fictional appointment for tests', true);
    $result = $flow->provisionAndSimulate($firstId, 1);
    verifyStaffDelivery($result['outcome'] === 'accepted' && count($transmissions) === 1,
        'Approved request simulated one accepted submission');
    $userId = $result['user_id'];
    verifyStaffDelivery($db->query("SELECT account_status FROM users WHERE user_id={$userId}")->fetchColumn() === 'PENDING',
        'Provider acceptance never activates account');
    verifyStaffDelivery($db->query("SELECT sms_delivery_status FROM staff_account_requests WHERE request_id={$firstId}")->fetchColumn() === 'QUEUED',
        'Provider acceptance is queued, not handset-delivered');
    $savedHash = $db->query("SELECT code_hash FROM staff_activation_tokens WHERE user_id={$userId}")->fetchColumn();
    verifyStaffDelivery($savedHash === hash('sha256', $transmissions[0]['code'])
        && !str_contains((string) $savedHash, $transmissions[0]['code']),
        'Only activation hash persisted');
    expectStaffDeliveryDenied(fn () => $flow->provisionAndSimulate($firstId, 1),
        'Second provisioning and duplicate SMS blocked');
    verifyStaffDelivery(count($transmissions) === 1, 'No duplicate submission occurred');

    $review->review($secondId, 1, 'APPROVE', 'Independently verified fictional collector for tests', true);
    $fakeOutcome = 'rejected';
    $failure = $flow->provisionAndSimulate($secondId, 1);
    verifyStaffDelivery($failure['outcome'] === 'rejected', 'Explicit provider rejection recorded');
    verifyStaffDelivery($db->query("SELECT sms_delivery_status FROM staff_account_requests WHERE request_id={$secondId}")->fetchColumn() === 'FAILED',
        'Provider rejection recorded as FAILED without activating user');
    expectStaffDeliveryDenied(fn () => $flow->reissueAfterRejection($secondId, 1),
        'Two-minute reissue cooldown enforced');
    $oldCode = $transmissions[1]['code'];
    $db->exec("UPDATE audit_logs SET created_at=CURRENT_TIMESTAMP - INTERVAL 3 MINUTE
               WHERE entity_id={$secondId} AND entity_type='STAFF_ACCOUNT_REQUEST'
                 AND action_type='STAFF_ACTIVATION_SMS_REJECTED'");
    $fakeOutcome = 'accepted';
    $reissued = $flow->reissueAfterRejection($secondId, 1);
    verifyStaffDelivery($reissued['outcome'] === 'accepted' && count($transmissions) === 3,
        'Explicit reissue simulates a new provider-accepted submission');
    $newCode = $transmissions[2]['code'];
    $newHash = $db->query("SELECT code_hash FROM staff_activation_tokens WHERE user_id=" . (int) $reissued['user_id'])->fetchColumn();
    verifyStaffDelivery($newCode !== $oldCode && $newHash === hash('sha256', $newCode)
        && $newHash !== hash('sha256', $oldCode), 'Reissue invalidates old activation code');
    expectStaffDeliveryDenied(fn () => $flow->reissueAfterRejection($secondId, 1),
        'Provider-accepted submission cannot be automatically reissued');
    verifyStaffDelivery((int) $db->query("SELECT COUNT(*) FROM audit_logs
        WHERE action_type='STAFF_ACTIVATION_CODE_REISSUED'")->fetchColumn() === 1,
        'Reissue audit event persisted');
    // A simulated transport timeout is UNKNOWN, never automatically retried.
    $insert = $db->prepare("INSERT INTO staff_account_requests
      (source_response_key, submitted_at, full_name, email, mobile_number,
       requested_role, organization_name, employee_reference)
      VALUES (:key, '2026-11-22 17:00:00', 'Unknown Outcome Test',
              'unknown@example.test', '0770000999', 'COLLECTOR',
              'Fictional Council', 'TEST-UNKNOWN')");
    $insert->execute(['key'=>hash('sha256', 'delivery-unknown')]);
    $unknownId = (int) $db->lastInsertId();
    $review->review($unknownId, 1, 'APPROVE', 'Verified fictional test only for unknown delivery outcome', true);
    $fakeOutcome = 'unknown';
    $ambiguous = $flow->provisionAndSimulate($unknownId, 1);
    verifyStaffDelivery($ambiguous['outcome'] === 'unknown', 'Unknown submission outcome tracked');
    verifyStaffDelivery($db->query("SELECT sms_delivery_status FROM staff_account_requests WHERE request_id={$unknownId}")->fetchColumn() === 'QUEUED',
        'Unknown outcome does not falsely claim failure or delivery');
    expectStaffDeliveryDenied(fn () => $flow->reissueAfterRejection($unknownId, 1),
        'Unknown outcome forbids automatic resend');
    verifyStaffDelivery((int) $db->query("SELECT COUNT(*) FROM users WHERE account_status='ACTIVE'")->fetchColumn() === 1,
        'Only fixture admin remains ACTIVE');
    echo "ALL STAFF DELIVERY SIMULATION INTEGRATION TESTS PASSED.\n";
    echo "NO NETWORK OR REAL SMS WAS USED.\n";
} catch (Throwable $error) {
    $exit = 1;
    // Do not print exception details from network/transports in production.
    fwrite(STDERR, 'FAIL: ' . $error->getMessage() . PHP_EOL);
} finally {
    if ($oldFlag === false) putenv('ECOLOT_STAFF_DELIVERY_SIMULATION');
    else putenv('ECOLOT_STAFF_DELIVERY_SIMULATION=' . $oldFlag);
    $db = null;
    if ($created && $server !== null) {
        try {
            $server->exec("DROP DATABASE `{$name}`");
            echo 'Cleaned up disposable database: ' . $name . PHP_EOL;
        } catch (Throwable $e) {
            fwrite(STDERR, 'WARNING: Disposable database cleanup failed. Remove ONLY: ' . $name . PHP_EOL);
            $exit = 1;
        }
    }
    $server = null;
}
exit($exit);
