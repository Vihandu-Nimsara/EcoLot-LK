<?php
declare(strict_types=1);

/**
 * EcoLot LK Phase 4G production-readiness inventory.
 * READ-ONLY: queries only information_schema and aggregate request counts.
 * No DDL, DML, HTTP, SMS or activation/provisioning calls.
 *
 * php scripts/staff_onboarding_readiness.php [--offline] [--json]
 */

$root = dirname(__DIR__);
$options = array_slice($argv, 1);
foreach ($options as $arg) {
    if (!in_array($arg, ['--offline', '--json', '--help'], true)) {
        fwrite(STDERR, "Unknown argument. Use --help.\n");
        exit(2);
    }
}
if (in_array('--help', $options, true)) {
    echo "Usage: php scripts/staff_onboarding_readiness.php [--offline] [--json]\n";
    echo "Read-only staff onboarding inventory; never imports, migrates, provisions or sends SMS.\n";
    exit(0);
}
$offline = in_array('--offline', $options, true);
$json = in_array('--json', $options, true);
$checks = [];
$add = static function (string $name, bool $passed, string $detail) use (&$checks): void {
    $checks[] = ['name' => $name, 'passed' => $passed, 'detail' => $detail];
};

// Deliberate blocking gates. Passing syntax/tests never enables live SMS.
$required = [
    'app/Services/AdminApprovedStaffProvisioningService.php' => 'Provisioning service exists',
    'tests/support/AtomicApprovedStaffProvisioningTest.php' => 'Atomic test seam exists',
    'tests/support/StaffActivationSmsOutboxTest.php' => 'Encrypted test outbox exists',
    'app/Services/StaffActivationSmsGateway.php' => 'SMS adapter exists',
    'app/Services/StaffFirstLoginActivationService.php' => 'Activation service exists',
    'app/Controllers/StaffActivationController.php' => 'Activation HTTP controller exists',
    'app/Services/AdminStaffRequestReviewService.php' => 'Review service exists',
    'database/migrations/20261122_staff_account_requests.sql' => 'Request migration file exists',
    'database/migrations/20261122_staff_activation_tokens.sql' => 'Activation migration file exists',
    'database/migrations/20261122_staff_activation_sms_outbox.sql' => 'Outbox migration file exists',
];
foreach ($required as $file => $label) {
    $add($label, is_file($root . '/' . $file), $file);
}
$optInFlags = [
    'ECOLOT_STAFF_SMS_SEND',
    'ECOLOT_STAFF_ATOMIC_TEST',
    'ECOLOT_STAFF_OUTBOX_TEST',
    'ECOLOT_TEST_STAFF_ACTIVATION',
    'ECOLOT_DEV_STAFF_IMPORT',
];
foreach ($optInFlags as $flag) {
    $enabled = getenv($flag) === '1';
    $add($flag . ' is not enabled', !$enabled, $enabled
        ? 'SAFETY WARNING: opt-in flag enabled in current CLI environment'
        : 'No opt-in flag set in this CLI process (web-server environment may differ)');
}

$databaseName = null;
$databaseError = null;
$tables = [];
$requestCount = null;
if (!$offline) {
    try {
        $config = require $root . '/config/database.php';
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                $config['host'], $config['port'], $config['database']),
            (string)$config['username'], (string)$config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
             PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
             PDO::ATTR_EMULATE_PREPARES => false]
        );
        $databaseName = $pdo->query('SELECT DATABASE()')->fetchColumn();
        if (!is_string($databaseName) || $databaseName === '') {
            throw new RuntimeException('No current database selected.');
        }
        // Read-only INFORMATION_SCHEMA inspection only.
        $stmt = $pdo->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = :db');
        $stmt->execute(['db' => $databaseName]);
        $tables = array_fill_keys(array_column($stmt->fetchAll(), 'TABLE_NAME'), true);
        foreach (['users', 'administrators', 'audit_logs', 'staff_account_requests',
                  'staff_activation_tokens', 'staff_activation_sms_outbox'] as $table) {
            $add($table . ' table exists', isset($tables[$table]), $table);
        }
        $columnStmt = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = :db AND TABLE_NAME = :tbl');
        foreach (['users' => 'must_change_password', 'staff_account_requests' => 'created_user_id'] as $tbl => $column) {
            $columnStmt->execute(['db' => $databaseName, 'tbl' => $tbl]);
            $columns = array_column($columnStmt->fetchAll(), 'COLUMN_NAME');
            $add($tbl . '.' . $column . ' exists', in_array($column, $columns, true), 'Schema prerequisite');
        }
        if (isset($tables['staff_account_requests'])) {
            // Aggregate only: do not expose applicant personal information.
            $requestCount = (int) $pdo->query('SELECT COUNT(*) FROM staff_account_requests')->fetchColumn();
        }
    } catch (Throwable $error) {
        $databaseError = 'Database could not be inspected: ' . $error::class;
        $add('Database metadata inspection', false, $databaseError);
    }
}

// These are known unimplemented production capabilities, NOT inferred from test presence.
$releaseBlockers = [
    'Production-safe atomic provisioning service has not been promoted from test-only guards',
    'Production SMS dispatcher/worker and provider reconciliation have not been reviewed or enabled',
    'Activation POST remains restricted to disposable test databases',
    'Admin Create Staff Account action remains intentionally disabled',
    'Outbox encryption key management, rotation and operational recovery are not verified',
    'Google Sheets -> database synchronization is still manual CSV import',
];
$failed = array_values(array_filter($checks, static fn(array $item): bool => !$item['passed']));
$result = [
    'tool' => 'EcoLot LK Staff Onboarding Readiness',
    'mode' => $offline ? 'offline' : 'database metadata read-only',
    'database' => $databaseName,
    'request_count' => $requestCount,
    'checks' => $checks,
    'failed_checks' => count($failed),
    'release_blockers' => $releaseBlockers,
    'ready_for_live_onboarding' => false,
    'database_modified' => false,
    'sms_sent' => false,
];
if ($json) {
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
} else {
    echo "EcoLot LK Staff Onboarding — READ-ONLY PREFLIGHT\n";
    echo "Mode: " . $result['mode'] . "\n";
    echo "Database: " . ($databaseName ?? 'not inspected') . "\n";
    if ($requestCount !== null) echo "Imported staff requests: {$requestCount}\n";
    foreach ($checks as $check) {
        echo ($check['passed'] ? 'PASS' : 'BLOCKED') . ': ' . $check['name'] . " — " . $check['detail'] . "\n";
    }
    echo "\nPRODUCTION RELEASE BLOCKERS:\n";
    foreach ($releaseBlockers as $index => $item) {
        echo ($index + 1) . '. ' . $item . "\n";
    }
    echo "\nVERDICT: NOT READY FOR LIVE STAFF ACCOUNT CREATION / SMS.\n";
    echo "NO SQL writes, migration, account creation or SMS occurred.\n";
}
