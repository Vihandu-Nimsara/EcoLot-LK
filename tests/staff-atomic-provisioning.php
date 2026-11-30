<?php
declare(strict_types=1);
require_once __DIR__ . '/support/StaffActivationSmsOutboxTest.php';
require_once __DIR__ . '/support/AtomicApprovedStaffProvisioningTest.php';

/** Disposable MariaDB integration for Phase 4F. Never connects to actual ecolot_lk DB. */
$root = dirname(__DIR__);
define('APP_ROOT', $root);
require_once $root . '/app/autoload.php';
require_once $root . '/tests/support/TestDatabase.php';

function atomicCheck(bool $condition, string $label): void
{
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . PHP_EOL;
}
function atomicDenied(callable $call, string $label): void
{
    try { $call(); }
    catch (DomainException | InvalidArgumentException | LogicException $e) {
        atomicCheck(true, $label);
        return;
    }
    throw new RuntimeException('FAIL: ' . $label . ' unexpectedly accepted');
}

$dbName = 'ecolot_test_staff_atomic_' . bin2hex(random_bytes(6));
if (preg_match('/^ecolot_test_staff_atomic_[a-f0-9]{12}$/D', $dbName) !== 1) {
    throw new LogicException('Invalid disposable database name.');
}
$server = null;
$db = null;
$created = false;
$exitCode = 0;
$oldAtomicFlag = getenv('ECOLOT_STAFF_ATOMIC_TEST');
$oldOutboxFlag = getenv('ECOLOT_STAFF_OUTBOX_TEST');

