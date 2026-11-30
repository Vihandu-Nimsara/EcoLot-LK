<?php
declare(strict_types=1);

// CLI only. Rehearse release-candidate additive DDL on a fresh local test DB.
if (PHP_SAPI !== 'cli' || count($argv) !== 1) {
    exit(2);
}
$root = dirname(__DIR__);
require_once $root . '/app/autoload.php';
require_once $root . '/tests/support/TestDatabase.php';
function n5check(bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . PHP_EOL;
}
function n5ddl(string $path): string {
    $sql = file_get_contents($path);
    if (!is_string($sql)) throw new RuntimeException('Missing DDL fixture');
    $sql = preg_replace('/^--[^\r\n]*(?:\r?\n|$)/m', '', $sql);
    return trim((string)$sql);
}
function n5snapshot(PDO $db): string {
    $snapshot = [];
    foreach (['users', 'administrators', 'staff_account_requests', 'audit_logs'] as $table) {
        $snapshot[$table] = $db->query('SELECT * FROM `' . $table . '`')->fetchAll(PDO::FETCH_ASSOC);
    }
    return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
}
$name = 'ecolot_test_staff_migration_n5_' . bin2hex(random_bytes(6));
$server = null; $db = null; $created = false; $exitCode = 0;
try {
    $candidates = [
        'staff_activation_tokens' => ['docs/staff-release-activation-tokens-phase4n5.sql', 'database/migrations/20261122_staff_activation_tokens.sql'],
        'staff_activation_sms_outbox' => ['docs/staff-release-sms-outbox-phase4n5.sql', 'database/migrations/20261122_staff_activation_sms_outbox.sql'],
    ];
    foreach ($candidates as $table => [$release, $historical]) {
        $ddl = n5ddl($root . '/' . $release);
        $expected = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TABLE', n5ddl($root . '/' . $historical));
        n5check($ddl === $expected && str_starts_with($ddl, 'CREATE TABLE `' . $table . '` (')
            && substr_count($ddl, ';') === 1, $table . ': exact tested DDL with strict create semantics');
    }
    // Refuse changed baseline helpers before connecting; do not load unreviewed SQL.
    $hashes = [
        'database/schema.sql' => '899eec43c77941cd4bb500967cffbeaaa94154e2de74c696be38f45346dee004',
        'tests/support/TestDatabase.php' => '0936c2ac8a92e0fa72e35cb127b283dad90d0fcf41f1d72d4238977660e9e405',
        'database/migrations/20261122_staff_account_requests.sql' => 'f491830dcb3d15239df4930caf5e4bdbd937a3c1e9f9fd64557d3bab29700d58'
    ];
    foreach ($hashes as $relative => $digest) {
        n5check(is_file($root . '/' . $relative) && hash_file('sha256', $root . '/' . $relative) === $digest,
            'Reviewed baseline: ' . $relative);
    }
    $cfg = require $root . '/config/database.php';
    $host = (string)($cfg['host'] ?? '');
    $port = (string)($cfg['port'] ?? '');
    if (!in_array($host, ['127.0.0.1', 'localhost', '::1'], true) || !ctype_digit($port)) {
        throw new LogicException('Local DB server required');
    }
    if (preg_match('/^ecolot_test_staff_migration_n5_[a-f0-9]{12}$/D', $name) !== 1) throw new LogicException('Unsafe test name');
    $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
    $dsn = 'mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4';
    $server = new PDO($dsn, (string)$cfg['username'], (string)$cfg['password'], $opts);
    $server->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created = true;
    echo 'Created disposable database: ' . $name . PHP_EOL;
    $db = new PDO($dsn . ';dbname=' . $name, (string)$cfg['username'], (string)$cfg['password'], $opts);
    n5check($db->query('SELECT DATABASE()')->fetchColumn() === $name, 'Disposable database selected');
    TestDatabase::loadSchema($db);
    n5check($db->query('SELECT DATABASE()')->fetchColumn() === $name, 'Schema loader retained disposable target');
    $db->exec(n5ddl($root . '/database/migrations/20261122_staff_account_requests.sql'));
    n5check((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0, 'No existing accounts copied');
    $db->exec("INSERT INTO users (user_id,full_name,mobile_number,password_hash,role,account_status) VALUES (1,'Fictional Migration Admin','0710001001','unused','ADMIN','ACTIVE')");
    $db->exec('INSERT INTO administrators(user_id) VALUES (1)');
    $db->exec("INSERT INTO staff_account_requests (source_response_key,submitted_at,full_name,email,mobile_number,requested_role,organization_name,employee_reference) VALUES (REPEAT('a',64),CURRENT_TIMESTAMP,'Fictional Migration Test','migration@example.com','0710001002','COLLECTOR','Test Council','TEST-MIGRATION')");
    $before = n5snapshot($db);
    foreach ($candidates as $table => [$release, $historical]) {
        n5check($db->query('SELECT DATABASE()')->fetchColumn() === $name, 'Target confirmed before ' . $table);
        $db->exec(n5ddl($root . '/' . $release));
        n5check((int)$db->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn() === 0, $table . ' created empty');
        $stmt = $db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $stmt->execute([$table]);
        n5check(strcasecmp((string)$stmt->fetchColumn(), 'InnoDB') === 0, $table . ' uses InnoDB');
        $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=?");
        $stmt->execute([$table]);
        n5check((int)$stmt->fetchColumn() === ($table === 'staff_activation_tokens' ? 2 : 4), $table . ' foreign keys present');
        $stmt = $db->prepare('SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND NON_UNIQUE=0');
        $stmt->execute([$table]);
        n5check((int)$stmt->fetchColumn() === ($table === 'staff_activation_tokens' ? 4 : 3), $table . ' uniqueness constraints present');
        $denied = false;
        try { $db->exec(n5ddl($root . '/' . $release)); }
        catch (PDOException $e) { $denied = (int)($e->errorInfo[1] ?? 0) === 1050; }
        n5check($denied, $table . ': repeated strict DDL rejected (no silent skip)');
    }
    n5check(n5snapshot($db) === $before, 'Existing users, administrator, request and audit data unchanged');
    n5check($db->query('SELECT DATABASE()')->fetchColumn() === $name, 'Final connection still disposable');
    echo "ALL PHASE 4N5 DISPOSABLE RELEASE DDL REHEARSAL TESTS PASSED.\nNO PRODUCTION DATABASE OR SMS USED.\n";
} catch (Throwable $e) {
    $exitCode = 1;
    // Do not print raw connection errors or credentials.
    fwrite(STDERR, 'Migration rehearsal stopped: ' . ($e instanceof RuntimeException && str_starts_with($e->getMessage(), 'FAIL: ') ? $e->getMessage() : $e::class) . PHP_EOL);
} finally {
    $db = null;
    if ($created && $server instanceof PDO) {
        try { $server->exec("DROP DATABASE `{$name}`"); echo 'Cleaned up disposable database: ' . $name . PHP_EOL; }
        catch (Throwable $e) { $exitCode = 1; fwrite(STDERR, 'Cleanup failed; preserve this exact disposable DB name: ' . $name . PHP_EOL); }
    }
}
exit($exitCode);
