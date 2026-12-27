<?php
declare(strict_types=1);
require_once __DIR__ . '/support/StaffActivationSmsOutboxTest.php';

/** TEST-ONLY MariaDB integration; no production DB, SMS, or network. */
$root = dirname(__DIR__);
define('APP_ROOT', $root);
require_once $root . '/app/autoload.php';
require_once $root . '/tests/support/TestDatabase.php';

function outboxCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
    echo 'PASS: ' . $message . PHP_EOL;
}
function outboxDenied(callable $action, string $message): void
{
    try { $action(); }
    catch (DomainException | InvalidArgumentException | LogicException $e) {
        outboxCheck(true, $message);
        return;
    }
    throw new RuntimeException('FAIL: ' . $message . ' unexpectedly accepted');
}

$name = 'ecolot_test_staff_outbox_' . bin2hex(random_bytes(6));
$server = null;
$db = null;
$created = false;
$exit = 0;
$oldFlag = getenv('ECOLOT_STAFF_OUTBOX_TEST');
try {
    if (preg_match('/^ecolot_test_staff_outbox_[a-f0-9]{12}$/D', $name) !== 1) {
        throw new LogicException('Unexpected test database name.');
    }
    $config = require $root . '/config/database.php';
    $options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false];
    $server = new PDO(sprintf('mysql:host=%s;port=%s;charset=utf8mb4',
        $config['host'], $config['port']),
        (string) $config['username'], (string) $config['password'], $options);
    $server->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created = true;
    echo "Created disposable database: {$name}\n";
    $db = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $config['host'], $config['port'], $name),
        (string) $config['username'], (string) $config['password'], $options);
    $db->exec("SET time_zone = '+05:30'");
    outboxCheck($db->query('SELECT DATABASE()')->fetchColumn() === $name, 'Only disposable DB selected');
    TestDatabase::loadSchema($db);
    foreach (['20261122_staff_account_requests.sql', '20261122_staff_activation_tokens.sql',
             '20261122_staff_activation_sms_outbox.sql'] as $migration) {
        $sql = file_get_contents($root . '/database/migrations/' . $migration);
        if (!is_string($sql)) throw new RuntimeException('Missing outbox migration prerequisite.');
        $db->exec($sql);
    }
    outboxCheck((int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0,
        'No real users copied');
    $db->exec("INSERT INTO users (user_id,full_name,mobile_number,password_hash,role,account_status)
               VALUES (1,'Fictional Admin','0710001001','unused','ADMIN','ACTIVE')");
    $db->exec('INSERT INTO administrators(user_id) VALUES(1)');
    $importer = new StaffAccountRequestCsvImporter();
    outboxCheck($importer->import($root . '/docs/samples/staff-account-requests-sample.csv', $db)['inserted'] === 2,
        'Two fictional staff applications imported');
    $ids = array_map('intval', $db->query('SELECT request_id FROM staff_account_requests ORDER BY request_id')
        ->fetchAll(PDO::FETCH_COLUMN));
    $review = new AdminStaffRequestReviewService($db);
    $review->review($ids[0], 1, 'APPROVE', 'Independently verified fictional test officer only', true);
    $review->review($ids[1], 1, 'APPROVE', 'Independently verified fictional test collector only', true);
    $provision = new AdminApprovedStaffProvisioningService($db);
    $first = $provision->provision($ids[0], 1);
    $second = $provision->provision($ids[1], 1);
    $secretOne = (string) $first['activation_code'];
    $secretTwo = (string) $second['activation_code'];
    $key = base64_encode(random_bytes(32));
    $service = new StaffActivationSmsOutboxTest($db, $key);
    putenv('ECOLOT_STAFF_OUTBOX_TEST');
    outboxDenied(fn () => $service->stageWithinTransaction($ids[0], (int) $first['user_id'],
        1, $secretOne), 'Service disabled by default');
    putenv('ECOLOT_STAFF_OUTBOX_TEST=1');
    outboxDenied(fn () => $service->stageWithinTransaction($ids[0], (int) $first['user_id'],
        1, $secretOne), 'Staging requires caller-owned transaction');
    $db->beginTransaction();
    try {
        outboxDenied(fn () => $service->stageWithinTransaction($ids[0], (int) $first['user_id'],
            1, str_repeat('a', 32)), 'Wrong code cannot be staged');
        $firstDispatch = $service->stageWithinTransaction($ids[0], (int) $first['user_id'], 1, $secretOne);
        $db->rollBack();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    outboxCheck((int) $db->query('SELECT COUNT(*) FROM staff_activation_sms_outbox')->fetchColumn() === 0,
        'Uncommitted outbox entry rolls back');
    $db->beginTransaction();
    try {
        $firstDispatch = $service->stageWithinTransaction($ids[0], (int) $first['user_id'], 1, $secretOne);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    $db->beginTransaction();
    try {
        outboxDenied(fn () => $service->stageWithinTransaction($ids[0], (int) $first['user_id'],
            1, $secretOne), 'Second stage for same code/request blocked');
        $db->rollBack();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    $dbRecord = $db->query('SELECT encrypted_code_b64, nonce_b64, tag_b64, code_hash_snapshot, state
                            FROM staff_activation_sms_outbox WHERE dispatch_id=' . $firstDispatch)
        ->fetch(PDO::FETCH_ASSOC);
    outboxCheck(is_array($dbRecord) && $dbRecord['state'] === 'PENDING'
        && $dbRecord['encrypted_code_b64'] !== $secretOne
        && !str_contains(json_encode($dbRecord, JSON_THROW_ON_ERROR), $secretOne)
        && $dbRecord['code_hash_snapshot'] === hash('sha256', $secretOne),
        'Outbox persists authenticated ciphertext, never plaintext code');
    $claim = $service->claimNext();
    outboxCheck(is_array($claim) && $claim['dispatch_id'] === $firstDispatch,
        'One worker claims first outbox entry');
    outboxCheck($service->claimNext() === null,
        'Claimed job cannot be auto-claimed again');
    $wrongKeyService = new StaffActivationSmsOutboxTest($db, base64_encode(random_bytes(32)));
    outboxDenied(fn () => $wrongKeyService->simulateClaimed($claim['dispatch_id'], $claim['receipt'],
        fn () => 'accepted'), 'Wrong encryption key fails before any fake transport call');
    $transmissions = [];
    $outcome = $service->simulateClaimed($claim['dispatch_id'], $claim['receipt'],
        static function (string $mobile, string $code) use (&$transmissions): string {
            $transmissions[] = ['mobile' => $mobile, 'code' => $code];
            return 'accepted';
        });
    outboxCheck($outcome === 'accepted' && count($transmissions) === 1
        && $transmissions[0]['code'] === $secretOne,
        'Exactly one fake provider submission; code decrypted transiently');
    outboxDenied(fn () => $service->simulateClaimed($claim['dispatch_id'], $claim['receipt'],
        static function (): string { throw new RuntimeException('Must never call transport twice'); }),
        'Accepted dispatch cannot be resent');
    outboxCheck($db->query('SELECT state FROM staff_activation_sms_outbox WHERE dispatch_id=' . $firstDispatch)
        ->fetchColumn() === 'ACCEPTED', 'Provider acceptance recorded distinctly from delivery');
    outboxCheck($db->query('SELECT sms_delivery_status FROM staff_account_requests WHERE request_id=' . $ids[0])
        ->fetchColumn() === 'QUEUED', 'Legacy status remains QUEUED, not handset-delivered');
    outboxCheck($db->query('SELECT account_status FROM users WHERE user_id=' . (int) $first['user_id'])
        ->fetchColumn() === 'PENDING', 'Sending SMS never activates the staff account');

    $db->beginTransaction();
    try {
        $secondDispatch = $service->stageWithinTransaction($ids[1], (int) $second['user_id'], 1, $secretTwo);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    $claimedSecond = $service->claimNext();
    outboxCheck($claimedSecond['dispatch_id'] === $secondDispatch, 'Second fictional request claimed');
    $result = $service->simulateClaimed($secondDispatch, $claimedSecond['receipt'],
        static fn (string $mobile, string $code): string => 'rejected');
    outboxCheck($result === 'rejected', 'Explicit fake provider rejection recognized');
    outboxCheck($db->query('SELECT state FROM staff_activation_sms_outbox WHERE dispatch_id=' . $secondDispatch)
        ->fetchColumn() === 'REJECTED', 'Definite rejection persisted');
    outboxCheck($db->query('SELECT sms_delivery_status FROM staff_account_requests WHERE request_id=' . $ids[1])
        ->fetchColumn() === 'FAILED', 'Definite rejection updates legacy FAILED flag');

    $q = $db->prepare("INSERT INTO staff_account_requests
       (source_response_key,submitted_at,full_name,email,mobile_number,requested_role,organization_name,employee_reference)
       VALUES (:key,'2026-11-22 15:00:00','Fictional Collector Three',
       'fictitious3@example.test','0770000999','COLLECTOR','Fictional Council','TEST-ONLY')");
    $q->execute(['key'=>hash('sha256', 'outbox-test-3')]);
    $thirdId = (int) $db->lastInsertId();
    $review->review($thirdId, 1, 'APPROVE', 'Independently verified fictional test only', true);
    $third = $provision->provision($thirdId, 1);
    $db->beginTransaction();
    try {
        $thirdDispatch = $service->stageWithinTransaction($thirdId, (int) $third['user_id'], 1,
            (string) $third['activation_code']);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    $parked = $service->claimNext();
    outboxCheck($parked['dispatch_id'] === $thirdDispatch && $service->claimNext() === null,
        'Crash after claim leaves job parked, never auto-retried');
    $service->markUnknownForReconciliation($thirdDispatch, 1);
    outboxCheck($db->query('SELECT state FROM staff_activation_sms_outbox WHERE dispatch_id=' . $thirdDispatch)
        ->fetchColumn() === 'UNKNOWN', 'Operator can explicitly mark unresolved job UNKNOWN');
    outboxDenied(fn () => $service->simulateClaimed($thirdDispatch, $parked['receipt'],
        fn () => 'accepted'), 'UNKNOWN job never resubmitted');
    outboxCheck($db->query("SELECT COUNT(*) FROM users WHERE account_status='ACTIVE'")->fetchColumn() == 1,
        'Only fixture admin is active');
    outboxCheck((int) $db->query("SELECT COUNT(*) FROM audit_logs
       WHERE action_type IN ('STAFF_SMS_OUTBOX_STAGED','STAFF_SMS_OUTBOX_OUTCOME','STAFF_SMS_OUTBOX_MANUAL_UNKNOWN')")
       ->fetchColumn() === 6, 'Outbox stage, outcome and reconciliation events audited');
    echo "ALL STAFF ENCRYPTED OUTBOX INTEGRATION TESTS PASSED.\n";
    echo "NO NETWORK OR REAL SMS WAS USED.\n";
} catch (Throwable $error) {
    $exit = 1;
    fwrite(STDERR, 'FAIL: ' . $error->getMessage() . PHP_EOL);
} finally {
    if ($oldFlag === false) putenv('ECOLOT_STAFF_OUTBOX_TEST');
    else putenv('ECOLOT_STAFF_OUTBOX_TEST=' . $oldFlag);
    $db = null;
    if ($created && $server !== null) {
        try {
            $server->exec("DROP DATABASE `{$name}`");
            echo 'Cleaned up disposable database: ' . $name . PHP_EOL;
        } catch (Throwable $ignored) {
            fwrite(STDERR, 'WARNING: Test database cleanup failed; remove ONLY ' . $name . PHP_EOL);
            $exit = 1;
        }
    }
    $server = null;
}
exit($exit);
