<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('ECOLOT_BID_TEST') !== '1'
    || !preg_match('/^ecolot_test_[a-z0-9_]+$/D', (string) getenv('DB_DATABASE'))) {
    exit(2);
}
require __DIR__ . '/support/bootstrap.php';
require APP_ROOT . '/database/demo/recycler-bids-fixture.php';

$db = Database::connection();
$originalDatabase = $db->query('SELECT DATABASE()')->fetchColumn();
verify($originalDatabase === getenv('DB_DATABASE'), 'Wrong database target');
$reportDatabase = 'ecolot_test_admin_report_' . bin2hex(random_bytes(8));
$count = 0;
$check = static function (bool $condition, string $label) use (&$count): void {
    verify($condition, $label);
    $count++;
};
$exec = static function (string $sql, array $args = []) use ($db): void {
    $db->prepare($sql)->execute($args);
};
$render = static function (array $query): array {
    $_GET = $query;
    http_response_code(200);
    ob_start();
    try {
        (new AdminController())->reports();
        return [http_response_code(), (string) ob_get_contents()];
    } finally {
        ob_end_clean();
    }
};

// Reports aggregate all rows in the database, including rows committed by other suites.
$db->exec("CREATE DATABASE `$reportDatabase` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    $db->exec("USE `$reportDatabase`");
    TestDatabase::loadSchema($db);
    $db->beginTransaction();
    $fixture = recyclerBidFixture($db, bin2hex(random_bytes(12)));
    $admin = $fixture['users']['admin'];
    $staff = $fixture['users']['collector'];
    $exec("UPDATE users SET created_by_admin_user_id = ? WHERE user_id = ?", [$admin, $staff]);
    $exec("INSERT INTO audit_logs (actor_user_id, action_type, entity_type, entity_id, details, created_at)
        VALUES (?, 'STAFF_CREATED', 'USER', ?, 'Synthetic private token sentinel', CURRENT_TIMESTAMP)", [$admin, $staff]);
    $events = (new AdminDashboardService($db))->recentActivity(25);
    $check(count(array_filter($events, static fn (array $event): bool =>
        ($event['source'] === 'account' && $event['sort_id'] === $staff)
        || str_contains($event['title'], 'Staff Created'))) === 1, 'One staff creation event');
    if (($argv[1] ?? '') === '--dashboard-duplicate') {
        return;
    }

    $exec("UPDATE users SET full_name = '<Fictional Admin>' WHERE user_id = ?", [$admin]);
    $exec("UPDATE e_waste_requests SET submitted_at = '2026-09-30 23:59:59' WHERE public_user_id = ?", [$fixture['users']['public']]);
    $exec("UPDATE schedule_collections SET verified_at = '2026-09-30 23:59:59'");
    $exec("UPDATE collection_records SET pickup_attempted_at = '2026-09-30 00:00:00'");
    $exec("UPDATE e_lots SET created_at = '2026-09-30 12:00:00' WHERE e_lot_id = ?", [$fixture['lot']]);
    $exec("INSERT INTO recycler_bids (e_lot_id, recycler_user_id, bid_amount, submitted_at)
        VALUES (?, ?, 500.25, '2026-09-29 23:59:58')", [$fixture['lot'], $fixture['users']['recycler']]);
    $exec("UPDATE recycler_bids SET bid_status = 'WINNING', submitted_at = '2026-09-29 23:59:59',
        reviewed_at = '2026-09-30 23:59:59', reviewed_by_officer_user_id = ? WHERE bid_id = ?",
        [$fixture['users']['officer'], $fixture['competitorBid']]);
    $exec("UPDATE e_lots SET lot_status = 'AWARDED' WHERE e_lot_id = ?", [$fixture['lot']]);
    $exec("INSERT INTO handover_records (winning_bid_id, handover_status, handover_date, recorded_by_officer_user_id)
        VALUES (?, 'COMPLETED', '2026-10-01 00:00:00', ?)", [$fixture['competitorBid'], $fixture['users']['officer']]);
    $exec("INSERT INTO request_items (request_id, waste_item_id, quantity, estimated_weight_kg, item_condition, applied_risk_level)
        SELECT request_id, waste_item_id, 2, 99, 'WORKING', 'LOW' FROM request_items WHERE request_item_id = ?", [$fixture['requestItem']]);
    $secondItem = $db->lastInsertId();
    $exec("INSERT INTO collection_record_items (collection_record_id, request_item_id, actual_quantity, actual_weight_kg,
        actual_condition, actual_risk_level, item_result)
        SELECT collection_record_id, ?, 2, 3.125, 'DAMAGED', 'MEDIUM', 'COLLECTED'
        FROM collection_record_items WHERE request_item_id = ?", [$secondItem, $fixture['requestItem']]);
    $exec("INSERT INTO request_items (request_id, waste_item_id, quantity, estimated_weight_kg, item_condition, applied_risk_level)
        SELECT request_id, waste_item_id, 1, 250, 'UNKNOWN', 'LOW' FROM request_items WHERE request_item_id = ?", [$fixture['requestItem']]);
    $missedItem = $db->lastInsertId();
    $exec("INSERT INTO collection_record_items (collection_record_id, request_item_id, actual_quantity, item_result)
        SELECT collection_record_id, ?, 0, 'NOT_COLLECTED' FROM collection_record_items WHERE request_item_id = ?",
        [$missedItem, $fixture['requestItem']]);
    $report = new AdminReport($db);
    $period = ['period' => 'custom', 'from' => '2026-09-30', 'to' => '2026-09-30'];
    $range = ReportRange::fromQuery($period);
    $filters = ['area' => '', 'campaign' => '', 'category' => '', 'q' => '', 'action' => '', 'page' => 1];
    $overview = $report->load('overview', $range, $filters);
    $check((int) $overview['cards']['Submitted pickup requests'] === 1, 'Two items still count as one request');
    $check($overview['cards']['Verified collected weight (kg)'] === '15.225', 'Verified exact actual weight, excluding requested estimate');
    $check((int) $overview['cards']['E-Lots awarded'] === 1, 'Inclusive decision timestamp');
    $check((int) $overview['cards']['Completed handover events'] === 0, 'Exclusive next-day completion boundary');
    $collections = $report->load('collections', $range, $filters);
    $check((int) $collections['cards']['Actual items collected'] === 7, 'Collected quantities aggregated at item grain');
    $check(count($collections['tables'][0][2]) === 2, 'Stored collected risk separates item groups');
    $check((int) $collections['cards']['Collected items missing weight'] === 0, 'Uncollected item weight is outside the collected cohort');
    $check((int) $collections['tables'][1][2][0]['total'] === 1, 'Pickup attempt counted once');
    $exec("UPDATE schedule_collections SET verification_status = 'PENDING', verified_by_officer_user_id = NULL, verified_at = NULL");
    $check($report->load('collections', $range, $filters)['cards']['Verified portion (kg)'] === 'Not recorded',
        'Unverified weight excluded from verified portion');
    $check($report->load('collections', $range, array_replace($filters, ['category' => '999999']))['cards']['Actual recorded weight (kg)'] === 'Not recorded',
        'Empty matching item cohort does not measure zero kg');
    $dimensions = $db->query('SELECT campaign_id, postal_area_id FROM area_collection_schedules')->fetch();
    $check($report->load('collections', $range, array_replace($filters, [
        'category' => (string) $fixture['category'], 'area' => (string) $dimensions['postal_area_id'], 'campaign' => (string) $dimensions['campaign_id'],
    ]))['cards']['Actual recorded weight (kg)'] === '15.225', 'Combined category, area and campaign filters');
    $lots = $report->load('lots', $range, $filters);
    $check($lots['tables'][1][2] === [] && (int) $lots['cards']['Awarded E-Lots'] === 1, 'Bid submission and award cohorts differ');
    $check($lots['tables'][2][2][3] === ['COMPLETED', 1, '1000.00'], 'Award outcome and exact amount reconcile');
    $allLots = $report->load('lots', ReportRange::fromQuery([]), $filters);
    $check((int) $allLots['cards']['E-Lots receiving bids'] === 1 && (int) $allLots['cards']['Participating recyclers'] === 2,
        'Multiple bids do not inflate lot participation');
    $check($report->load('recyclers', $range, $filters)['tables'][0][2][0]['license_status'] === 'VALID', 'Current selected licence shown');

    for ($i = 0; $i < 27; $i++) {
        $exec("INSERT INTO audit_logs (actor_user_id, action_type, entity_type, entity_id, details, created_at)
            VALUES (?, 'REPORT_TEST', '<Entity>', ?, 'Private OTP sentinel', '2026-09-30 23:59:59')", [$admin, $i + 1]);
    }
    $exec("UPDATE users SET account_status = 'DISABLED' WHERE user_id = ?", [$admin]);
    $audit = $report->load('audit', $range, array_replace($filters, ['action' => 'REPORT_TEST']));
    $check(count($audit['tables'][0][2]) === AdminReport::PAGE_SIZE && $audit['hasNext'], 'Inactive actor events remain in audit history');
    $exec("UPDATE users SET account_status = 'ACTIVE' WHERE user_id = ?", [$admin]);
    Session::put('auth_user', ['id' => $admin, 'role' => 'ADMIN', 'name' => 'Fictional Admin']);
    [$status, $html] = $render($period + ['tab' => 'audit', 'action' => 'REPORT_TEST']);
    $check($status === 200 && str_contains($html, 'Next page'), 'Audit entry point paginates');
    $check(str_contains($html, '&lt;Fictional Admin&gt;') && str_contains($html, '&lt;Entity&gt;')
        && !str_contains($html, 'Private OTP sentinel'), 'Audit data escaped and details omitted');
    [$status, $html] = $render($period + ['tab' => 'audit', 'action' => 'REPORT_TEST', 'page' => '2']);
    $check($status === 200 && str_contains($html, 'Previous page') && !str_contains($html, 'Next page'), 'Audit second page stable');
    [$status, $html] = $render($period + ['tab' => 'audit', 'q' => '%']);
    $check($status === 200 && str_contains($html, 'No matching records'), 'Literal wildcard search');
    foreach (['overview', 'collections', 'lots', 'recyclers'] as $tab) {
        $check($render($period + ['tab' => $tab])[0] === 200, "Admin $tab entry point");
    }
    $check($render(['period' => 'custom', 'from' => '2026-02-30', 'to' => '2026-02-30'])[0] === 422, 'Invalid date safely rejected');
    $check($render(['period' => 'custom', 'from' => '2026-10-01', 'to' => '2026-09-30'])[0] === 422, 'Reversed dates safely rejected');
    $check($render(['tab' => 'audit', 'page' => ['1']])[0] === 422, 'Invalid page shape safely rejected');
    echo "PASS: $count Admin report, audit and Dashboard assertions\n";
} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    $db->exec("USE `$originalDatabase`");
    $db->exec("DROP DATABASE `$reportDatabase`");
}