try {
    $cfg = require $root . '/config/database.php';
    $opts = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    $server = new PDO(sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $cfg['host'], $cfg['port']),
        (string) $cfg['username'], (string) $cfg['password'], $opts);
    $server->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created = true;
    echo "Created disposable database: {$dbName}\n";
    $db = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $cfg['host'], $cfg['port'], $dbName),
        (string) $cfg['username'], (string) $cfg['password'], $opts);
    $db->exec("SET time_zone = '+05:30'");
    atomicCheck($db->query('SELECT DATABASE()')->fetchColumn() === $dbName, 'Disposable DB only');
    TestDatabase::loadSchema($db);
    foreach ([
        '20261122_staff_account_requests.sql',
        '20261122_staff_activation_tokens.sql',
        '20261122_staff_activation_sms_outbox.sql',
    ] as $migration) {
        $sql = file_get_contents($root . '/database/migrations/' . $migration);
        if (!is_string($sql)) throw new RuntimeException("Missing migration: {$migration}");
        $db->exec($sql);
    }
    atomicCheck((int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0,
        'No production users copied');
    $db->exec("INSERT INTO users (user_id,full_name,mobile_number,password_hash,role,account_status)
               VALUES (1,'Fictional Admin','0710001001','unused','ADMIN','ACTIVE')");
    $db->exec('INSERT INTO administrators(user_id) VALUES (1)');
    $importer = new StaffAccountRequestCsvImporter();
    atomicCheck($importer->import($root . '/docs/samples/staff-account-requests-sample.csv', $db)['inserted'] === 2,
        'Two fictional requests imported');
    $ids = array_map('intval', $db->query('SELECT request_id FROM staff_account_requests ORDER BY request_id')
        ->fetchAll(PDO::FETCH_COLUMN));
    $review = new AdminStaffRequestReviewService($db);
    $key = base64_encode(random_bytes(32)); // Ephemeral encryption key for this disposable DB only.
    $atomic = new AtomicApprovedStaffProvisioningTest($db, $key);
    // Explicitly test that both flags are required.
    putenv('ECOLOT_STAFF_ATOMIC_TEST');
    putenv('ECOLOT_STAFF_OUTBOX_TEST');
    atomicDenied(fn () => $atomic->stage($ids[0], 1), 'Default OFF guard prevents account creation');
    putenv('ECOLOT_STAFF_ATOMIC_TEST=1');
    putenv('ECOLOT_STAFF_OUTBOX_TEST=1');
    atomicDenied(fn () => $atomic->stage($ids[0], 1), 'Unapproved request denied');
    $review->review($ids[0], 1, 'APPROVE', 'Official fictional appointment verification for testing only', true);
    $review->review($ids[1], 1, 'APPROVE', 'Independent fictional collector verification for testing only', true);
    atomicDenied(fn () => $atomic->stage($ids[0], 999), 'Non-admin provisioning denied');
    atomicCheck((int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1,
        'Denied actions did not create users');

    $officer = $atomic->stage($ids[0], 1);
    atomicCheck(!array_key_exists('activation_code', $officer), 'Plaintext activation code never returned to caller');
    atomicCheck($officer['role'] === 'MUNICIPAL_OFFICER', 'Approved Municipal Officer staged atomically');
    $userId = (int) $officer['user_id'];
    $dispatchId = (int) $officer['dispatch_id'];
    $query = $db->query("SELECT u.account_status,u.must_change_password,r.created_user_id,r.sms_delivery_status,
                               t.code_hash,d.state,d.encrypted_code_b64,d.code_hash_snapshot
                        FROM users u JOIN staff_account_requests r ON r.created_user_id=u.user_id
                        JOIN staff_activation_tokens t ON t.user_id=u.user_id
                        JOIN staff_activation_sms_outbox d ON d.user_id=u.user_id
                        WHERE u.user_id={$userId}");
    $row = $query->fetch(PDO::FETCH_ASSOC);
    atomicCheck(is_array($row) && $row['account_status'] === 'PENDING'
        && (int) $row['must_change_password'] === 1
        && (int) $row['created_user_id'] === $userId,
        'User, request link and token committed together; account remains PENDING');
    atomicCheck($row['state'] === 'PENDING' && $row['sms_delivery_status'] === 'NOT_QUEUED',
        'Encrypted SMS staged but not dispatched');
    atomicCheck(strlen((string) $row['code_hash']) === 64
        && $row['code_hash_snapshot'] === $row['code_hash']
        && base64_decode((string) $row['encrypted_code_b64'], true) !== false,
        'Outbox ciphertext and token hash are consistent');
    atomicCheck((int) $db->query("SELECT COUNT(*) FROM municipal_officers WHERE user_id={$userId}")->fetchColumn() === 1,
        'Officer profile committed');
    atomicCheck((int) $db->query("SELECT COUNT(*) FROM audit_logs WHERE entity_id={$ids[0]}
        AND entity_type='STAFF_ACCOUNT_REQUEST' AND action_type IN
        ('STAFF_REQUEST_PROVISIONED','STAFF_SMS_OUTBOX_STAGED')")->fetchColumn() === 2,
        'Both provisioning and outbox audit events committed');
    atomicDenied(fn () => $atomic->stage($ids[0], 1), 'Duplicate provisioning denied');
    atomicCheck((int) $db->query("SELECT COUNT(*) FROM staff_activation_sms_outbox WHERE request_id={$ids[0]}")
        ->fetchColumn() === 1, 'Exactly one outbox job persisted');

    // Failure is injected at the LAST SQL step, after user, profile, token,
    // request linkage and provisioning audit were tentatively inserted.
    $beforeUsers = (int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $beforeTokens = (int) $db->query('SELECT COUNT(*) FROM staff_activation_tokens')->fetchColumn();
    $beforeOutbox = (int) $db->query('SELECT COUNT(*) FROM staff_activation_sms_outbox')->fetchColumn();
    $db->exec("CREATE TRIGGER staff_atomic_fail_outbox BEFORE INSERT ON staff_activation_sms_outbox
               FOR EACH ROW SIGNAL SQLSTATE '45000'
               SET MESSAGE_TEXT = 'Disposable test: outbox insert failed'");
    try {
        $atomic->stage($ids[1], 1);
        throw new RuntimeException('FAIL: Failed outbox insert unexpectedly committed staff account.');
    } catch (PDOException $expected) {
        atomicCheck((int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === $beforeUsers
            && (int) $db->query('SELECT COUNT(*) FROM staff_activation_tokens')->fetchColumn() === $beforeTokens
            && (int) $db->query('SELECT COUNT(*) FROM staff_activation_sms_outbox')->fetchColumn() === $beforeOutbox,
            'Outbox failure rolls back user, profile, token and job');
        $link = $db->query("SELECT created_user_id FROM staff_account_requests WHERE request_id={$ids[1]}")->fetchColumn();
        atomicCheck($link === null, 'Outbox failure leaves request unprovisioned');
        atomicCheck((int) $db->query("SELECT COUNT(*) FROM audit_logs WHERE entity_id={$ids[1]}
            AND action_type IN ('STAFF_REQUEST_PROVISIONED','STAFF_SMS_OUTBOX_STAGED')")->fetchColumn() === 0,
            'Outbox failure rolls back both staging audit events');
    }
    $db->exec('DROP TRIGGER staff_atomic_fail_outbox');
    $collector = $atomic->stage($ids[1], 1);
    atomicCheck($collector['role'] === 'COLLECTOR', 'Collector staging succeeds after failure is removed');
    atomicCheck((int) $db->query('SELECT COUNT(*) FROM collectors WHERE user_id=' . (int) $collector['user_id'])
        ->fetchColumn() === 1, 'Collector profile committed in same transaction');
    atomicCheck((int) $db->query("SELECT COUNT(*) FROM users WHERE account_status='ACTIVE'")->fetchColumn() === 1,
        'Only the fictional Admin is ACTIVE');

    // Fake sending of one atomic job confirms that encrypt/decrypt association still works.
    $outbox = new StaffActivationSmsOutboxTest($db, $key);
    $claim = $outbox->claimNext();
    atomicCheck(is_array($claim) && $claim['dispatch_id'] === $dispatchId,
        'Atomic job can be claimed exactly once');
    $fakeSends = 0;
    $result = $outbox->simulateClaimed((int) $claim['dispatch_id'], (string) $claim['receipt'],
        static function (string $mobile, string $code) use (&$fakeSends, $row): string {
            ++$fakeSends;
            atomicCheck(hash('sha256', $code) === $row['code_hash']
                && preg_match('/^[0-9a-f]{32}$/D', $code) === 1,
                'Fake delivery decrypts the matching one-time secret');
            return 'accepted';
        });
    atomicCheck($result === 'accepted' && $fakeSends === 1,
        'Fake provider called exactly once; no external SMS');
    atomicCheck($db->query("SELECT account_status FROM users WHERE user_id={$userId}")
        ->fetchColumn() === 'PENDING', 'Provider acceptance does not activate account');

    echo "\nALL STAFF ATOMIC PROVISIONING INTEGRATION TESTS PASSED.\n";
    echo "NO NETWORK OR REAL SMS WAS USED.\n";
} catch (Throwable $error) {
    $exitCode = 1;
    fwrite(STDERR, 'STOP: ' . $error->getMessage() . PHP_EOL);
} finally {
    // Never leave test-only feature flags enabled for other CLI operations.
    foreach (['ECOLOT_STAFF_ATOMIC_TEST' => $oldAtomicFlag, 'ECOLOT_STAFF_OUTBOX_TEST' => $oldOutboxFlag] as $key => $value) {
        if ($value === false) putenv($key);
        else putenv($key . '=' . $value);
    }
    $db = null;
    if ($created && $server instanceof PDO) {
        try {
            $server->exec("DROP DATABASE `{$dbName}`");
            echo "Cleaned up disposable database: {$dbName}\n";
        } catch (Throwable $error) {
            $exitCode = 1;
            fwrite(STDERR, 'WARNING: Could not drop disposable database ' . $dbName . ': ' . $error->getMessage() . PHP_EOL);
        }
    }
}
exit($exitCode);
