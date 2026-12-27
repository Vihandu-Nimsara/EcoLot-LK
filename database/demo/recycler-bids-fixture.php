<?php
declare(strict_types=1);

// Development only. The caller owns the transaction. No schema/seed changes.
function recyclerBidFixture(PDO $db, string $password): array
{
    $tag = 'BID-' . bin2hex(random_bytes(5));
    $documentPath = 'uploads/recycler-licenses/' . strtolower($tag) . '.pdf';
    $storagePath = dirname(__DIR__, 2) . '/storage/' . $documentPath;
    $documentDirectory = dirname($storagePath);
    if (!is_dir($documentDirectory) && !mkdir($documentDirectory, 0750, true) && !is_dir($documentDirectory)) {
        throw new RuntimeException('Could not create fixture licence directory.');
    }
    // Renderable one-page evidence shared by the two fictional licences.
    $pageContent = "BT /F1 12 Tf 20 50 Td (Synthetic fixture $tag) Tj ET\n";
    $objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 100] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        '<< /Length ' . strlen($pageContent) . " >>\nstream\n" . $pageContent . 'endstream',
    ];
    $document = "%PDF-1.4\n";
    $offsets = "0000000000 65535 f \n";
    foreach ($objects as $index => $object) {
        $offsets .= sprintf("%010d 00000 n \n", strlen($document));
        $document .= ($index + 1) . " 0 obj\n$object\nendobj\n";
    }
    $xref = strlen($document);
    $document .= "xref\n0 6\n{$offsets}trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    $file = fopen($storagePath, 'xb');
    if ($file === false) {
        throw new RuntimeException('Could not create fixture licence evidence.');
    }
    $written = fwrite($file, $document);
    fclose($file);
    if ($written !== strlen($document)) {
        throw new RuntimeException('Could not write fixture licence evidence.');
    }
    $documentHash = hash('sha256', $document);
    $expiry = $db->query('SELECT CURRENT_DATE + INTERVAL 1 YEAR')->fetchColumn();
    $insert = static function (string $sql, array $parameters = []) use ($db): int {
        $statement = $db->prepare($sql);
        $statement->execute($parameters);
        return (int) $db->lastInsertId();
    };
    $users = [];
    $mobiles = [];
    foreach (['admin' => 'ADMIN', 'officer' => 'MUNICIPAL_OFFICER', 'collector' => 'COLLECTOR', 'public' => 'PUBLIC_USER', 'recycler' => 'RECYCLER', 'competitor' => 'RECYCLER'] as $key => $role) {
        $mobile = '947' . (string) random_int(10000000, 99999999);
        $users[$key] = $insert("INSERT INTO users (full_name, mobile_number, password_hash, role, account_status, mobile_verified_at) VALUES (?, ?, ?, ?, 'ACTIVE', CURRENT_TIMESTAMP)", [$tag . ' ' . $key, $mobile, password_hash($password, PASSWORD_DEFAULT), $role]);
        $mobiles[$key] = $mobile;
    }
    $insert('INSERT INTO administrators (user_id) VALUES (?)', [$users['admin']]);
    $insert('INSERT INTO municipal_officers (user_id) VALUES (?)', [$users['officer']]);
    $insert('INSERT INTO collectors (user_id) VALUES (?)', [$users['collector']]);
    $category = $insert('INSERT INTO waste_categories (category_name) VALUES (?)', [$tag . ' Electronics']);
    $item = $insert('INSERT INTO e_waste_items (category_id, item_name) VALUES (?, ?)', [$category, $tag . ' Laptop']);
    foreach (['recycler', 'competitor'] as $key) {
        $owner = $users[$key];
        $admin = $users['admin'];
        $licenseNumber = $tag . '-' . $key;
        $insert("INSERT INTO authorized_recyclers
            (user_id, company_name, business_address, district, verification_status, reviewed_by_admin_user_id, reviewed_at)
            VALUES (?, ?, 'Development fixture address', 'Colombo', 'VERIFIED', ?, CURRENT_TIMESTAMP)", [$owner, $tag . ' ' . $key, $admin]);
        $licenseId = $insert("INSERT INTO recycler_licenses
            (recycler_user_id, license_number, expiry_date, license_status, document_path, reviewed_by_admin_user_id, reviewed_at)
            VALUES (?, ?, ?, 'VALID', ?, ?, CURRENT_TIMESTAMP)", [$owner, $licenseNumber, $expiry, $documentPath, $admin]);
        $db->prepare('UPDATE authorized_recyclers SET current_license_id = ? WHERE user_id = ?')->execute([$licenseId, $owner]);
        $insert("INSERT INTO recycler_license_scopes
            (license_id, category_id, activity_type, covers_high_risk, authorization_basis, waste_description,
             evidence_reference, licence_conditions, license_number, expiry_date, document_path, document_sha256,
             scope_status, proposed_by_admin_user_id, reviewed_by_admin_user_id, reviewed_at, review_note)
            VALUES (?, ?, 'RECYCLING', 1, 'SWML', 'Synthetic damaged electronics', 'Fixture document',
             'Synthetic test authorization only', ?, ?, ?, ?, 'VERIFIED', ?, ?, CURRENT_TIMESTAMP, 'Fictional fixture review')",
            [$licenseId, $category, $licenseNumber, $expiry, $documentPath, $documentHash, $admin, $admin]);
        $insert("INSERT INTO recycler_authorized_activities
            (recycler_user_id, activity_type, activity_status, reviewed_by_admin_user_id, reviewed_at)
            VALUES (?, 'RECYCLING', 'APPROVED', ?, CURRENT_TIMESTAMP)", [$owner, $admin]);
        $insert("INSERT INTO recycler_capabilities
            (recycler_user_id, category_id, can_handle_high_risk, capability_status, reviewed_by_admin_user_id, reviewed_at)
            VALUES (?, ?, 1, 'APPROVED', ?, CURRENT_TIMESTAMP)", [$owner, $category, $admin]);
    }
    $area = $insert('INSERT INTO postal_code_areas (postal_code, area_name) VALUES (?, ?)', [substr($tag, 4), $tag . ' Area']);
    $insert('INSERT INTO public_profiles (user_id, postal_area_id, address) VALUES (?, ?, ?)', [$users['public'], $area, 'Development pickup address']);
    // One campaign per calendar month: reuse the current campaign if present.
    $campaign = $db->query("SELECT campaign_id FROM monthly_campaigns WHERE campaign_month = DATE_FORMAT(CURRENT_DATE, '%Y-%m-01')")->fetchColumn();
    if (!$campaign) $campaign = $insert("INSERT INTO monthly_campaigns (created_by_officer_user_id, campaign_name, campaign_month) VALUES (?, ?, DATE_FORMAT(CURRENT_DATE, '%Y-%m-01'))", [$users['officer'], $tag]);
    $schedule = $insert("INSERT INTO area_collection_schedules (campaign_id, postal_area_id, created_by_officer_user_id, collection_date, request_cutoff_at, request_capacity, schedule_status) VALUES (?, ?, ?, CURRENT_DATE + INTERVAL 3 DAY, CURRENT_TIMESTAMP + INTERVAL 1 DAY, 10, 'OPEN')", [$campaign, $area, $users['officer']]);
    $insert('INSERT INTO schedule_assignments (schedule_id, collector_user_id, assigned_by_officer_user_id) VALUES (?, ?, ?)', [$schedule, $users['collector'], $users['officer']]);
    $request = $insert("INSERT INTO e_waste_requests (public_user_id, schedule_id, pickup_address) VALUES (?, ?, 'Development pickup address')", [$users['public'], $schedule]);
    $requestItem = $insert("INSERT INTO request_items (request_id, waste_item_id, quantity, estimated_weight_kg, item_condition, applied_risk_level) VALUES (?, ?, 5, 12.5, 'DAMAGED', 'HIGH')", [$request, $item]);
    $collection = $insert("INSERT INTO schedule_collections (schedule_id, submitted_by_collector_user_id, verification_status, verified_by_officer_user_id, verified_at) VALUES (?, ?, 'VERIFIED', ?, CURRENT_TIMESTAMP)", [$schedule, $users['collector'], $users['officer']]);
    $record = $insert("INSERT INTO collection_records (schedule_collection_id, request_id, pickup_result, pickup_attempted_at) VALUES (?, ?, 'COLLECTED', CURRENT_TIMESTAMP)", [$collection, $request]);
    $recordItem = $insert("INSERT INTO collection_record_items (collection_record_id, request_item_id, actual_quantity, actual_weight_kg, actual_condition, item_result, actual_risk_level) VALUES (?, ?, 5, 12.1, 'DAMAGED', 'COLLECTED', 'HIGH')", [$record, $requestItem]);
    $lot = $insert("INSERT INTO e_lots (lot_code, created_by_collector_user_id, category_id, title, lot_status, verified_by_officer_user_id, verified_at, bidding_open_at, bidding_close_at) VALUES (?, ?, ?, 'Development laptop lot', 'OPEN_FOR_BIDDING', ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP - INTERVAL 1 DAY, CURRENT_TIMESTAMP + INTERVAL 7 DAY)", [$tag, $users['collector'], $category, $users['officer']]);
    $insert('INSERT INTO e_lot_items (record_item_id, e_lot_id) VALUES (?, ?)', [$recordItem, $lot]);
    $competitorBid = $insert("INSERT INTO recycler_bids (e_lot_id, recycler_user_id, bid_amount) VALUES (?, ?, 1000)", [$lot, $users['competitor']]);
    return compact('users', 'mobiles', 'category', 'lot', 'requestItem', 'competitorBid', 'tag');
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if (getenv('ECOLOT_DEMO_FIXTURE') !== '1' || !getenv('ECOLOT_DEMO_PASSWORD') || !str_starts_with((string) getenv('DB_DATABASE'), 'ecolot_demo_')) {
        fwrite(STDERR, "Set ECOLOT_DEMO_FIXTURE=1, ECOLOT_DEMO_PASSWORD, and DB_DATABASE=ecolot_demo_<name>. Import the schema into that development database first.\n");
        exit(1);
    }
    require dirname(__DIR__, 2) . '/app/Core/Database.php';
    $db = Database::connection();
    $db->beginTransaction();
    try {
        $fixture = recyclerBidFixture($db, (string) getenv('ECOLOT_DEMO_PASSWORD'));
        $db->commit();
        echo json_encode($fixture, JSON_PRETTY_PRINT) . "\n";
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}
