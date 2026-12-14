<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('ECOLOT_BID_TEST') !== '1'
    || !preg_match('/^ecolot_test_[a-z0-9_]+$/D', (string) getenv('DB_DATABASE'))) {
    fwrite(STDERR, "Requires an isolated ECOLOT_BID_TEST database.\n");
    exit(2);
}
require __DIR__ . '/support/bootstrap.php';
require APP_ROOT . '/database/demo/recycler-bids-fixture.php';
require __DIR__ . '/support/RecyclerLotFixture.php';

$db = Database::connection();
verify($db->query('SELECT DATABASE()')->fetchColumn() === getenv('DB_DATABASE'), 'Wrong database');
$db->beginTransaction();
try {
    $f = recyclerBidFixture($db, bin2hex(random_bytes(12)));
    $db->commit();
} catch (Throwable $error) {
    $db->rollBack();
    throw $error;
}

$exec = static function (string $sql, array $params) use ($db): void {
    $db->prepare($sql)->execute($params);
};
$reject = static function (callable $operation, string $message): void {
    try {
        $operation();
    } catch (DomainException) {
        return;
    }
    throw new RuntimeException($message);
};

$lot = $f['lot'];
$owner = $f['users']['recycler'];
$officer = $f['users']['officer'];
$service = new RecyclerBidService($db);
$lots = new ELot($db);
$officerLots = new OfficerELot($db);
$bid = $service->placeBid($owner, $lot, '200');
$exec('UPDATE recycler_capabilities SET can_handle_high_risk = 0 WHERE recycler_user_id = ?', [$owner]);
$exec('UPDATE request_items SET applied_risk_level = ? WHERE request_item_id = ?', ['LOW', $f['requestItem']]);

verify(!(bool) $lots->findVisibleForRecycler($lot, $owner)['can_bid'], 'Actual HIGH must disable bidding even with request LOW');
verify($lots->eligibleForRecycler($owner) === [], 'Actual HIGH must exclude lot from eligible list');
verify(!(bool) array_column($officerLots->details($lot, $officer)['bids'], 'eligible', 'bid_id')[$bid], 'Officer candidate must apply same source risk');
$reject(fn () => $service->updateBid($owner, $bid, '300'), 'Actual HIGH bypassed on revision');
$exec("INSERT INTO e_lots (lot_code, created_by_collector_user_id, category_id, title, lot_status,
    verified_by_officer_user_id, verified_at, bidding_open_at, bidding_close_at)
    SELECT CONCAT(lot_code, '-risk'), created_by_collector_user_id, category_id, title, lot_status,
        verified_by_officer_user_id, verified_at, bidding_open_at, bidding_close_at FROM e_lots WHERE e_lot_id = ?", [$lot]);
$newLot = (int) $db->lastInsertId();
verify(!$lots->isEligible($newLot, $f['users']['competitor']), 'A lot without collected sources must fail closed');
addRecyclerLotSource($db, $lot, $newLot, 'LOW', 'HIGH');
$reject(fn () => $service->placeBid($owner, $newLot, '200'), 'Actual HIGH bypassed at creation');
verify($lots->isEligible($newLot, $f['users']['competitor']), 'Approved HIGH capability allows bid with valid evidence');
$exec('UPDATE recycler_capabilities SET can_handle_high_risk = 1 WHERE recycler_user_id = ?', [$owner]);
$current = (new AuthorizedRecycler($db))->selectedLicenseForRecycler($owner);
$scope = $db->query('SELECT * FROM recycler_license_scopes WHERE license_id = ' . (int) $current['license_id'])->fetch();
$pendingScope = "UPDATE recycler_license_scopes SET scope_status = 'PENDING',
    reviewed_at = NULL, reviewed_by_admin_user_id = NULL, review_note = NULL WHERE scope_id = ?";
$restoreScope = "UPDATE recycler_license_scopes SET scope_status = 'VERIFIED',
    reviewed_at = ?, reviewed_by_admin_user_id = ?, review_note = ? WHERE scope_id = ?";
