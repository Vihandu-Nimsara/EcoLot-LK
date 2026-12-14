<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('ECOLOT_ADMIN_DASHBOARD_TEST') !== '1'
    || !preg_match('/^ecolot_test_[a-z0-9_]+$/D', (string) getenv('DB_DATABASE'))) {
    exit(2);
}
require __DIR__ . '/support/bootstrap.php';
$db = Database::connection();
verify($db->query('SELECT DATABASE()')->fetchColumn() === getenv('DB_DATABASE'), 'Wrong database');
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    verify($ok, $label);
    $checks++;
};

$db->beginTransaction();
try {
    $db->exec("INSERT INTO users (user_id, full_name, mobile_number, password_hash, role, account_status, created_at)
        VALUES (1, 'Directory Admin', '94780000001', 'fictional', 'ADMIN', 'ACTIVE', '2026-09-30')");
    $db->exec('INSERT INTO administrators VALUES (1)');
    $db->exec("INSERT INTO users (full_name, mobile_number, password_hash, role, account_status, created_at)
        SELECT IF(seq = 1, 'A 100%_ literal', 'Duplicate Name'), CONCAT('94781', LPAD(seq,6,'0')), 'fictional',
            IF(seq <= 45,'COLLECTOR','RECYCLER'), IF(MOD(seq,2)=0,'ACTIVE','DISABLED'), '2026-09-30'
        FROM seq_1_to_70");
    $db->exec("INSERT INTO authorized_recyclers (user_id, company_name, business_address, district, submitted_at)
        SELECT user_id, CONCAT('Fictional Company ', user_id), 'Test', 'Colombo', '2026-09-30' FROM users WHERE role = 'RECYCLER'");
    $directory = new AdminUserDirectory($db);
    $pageOne = $directory->search(true, []);
    $pageTwo = $directory->search(true, ['page' => '2']);
    $check($pageOne['total'] === 45 && count($pageOne['rows']) === 20, 'Staff listing bounded with exact total');
    $check($pageOne['rows'][19]['id'] > $pageTwo['rows'][0]['id'], 'Stable tie-breaker for equal creation times');
    $check($directory->search(true, ['page' => '99'])['page'] === 3, 'Out-of-range page clamped');
    $check($directory->search(true, ['page' => ['2']])['page'] === 1, 'Invalid page defaults to first');
    $check($directory->search(true, ['q' => '%_'])['total'] === 1, 'LIKE metacharacters treated literally');
    $check($directory->search(true, ['q' => str_repeat('a', 121)])['total'] === 0, 'Long search input bounded');
    $check($directory->search(true, ['q' => 'Duplicate', 'role' => 'COLLECTOR', 'status' => 'DISABLED'])['total'] === 22,
        'Combined role, status and text filters');
    $check((int) $directory->staffSummary()['total'] === 45 && (int) $directory->staffSummary()['active'] === 22,
        'Staff summary retains full-scope counts');
    $check($directory->search(false, ['q' => 'Fictional Company', 'role' => 'RECYCLER'])['total'] === 25,
        'All Users can search by company');
    $recyclers = new AuthorizedRecycler($db);
    $listing = $recyclers->verificationList(['q' => 'Fictional', 'status' => 'PENDING', 'page' => 2]);
    $check($listing['total'] === 25 && count($listing['rows']) === 5, 'Recycler verification bounded with combined filters');
    $check($recyclers->verificationList(['status' => 'VERIFIED'])['total'] === 0, 'Recycler empty filtered results');
    Session::put('auth_user', ['id' => 1, 'role' => 'ADMIN']);
    $_GET = ['view' => 'requests', 'demo' => '1'];
    ob_start();
    (new AdminController())->Users();
    $html = (string) ob_get_clean();
    $check(str_contains($html, 'Account requests database is not initialized') && !str_contains($html, 'Open Interactive Demo'),
        'Legacy preview bookmark uses the persisted request page');
    foreach (['AtomicApprovedStaffProvisioningTest', 'StaffActivationSmsOutboxTest', 'StaffActivationDeliverySimulation'] as $class) {
        $check(!class_exists($class) && is_file(__DIR__ . "/support/$class.php"), 'Test adapter is outside runtime autoload');
    }
    echo "PASS: $checks directory, preview retirement and autoload assertions\n";
} finally {
    $db->rollBack();
}
