<?php
declare(strict_types=1);

/**
 * php scripts/import_staff_account_requests.php FILE.csv
 * php scripts/import_staff_account_requests.php FILE.csv --write --db=ecolot_test_staff_requests_1
 * Safety: --write can NEVER target ecolot_lk or other non-test database names.
 */
$root = dirname(__DIR__);
require_once $root . '/app/Core/MobileNumber.php';
require_once $root . '/app/Services/StaffAccountRequestCsvImporter.php';

$args = array_slice($argv, 1);
if ($args === [] || in_array('--help', $args, true)) {
    echo "Usage: php scripts/import_staff_account_requests.php FILE.csv [--write --db=ecolot_test_NAME]\n";
    echo "Default is a read-only CSV validation preview. Writes are restricted to test databases.\n";
    exit($args === [] ? 2 : 0);
}
$file = array_shift($args);
$write = in_array('--write', $args, true);
$databaseName = null;
foreach ($args as $arg) {
    if (str_starts_with($arg, '--db=')) {
        $databaseName = substr($arg, 5);
    } elseif ($arg !== '--write') {
        fwrite(STDERR, "Unknown argument. Run with --help.\n");
        exit(2);
    }
}
try {
    $importer = new StaffAccountRequestCsvImporter();
    $preview = $importer->preview($file);
    echo 'Valid unique rows: ' . count($preview['records']) . PHP_EOL;
    echo 'Repeated rows in CSV: ' . $preview['duplicates_in_file'] . PHP_EOL;
    echo 'Invalid rows: ' . count($preview['errors']) . PHP_EOL;
    foreach ($preview['errors'] as $error) {
        echo '  - ' . $error . PHP_EOL;
    }
    if ($preview['errors'] !== []) {
        fwrite(STDERR, "STOP: Invalid CSV. No database changes.\n");
        exit(1);
    }
    if (!$write) {
        echo "DRY RUN PASS: No database accessed or changed.\n";
        exit(0);
    }
    if (!is_string($databaseName) || preg_match('/^ecolot_test_[a-z0-9_]+$/', $databaseName) !== 1) {
        throw new InvalidArgumentException(
            'WRITE BLOCKED: --db must be an explicit ecolot_test_* database. Production imports are disabled.'
        );
    }
    $settings = require $root . '/config/database.php';
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $settings['host'], $settings['port'], $databaseName);
    $db = new PDO($dsn, (string) $settings['username'], (string) $settings['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== $databaseName) {
        throw new RuntimeException('Unexpected selected database. Import aborted.');
    }
    $db->exec("SET time_zone = '+05:30'");
    $result = $importer->import($file, $db);
    echo 'TEST DATABASE IMPORT SUCCESS: ' . json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'STOP: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