$scopeReview = [$scope['reviewed_at'], $scope['reviewed_by_admin_user_id'], $scope['review_note'], $scope['scope_id']];
$exec($pendingScope, [$scope['scope_id']]);
verify($lots->findVisibleForRecycler($newLot, $owner) === null, 'Pending scope hides available lot from non-bidder');
verify(!(bool) $lots->findVisibleForRecycler($lot, $owner)['can_bid'], 'Owned history remains visible with pending scope');
$reject(fn () => $service->placeBid($owner, $newLot, '200'), 'Pending scope allowed bid creation');
$reject(fn () => $service->updateBid($owner, $bid, '300'), 'Pending scope allowed revision');
$exec($restoreScope, $scopeReview);
$exec('UPDATE recycler_license_scopes SET document_sha256 = ? WHERE scope_id = ?', [str_repeat('a',64), $scope['scope_id']]);
verify(!$lots->isEligible($newLot, $owner), 'Mismatched document hash denies eligibility');
$exec('UPDATE recycler_license_scopes SET document_sha256 = ? WHERE scope_id = ?', [$scope['document_sha256'], $scope['scope_id']]);
$exec('UPDATE recycler_license_scopes SET covers_high_risk = 0 WHERE scope_id = ?', [$scope['scope_id']]);
verify(!$lots->isEligible($newLot, $owner), 'A high-risk capability cannot substitute for high-risk scope evidence');
$exec('UPDATE recycler_license_scopes SET covers_high_risk = 1 WHERE scope_id = ?', [$scope['scope_id']]);
$document = APP_ROOT . '/storage/' . $current['document_path'];
$original = file_get_contents($document);
verify(is_string($original), 'Synthetic licence PDF is readable');
try {
    file_put_contents($document, "%PDF-1.4\nSynthetic replacement bytes\n%%EOF\n");
    verify(!$lots->isEligible($newLot, $owner), 'Changed licence PDF bytes invalidate matching scope metadata');
} finally {
    file_put_contents($document, $original);
}
$syntheticBid = $service->placeBid($owner, $newLot, '200');
$exec($pendingScope, [$scope['scope_id']]);
$service->withdrawBid($owner, $syntheticBid);
verify((new RecyclerBid($db))->findOwnedBid($syntheticBid, $owner)['bid_status'] === 'WITHDRAWN', 'Missing scope does not block withdrawal');
$exec($restoreScope, $scopeReview);
$exec("INSERT INTO recycler_licenses (recycler_user_id, license_number, expiry_date, license_status,
    reviewed_by_admin_user_id, reviewed_at) VALUES (?, ?, CURRENT_DATE + INTERVAL 2 YEAR, 'VALID', ?, CURRENT_TIMESTAMP)",
    [$owner, $f['tag'] . '-historical', $f['users']['admin']]);
$exec('UPDATE authorized_recyclers SET current_license_id = NULL WHERE user_id = ?', [$owner]);
verify(!$lots->isEligible($newLot, $owner), 'Valid historical licence cannot replace a missing current pointer');
$reject(fn () => $service->placeBid($owner, $newLot, '200'), 'Missing current pointer bypassed at creation');
$exec('UPDATE authorized_recyclers SET current_license_id = ? WHERE user_id = ?', [$current['license_id'], $owner]);
$exec('UPDATE recycler_licenses SET reviewed_at = NULL WHERE license_id = ?', [$current['license_id']]);
verify(!$lots->isEligible($newLot, $owner), 'Selected licence without recorded review cannot authorize bidding');
$exec('UPDATE recycler_licenses SET reviewed_at = ?, expiry_date = CURRENT_DATE - INTERVAL 1 DAY WHERE license_id = ?',
    [$current['reviewed_at'], $current['license_id']]);
$reject(fn () => $service->updateBid($owner, $bid, '300'), 'Expired current licence bypassed on revision');
verify(!(bool) array_column($officerLots->details($lot, $officer)['bids'], 'eligible', 'bid_id')[$bid],
    'Officer candidates must use the selected current licence');
