<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/autoload.php';

// No database connection: a stub supports only SELECT DATABASE(). Any other
// statement or attempted transaction is a test failure.
final class PhaseN2DatabaseName extends PDOStatement
{
    public function __construct(private mixed $name) {}
    public function fetchColumn(int $column = 0): mixed { return $this->name; }
}
final class PhaseN2GuardPDO extends PDO
{
    public int $reads = 0;
    public function __construct(private mixed $name) {}
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if ($query !== 'SELECT DATABASE()') throw new RuntimeException('Unexpected query.');
        ++$this->reads;
        return new PhaseN2DatabaseName($this->name);
    }
    public function beginTransaction(): bool { throw new RuntimeException('Unexpected transaction.'); }
    public function prepare(string $query, array $options = []): PDOStatement|false { throw new RuntimeException('Unexpected prepare.'); }
    public function exec(string $statement): int|false { throw new RuntimeException('Unexpected write.'); }
}
function phaseN2Reject(callable $fn, string $class): void
{
    try { $fn(); } catch (Throwable $e) {
        if ($e::class !== $class) throw new RuntimeException('Unexpected exception: ' . $e::class, 0, $e);
        return;
    }
    throw new RuntimeException('Expected denial.');
}
foreach (['ecolot_lk', 'ecolot_test_', 'production', null, false, 'ecolot_test_demo-other'] as $name) {
    $db = new PhaseN2GuardPDO($name);
    phaseN2Reject(fn() => (new AdminApprovedStaffProvisioningService($db))->provision(1, 1), DomainException::class);
    phaseN2Reject(fn() => (new AdminStaffService($db))->createStaff(1, 'Test Staff', 'test@example.com', '0771234567', 'COLLECTOR'), DomainException::class);
    if ($db->reads !== 2) throw new RuntimeException('Guard must inspect actual selected DB.');
    echo 'PASS: Both legacy APIs deny non-test DB before writes: ' . var_export($name, true) . PHP_EOL;
}
$db = new PhaseN2GuardPDO('ecolot_test_n2_fixture');
phaseN2Reject(fn() => (new AdminApprovedStaffProvisioningService($db))->provision(0, 1), InvalidArgumentException::class);
if ($db->reads !== 1) throw new RuntimeException('Expected one DB name check.');
echo 'PASS: Disposable DB retains legacy provision input validation path.' . PHP_EOL;
echo 'ALL PHASE 4N2 LEGACY GUARD SMOKE TESTS PASSED. NO DATABASE OR SMS USED.' . PHP_EOL;
