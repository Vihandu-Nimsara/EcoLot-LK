<?php
declare(strict_types=1);
/** Disposable MariaDB test for the read-only Admin staff-request directory. */
$root = dirname(__DIR__);
define('APP_ROOT', $root);
require_once $root . '/app/Core/Model.php';
require_once $root . '/app/autoload.php';
Session::start();
require_once $root . '/app/Core/MobileNumber.php';
require_once $root . '/app/Models/AdminStaffRequestDirectory.php';
require_once $root . '/app/Services/StaffAccountRequestCsvImporter.php';
require_once $root . '/tests/support/TestDatabase.php';

function mustCheck(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo 'PASS: ' . $label . PHP_EOL;
}

$name = 'ecolot_test_staff_directory_' . bin2hex(random_bytes(6));
if (preg_match('/^ecolot_test_staff_directory_[a-f0-9]{12}$/', $name) !== 1) {
    throw new RuntimeException('Unsafe test database name.');
}
$server = null;
$db = null;
$created = false;
$exitCode = 0;
try {
    $config = require $root . '/config/database.php';
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    $dsn = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $config['host'], $config['port']);
    $server = new PDO($dsn, (string) $config['username'], (string) $config['password'], $options);
    $server->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created = true;
    echo "Created disposable database: {$name}" . PHP_EOL;
    $db = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $config['host'], $config['port'], $name),
        (string) $config['username'], (string) $config['password'], $options
    );
    $db->exec("SET time_zone = '+05:30'");
    mustCheck($db->query('SELECT DATABASE()')->fetchColumn() === $name, 'Connected to disposable database');
    TestDatabase::loadSchema($db);
    $sql = file_get_contents($root . '/database/migrations/20261122_staff_account_requests.sql');
    if ($sql === false) {
        throw new RuntimeException('Migration file unavailable.');
    }
    $db->exec($sql);

    $imported = (new StaffAccountRequestCsvImporter())->import(
        $root . '/docs/samples/staff-account-requests-sample.csv', $db
    );
    mustCheck($imported['inserted'] === 2, 'Two requests imported');
    $directory = new AdminStaffRequestDirectory($db);
    $summary = $directory->summary();
    mustCheck($summary === ['total' => 2, 'pending' => 2, 'approved' => 0, 'rejected' => 0], 'Summary from real DB');

    $firstPage = $directory->search([], 1, 1);
    $secondPage = $directory->search([], 2, 1);
    mustCheck(
        $firstPage['filtered_total'] === 2 && $firstPage['pages'] === 2
        && $firstPage['page'] === 1 && $secondPage['page'] === 2
        && count($firstPage['rows']) === 1 && count($secondPage['rows']) === 1
        && $firstPage['rows'][0]['request_id'] !== $secondPage['rows'][0]['request_id'],
        'Server-side pagination returns distinct rows'
    );
    mustCheck($directory->search(['status' => 'REJECTED'])['filtered_total'] === 0, 'Status filter');
    mustCheck($directory->search(['role' => 'ADMIN'])['filtered_total'] === 2, 'Invalid role never enters query');

    $db->exec("UPDATE staff_account_requests SET full_name = '<script>alert(1)</script>' ORDER BY request_id LIMIT 1");
    $requestData = [
        'state' => 'ready',
        'summary' => $directory->summary(),
        'listing' => $directory->search(),
    ];
    $basePath = '/EcoLot-LK/public';
    $userUrl = $basePath . '/admin/users';
    $h = static fn ($value): string => htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
    ob_start();
    require $root . '/app/Views/admin/staff-account-requests-live.php';
    $html = (string) ob_get_clean();
    mustCheck(str_contains($html, '&lt;script&gt;') && !str_contains($html, '<script>'), 'Untrusted names escaped in view');
    mustCheck(str_contains($html, 'name="_csrf_token"') && str_contains($html, '/admin/staff-requests/') && !str_contains($html, '<details class="srl-details"'), 'Admin review forms use CSRF and a dialog');
    mustCheck((int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0, 'No user accounts created');
    echo PHP_EOL . 'ALL STAFF REQUEST DIRECTORY TESTS PASSED.' . PHP_EOL;
} catch (Throwable $e) {
    $exitCode = 1;
    fwrite(STDERR, 'STOP: ' . $e->getMessage() . PHP_EOL);
} finally {
    $db = null;
    if ($created && $server instanceof PDO) {
        try {
            $server->exec("DROP DATABASE `{$name}`");
            echo 'Cleaned up disposable database: ' . $name . PHP_EOL;
        } catch (Throwable $e) {
            $exitCode = 1;
            fwrite(STDERR, 'WARNING: Test database cleanup failed: ' . $name . ' — ' . $e->getMessage() . PHP_EOL);
        }
    }
}
exit($exitCode);