$exec('UPDATE recycler_licenses SET expiry_date = ? WHERE license_id = ?', [$current['license_expiry'], $current['license_id']]);
verify($lots->isEligible($newLot, $owner), 'Reviewed current licence restores eligibility');
$exec('UPDATE recycler_capabilities SET can_handle_high_risk = 0 WHERE recycler_user_id = ?', [$owner]);
$exec("UPDATE collection_record_items SET actual_risk_level = 'LOW' WHERE request_item_id = ?", [$f['requestItem']]);
verify($lots->isEligible($lot, $owner), 'Matching LOW snapshots should permit bidding');
$service->updateBid($owner, $bid, '300');
$exec("UPDATE request_items SET applied_risk_level = 'HIGH' WHERE request_item_id = ?", [$f['requestItem']]);
verify(!$lots->isEligible($lot, $owner), 'Observed LOW must preserve request HIGH floor');
$exec("UPDATE request_items SET applied_risk_level = 'LOW' WHERE request_item_id = ?", [$f['requestItem']]);
addRecyclerLotSource($db, $lot, $lot, 'LOW', 'HIGH');
verify(!$lots->isEligible($lot, $owner), 'One HIGH source must govern a mixed-risk lot');
$exec("UPDATE schedule_collections sc JOIN collection_records cr USING (schedule_collection_id)
    JOIN collection_record_items ci USING (collection_record_id)
    SET sc.verification_status = 'PENDING', sc.verified_by_officer_user_id = NULL, sc.verified_at = NULL
    WHERE ci.request_item_id = ?", [$f['requestItem']]);
verify(!$lots->isEligible($lot, $f['users']['competitor']), 'An unverified source must deny even a HIGH-capable Recycler');
$exec("UPDATE schedule_collections sc JOIN collection_records cr USING (schedule_collection_id)
    JOIN collection_record_items ci USING (collection_record_id)
    SET sc.verification_status = 'VERIFIED', sc.verified_by_officer_user_id = ?, sc.verified_at = CURRENT_TIMESTAMP
    WHERE ci.request_item_id = ?", [$officer, $f['requestItem']]);
$exec("UPDATE e_lots SET bidding_close_at = CURRENT_TIMESTAMP WHERE e_lot_id = ?", [$lot]);
$award = ['note' => '', 'action' => 'award', 'bid_id' => (string) $bid];
$reject(fn () => $officerLots->act($lot, $officer, $award), 'Officer awarded an ineligible bid');
$exec('UPDATE recycler_capabilities SET can_handle_high_risk = 1 WHERE recycler_user_id = ?', [$owner]);
$exec('UPDATE recycler_licenses SET expiry_date = CURRENT_DATE - INTERVAL 1 DAY WHERE license_id = ?', [$current['license_id']]);
$reject(fn () => $officerLots->act($lot, $officer, $award), 'Officer awarded a bid after the selected licence expired');
$exec('UPDATE recycler_licenses SET expiry_date = ? WHERE license_id = ?', [$current['license_expiry'], $current['license_id']]);
$exec($pendingScope, [$scope['scope_id']]);
verify(!(bool) array_column($officerLots->details($lot, $officer)['bids'], 'eligible', 'bid_id')[$bid], 'Pending scope excludes Officer award candidate');
$reject(fn () => $officerLots->act($lot, $officer, $award), 'Officer awarded without verified scope');
$exec($restoreScope, $scopeReview);
$model = new RecyclerBid($db);
$db->exec("CREATE TRIGGER test_reject_handover BEFORE INSERT ON handover_records
    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Synthetic handover failure'");
try {
    $officerLots->act($lot, $officer, $award);
    throw new RuntimeException('Award accepted without a handover');
} catch (PDOException $error) {
    verify(str_contains($error->getMessage(), 'Synthetic handover failure'), 'Unexpected award failure');
} finally {
    $db->exec('DROP TRIGGER test_reject_handover');
}
verify($model->findOwnedBid($bid, $owner)['bid_status'] === 'SUBMITTED', 'Handover failure rolled back winner selection');
verify($model->findOwnedBid($f['competitorBid'], $f['users']['competitor'])['bid_status'] === 'SUBMITTED', 'Handover failure rolled back rejection');
verify($db->query('SELECT lot_status FROM e_lots WHERE e_lot_id = ' . (int) $lot)->fetchColumn() === 'OPEN_FOR_BIDDING', 'Handover failure rolled back lot status');
$officerLots->act($lot, $officer, $award);
verify($model->findOwnedBid($bid, $owner)['bid_status'] === 'WINNING', 'Winner committed');
verify($model->findOwnedBid($f['competitorBid'], $f['users']['competitor'])['bid_status'] === 'REJECTED', 'Other bid rejected');
verify($model->handoverForOwnedWinningBid($bid, $owner)['handover_status'] === 'PENDING', 'Pending handover committed with award');
$reject(fn () => $officerLots->act($lot, $officer, $award), 'Duplicate award accepted');
$exec("UPDATE recycler_licenses SET expiry_date = CURRENT_DATE - INTERVAL 1 DAY WHERE license_id = ?", [$current['license_id']]);
verify(count($model->listWinningForRecycler($owner)) === 1, 'Owned award stays visible after losing current eligibility');
verify($model->handoverForOwnedWinningBid($bid, $f['users']['competitor']) === null, 'Another Recycler cannot read handover');
echo "PASS: Recycler/Officer source risk, verified provenance and award integration\n";
