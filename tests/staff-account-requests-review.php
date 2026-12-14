<?php
declare(strict_types=1);
/** Disposable MariaDB tests: status, security, audit atomicity; never touches ecolot_lk. */
$root = dirname(__DIR__);
define('APP_ROOT', $root);
require_once $root . '/app/autoload.php';
require_once $root . '/tests/support/TestDatabase.php';

function staffCheck(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . PHP_EOL;
}
function staffReject(callable $operation, string $label): void
{
    try {
        $operation();
    } catch (InvalidArgumentException | DomainException $error) {
        staffCheck(true, $label);
        return;
    }
    throw new RuntimeException('FAIL: ' . $label . ' was accepted');
}

$name = 'ecolot_test_staff_review_' . bin2hex(random_bytes(6));
if (!preg_match('/^ecolot_test_staff_review_[a-f0-9]{12}$/', $name)) {
    throw new RuntimeException('Unexpected disposable database name');
}
$server = null;
$db = null;
$created = false;
$exitCode = 0;
try {
    $cfg = require $root . '/config/database.php';
    $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false];
    $server = new PDO(sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $cfg['host'], $cfg['port']),
        (string) $cfg['username'], (string) $cfg['password'], $opts);
    $server->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created = true;
    echo 'Created disposable database: ' . $name . PHP_EOL;
    $db = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $cfg['host'], $cfg['port'], $name),
        (string) $cfg['username'], (string) $cfg['password'], $opts);
    $db->exec("SET time_zone = '+05:30'");
    staffCheck($db->query('SELECT DATABASE()')->fetchColumn() === $name, 'Correct disposable DB selected');
    TestDatabase::loadSchema($db);
    $migration = file_get_contents($root . '/database/migrations/20261122_staff_account_requests.sql');
    if ($migration === false) throw new RuntimeException('Missing migration');
    $db->exec($migration);

    $db->exec("INSERT INTO users (user_id, full_name, mobile_number, password_hash, role, account_status) VALUES
        (1, 'Active Admin', '0710001001', 'unused', 'ADMIN', 'ACTIVE'),
        (2, 'Disabled Admin', '0710001002', 'unused', 'ADMIN', 'SUSPENDED'),
        (3, 'Public User', '0710001003', 'unused', 'PUBLIC_USER', 'ACTIVE')");
    $db->exec('INSERT INTO administrators (user_id) VALUES (1), (2)');
    $imported = (new StaffAccountRequestCsvImporter())->import(
        $root . '/docs/samples/staff-account-requests-sample.csv', $db
    );
    staffCheck($imported['inserted'] === 2, 'Two pending requests imported');
    $ids = $db->query('SELECT request_id FROM staff_account_requests ORDER BY request_id')->fetchAll(PDO::FETCH_COLUMN);
    $a = (int)$ids[0];
    $b = (int)$ids[1];
    $service = new AdminStaffRequestReviewService($db);

    staffReject(fn () => $service->review($a, 1, 'APPROVE', 'Verified official appointment', false), 'Approval requires explicit verification');
    staffReject(fn () => $service->review($a, 1, 'REJECT', 'too short', false), 'Meaningful rejection reason required');
    staffReject(fn () => $service->review($a, 3, 'APPROVE', 'Verified official appointment', true), 'Non-admin cannot review');
    staffReject(fn () => $service->review($a, 2, 'APPROVE', 'Verified official appointment', true), 'Inactive admin cannot review');
    staffReject(fn () => $service->review($a, 1, 'DELETE', 'Verified official appointment', true), 'Unknown decision rejected');
    staffCheck((int)$db->query("SELECT COUNT(*) FROM staff_account_requests WHERE request_status = 'PENDING'")->fetchColumn() === 2, 'Failed reviews have no side effects');

    $service->review($a, 1, 'APPROVE', 'Verified with official institution by phone', true);
    $first = $db->query("SELECT * FROM staff_account_requests WHERE request_id = {$a}")->fetch(PDO::FETCH_ASSOC);
    staffCheck($first['request_status'] === 'APPROVED' && (int)$first['reviewed_by_admin_user_id'] === 1
        && $first['reviewed_at'] !== null && $first['created_user_id'] === null, 'Approval only updates the request');
    $log = $db->query("SELECT action_type, actor_user_id, entity_id FROM audit_logs WHERE entity_type = 'STAFF_ACCOUNT_REQUEST'")->fetch(PDO::FETCH_ASSOC);
    staffCheck($log['action_type'] === 'STAFF_REQUEST_APPROVED' && (int)$log['actor_user_id'] === 1 && (int)$log['entity_id'] === $a,
        'Approval audit event recorded');
    staffReject(fn () => $service->review($a, 1, 'REJECT', 'I have changed my mind', false), 'Second review blocked');
    staffCheck((int)$db->query("SELECT COUNT(*) FROM audit_logs WHERE entity_type = 'STAFF_ACCOUNT_REQUEST'")->fetchColumn() === 1,
        'No duplicate audit event on repeated review');

    $service->review($b, 1, 'REJECT', 'Could not confirm appointment reference with issuer', false);
    staffCheck($db->query("SELECT request_status FROM staff_account_requests WHERE request_id = {$b}")->fetchColumn() === 'REJECTED',
        'Rejection persisted');
    staffCheck((int)$db->query("SELECT COUNT(*) FROM audit_logs WHERE action_type = 'STAFF_REQUEST_REJECTED'")->fetchColumn() === 1,
        'Rejection audit event recorded');
    staffCheck((new AdminStaffRequestDirectory($db))->summary() ===
        ['total' => 2, 'pending' => 0, 'approved' => 1, 'rejected' => 1], 'Summary reflects both decisions');

    // Audit insert failure must roll back the status update, never leave an unlogged approval.
    $create = $db->prepare("INSERT INTO staff_account_requests
        (source_response_key, submitted_at, full_name, email, mobile_number,
         requested_role, organization_name, employee_reference)
        VALUES (:key, '2026-11-22 14:00:00', 'Third Test', 'third@example.test', '0770001212',
                'COLLECTOR', 'Test Council', 'TEST-003')");
    $create->execute(['key' => hash('sha256', 'staff-test-third')]);
    $third = (int)$db->lastInsertId();
    $db->exec('DROP TABLE audit_logs'); // Disposable DB only.
    try {
        $service->review($third, 1, 'REJECT', 'Unable to verify appointment', false);
        throw new RuntimeException('Expected audit failure but review was accepted');
    } catch (PDOException $expected) {
        staffCheck($db->query("SELECT request_status FROM staff_account_requests WHERE request_id = {$third}")->fetchColumn() === 'PENDING',
            'Status rolled back after audit failure');
    }
    staffCheck((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 3, 'No staff account created');
    echo PHP_EOL . 'ALL STAFF REQUEST REVIEW TESTS PASSED.' . PHP_EOL;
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
            fwrite(STDERR, 'WARNING: Cleanup failed: ' . $name . ' — ' . $error->getMessage() . PHP_EOL);
        }
    }
}
exit($exitCode);
