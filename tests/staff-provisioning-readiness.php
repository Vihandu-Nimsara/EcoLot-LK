<?php
declare(strict_types=1);
/** Disposable MariaDB test: READ ONLY service, no real accounts or SMS. */
$root = dirname(__DIR__);
define('APP_ROOT', $root);
require_once $root . '/app/autoload.php';
require_once $root . '/tests/support/TestDatabase.php';

function readinessCheck(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . PHP_EOL;
}
function readinessIsBlocked(array $report, string $key): bool
{
    foreach ($report['checks'] as $check) {
        if ($check['key'] === $key) return $check['ok'] === false;
    }
    return false;
}

$name = 'ecolot_test_staff_readiness_' . bin2hex(random_bytes(6));
if (!preg_match('/^ecolot_test_staff_readiness_[0-9a-f]{12}$/', $name)) {
    throw new LogicException('Unsafe disposable database name.');
}
$server = null;
$db = null;
$created = false;
$exitCode = 0;
try {
    $cfg = require $root . '/config/database.php';
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false];
    $server = new PDO(sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $cfg['host'], $cfg['port']),
        (string) $cfg['username'], (string) $cfg['password'], $options);
    $server->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created = true;
    echo 'Created disposable database: ' . $name . PHP_EOL;
    $db = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $cfg['host'], $cfg['port'], $name),
        (string) $cfg['username'], (string) $cfg['password'], $options);
    $db->exec("SET time_zone = '+05:30'");
    readinessCheck($db->query('SELECT DATABASE()')->fetchColumn() === $name, 'Disposable DB only');
    TestDatabase::loadSchema($db);
    $db->exec(file_get_contents($root . '/database/migrations/20261122_staff_account_requests.sql'));
    $db->exec("INSERT INTO users (user_id,full_name,mobile_number,password_hash,role,account_status)
               VALUES (1,'Test Admin','0710001001','unused','ADMIN','ACTIVE'),
                      (2,'Suspended Admin','0710001002','unused','ADMIN','SUSPENDED'),
                      (3,'Other Person','0710001003','unused','PUBLIC_USER','ACTIVE')");
    $db->exec('INSERT INTO administrators (user_id) VALUES (1),(2)');
    $importer = new StaffAccountRequestCsvImporter();
    $import = $importer->import($root . '/docs/samples/staff-account-requests-sample.csv', $db);
    readinessCheck($import['inserted'] === 2, 'Fictional requests imported');
    $ids = array_map('intval', $db->query('SELECT request_id FROM staff_account_requests ORDER BY request_id')->fetchAll(PDO::FETCH_COLUMN));
    $checks = new AdminStaffProvisioningReadiness($db);
    $startCount = (int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $pending = $checks->check($ids[0], 1);
    readinessCheck(readinessIsBlocked($pending, 'approval') && !$pending['can_create_account'], 'PENDING request blocks account creation');
    try { $checks->check($ids[0], 2); throw new RuntimeException('Inactive admin accepted'); }
    catch (DomainException $e) { readinessCheck(true, 'Inactive administrator denied'); }
    try { $checks->check($ids[0], 3); throw new RuntimeException('Other user accepted'); }
    catch (DomainException $e) { readinessCheck(true, 'Non-admin denied'); }
    $review = new AdminStaffRequestReviewService($db);
    $review->review($ids[0], 1, 'APPROVE', 'Verified against fictional employer record for disposable test', true);
    $beforeMigration = $checks->check($ids[0], 1);
    readinessCheck(readinessIsBlocked($beforeMigration, 'activation_table'), 'Missing activation table reported, not fatal');
    $db->exec(file_get_contents($root . '/database/migrations/20261122_staff_activation_tokens.sql'));
    $ready = $checks->check($ids[0], 1);
    readinessCheck($ready['technical_ready'] && !$ready['can_create_account']
       && readinessIsBlocked($ready, 'secure_delivery'), 'Verified request passes preflight, but SMS delivery remains blocked');
    readinessCheck(count(array_filter($ready['checks'], static fn ($v) => !$v['ok'])) === 1,
        'Only delivery integration blocks technically ready request');
    $row = $db->prepare('SELECT email FROM staff_account_requests WHERE request_id = :id');
    $row->execute(['id' => $ids[0]]);
    $email = $row->fetchColumn();
    $insert = $db->prepare("INSERT INTO users (full_name,mobile_number,email,password_hash,role,account_status)
                            VALUES ('Conflict','0710001033',:email,'unused','PUBLIC_USER','ACTIVE')");
    $insert->execute(['email' => $email]);
    $withConflict = $checks->check($ids[0], 1);
    readinessCheck(readinessIsBlocked($withConflict, 'no_duplicate'), 'Existing email collision reported');
    $db->exec("DELETE FROM users WHERE mobile_number = '0710001033'");
    $db->exec("UPDATE staff_account_requests SET created_user_id = 1 WHERE request_id = " . $ids[0]);
    readinessCheck(readinessIsBlocked($checks->check($ids[0], 1), 'not_provisioned'), 'Already linked account blocked');
    $db->exec("UPDATE staff_account_requests SET created_user_id = NULL WHERE request_id = " . $ids[0]);
    $db->exec("UPDATE staff_account_requests SET request_status='APPROVED',
             reviewed_by_admin_user_id=1, reviewed_at=CURRENT_TIMESTAMP,
             review_note='Test manual override without audit' WHERE request_id = " . $ids[1]);
    readinessCheck(readinessIsBlocked($checks->check($ids[1], 1), 'approval_audit'), 'Forged approval without audit blocked');
    readinessCheck((int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === $startCount,
        'Readiness checks created no user accounts');
    readinessCheck((int) $db->query('SELECT COUNT(*) FROM staff_activation_tokens')->fetchColumn() === 0,
        'No activation codes generated');
    echo PHP_EOL . 'ALL STAFF PROVISIONING READINESS TESTS PASSED.' . PHP_EOL;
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
            fwrite(STDERR, 'WARNING: Could not clean test database ' . $name . ': ' . $error->getMessage() . PHP_EOL);
        }
    }
}
exit($exitCode);
