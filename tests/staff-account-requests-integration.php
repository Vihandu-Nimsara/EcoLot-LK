<?php
declare(strict_types=1);

/**
 * Disposable MariaDB integration test for EcoLot LK staff request intake.
 * Install as tests/staff-account-requests-integration.php and run with XAMPP PHP.
 * Creates and drops ONLY a newly generated ecolot_test_staff_requests_* DB.
 */

$root = dirname(__DIR__);
define('APP_ROOT', $root);
require_once $root . '/app/Core/MobileNumber.php';
require_once $root . '/app/Services/StaffAccountRequestCsvImporter.php';
require_once $root . '/tests/support/TestDatabase.php';

function must(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    echo 'PASS: ' . $message . PHP_EOL;
}

$testDbName = 'ecolot_test_staff_requests_' . bin2hex(random_bytes(6));
if (preg_match('/^ecolot_test_staff_requests_[a-f0-9]{12}$/', $testDbName) !== 1) {
    throw new RuntimeException('Unsafe temporary database name.');
}

$server = null;
$db = null;
$created = false;
$invalidCsv = null;
$exitCode = 0;

try {
    $config = require $root . '/config/database.php';
    $serverDsn = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $config['host'], $config['port']);
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    $server = new PDO($serverDsn, (string) $config['username'], (string) $config['password'], $options);

    // CREATE DATABASE (without IF NOT EXISTS) avoids taking ownership of an existing DB.
    $server->exec("CREATE DATABASE `{$testDbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created = true;
    echo 'Created disposable database: ' . $testDbName . PHP_EOL;

    $db = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $config['host'], $config['port'], $testDbName),
        (string) $config['username'],
        (string) $config['password'],
        $options
    );
    $db->exec("SET time_zone = '+05:30'");
    must($db->query('SELECT DATABASE()')->fetchColumn() === $testDbName, 'Connected only to disposable DB');

    TestDatabase::loadSchema($db);
    $migration = file_get_contents($root . '/database/migrations/20261122_staff_account_requests.sql');
    if ($migration === false) {
        throw new RuntimeException('Migration file not readable.');
    }
    $db->exec($migration);
    must((int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0, 'No real users copied');

    $sample = $root . '/docs/samples/staff-account-requests-sample.csv';
    $importer = new StaffAccountRequestCsvImporter();
    $first = $importer->import($sample, $db);
    must($first['inserted'] === 2 && $first['already_imported'] === 0, 'First import inserted two requests');
    must((int) $db->query('SELECT COUNT(*) FROM staff_account_requests')->fetchColumn() === 2, 'Two requests persisted');

    $badState = (int) $db->query("SELECT COUNT(*) FROM staff_account_requests WHERE request_status <> 'PENDING'")->fetchColumn();
    must($badState === 0, 'New requests are PENDING');

    $second = $importer->import($sample, $db);
    must($second['inserted'] === 0 && $second['already_imported'] === 2, 'Repeated import is idempotent');
    must((int) $db->query('SELECT COUNT(*) FROM staff_account_requests')->fetchColumn() === 2, 'No duplicates persisted');

    // Build a CSV containing a valid row followed by an invalid role.
    // The entire file must be rejected without any new inserts.
    $stream = fopen($sample, 'rb');
    if ($stream === false) {
        throw new RuntimeException('Cannot open sample CSV.');
    }
    try {
        $header = fgetcsv($stream, 0, ',', '"', '');
        $valid = fgetcsv($stream, 0, ',', '"', '');
    } finally {
        fclose($stream);
    }
    if (!is_array($header) || !is_array($valid)) {
        throw new RuntimeException('Sample CSV is missing header or rows.');
    }
    $normalizedHeaders = array_map(static fn ($value): string => strtolower(trim((string) $value)), $header);
    $roleColumn = array_search('requested role', $normalizedHeaders, true);
    if ($roleColumn === false) {
        throw new RuntimeException('Expected Requested Role column not found.');
    }
    $invalid = $valid;
    $invalid[$roleColumn] = 'ADMIN';
    $invalidCsv = tempnam(sys_get_temp_dir(), 'ecolot_invalid_staff_');
    if ($invalidCsv === false) {
        throw new RuntimeException('Unable to create temporary invalid CSV.');
    }
    $output = fopen($invalidCsv, 'wb');
    if ($output === false) {
        throw new RuntimeException('Unable to write temporary invalid CSV.');
    }
    try {
        fputcsv($output, $header, ',', '"', '');
        fputcsv($output, $valid, ',', '"', '');
        fputcsv($output, $invalid, ',', '"', '');
    } finally {
        fclose($output);
    }

    $rejected = false;
    try {
        $importer->import($invalidCsv, $db);
    } catch (InvalidArgumentException $e) {
        $rejected = true;
    }
    must($rejected, 'CSV with invalid role is rejected');
    must((int) $db->query('SELECT COUNT(*) FROM staff_account_requests')->fetchColumn() === 2, 'Invalid file caused zero additional inserts');
    must((int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0, 'No staff accounts created');

    echo PHP_EOL . 'ALL STAFF REQUEST INTEGRATION TESTS PASSED.' . PHP_EOL;
} catch (Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, 'STOP: ' . $e->getMessage() . PHP_EOL);
} finally {
    $db = null;
    if ($invalidCsv !== null && is_file($invalidCsv)) {
        unlink($invalidCsv);
    }
    if ($created && $server instanceof PDO) {
        try {
            // Only this run's newly created, randomly named test database is dropped.
            $server->exec("DROP DATABASE `{$testDbName}`");
            echo 'Cleaned up disposable database: ' . $testDbName . PHP_EOL;
        } catch (Throwable $e) {
            $exitCode = 1;
            fwrite(STDERR, 'WARNING: Test DB cleanup failed: ' . $testDbName . '. ' . $e->getMessage() . PHP_EOL);
        }
    }
}

exit($exitCode);
