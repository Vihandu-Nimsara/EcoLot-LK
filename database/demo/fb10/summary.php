<?php
declare(strict_types=1);

foreach (['users','staff_account_requests','staff_activation_tokens','authorized_recyclers','recycler_license_scopes',
          'recycler_capability_change_requests','recycler_license_update_requests','waste_categories','e_waste_items','risk_rules',
          'monthly_campaigns','area_collection_schedules','schedule_assignments','e_waste_requests','collection_records',
          'schedule_collections','e_lots','recycler_bids','handover_records','audit_logs'] as $table) {
    printf("%-38s %d\n",$table,sql("SELECT COUNT(*) FROM $table")->fetchColumn());
}
foreach (['staff_account_requests'=>'request_status','authorized_recyclers'=>'verification_status',
          'recycler_capability_change_requests'=>'request_status','e_lots'=>'lot_status','recycler_bids'=>'bid_status',
          'handover_records'=>'handover_status'] as $table=>$field) {
    echo "$table ".json_encode(sql("SELECT $field, COUNT(*) FROM $table GROUP BY $field")->fetchAll(PDO::FETCH_KEY_PAIR))."\n";
}
$validator=new RecyclerLicenseDocumentValidator();
foreach (['recycler_licenses','recycler_license_scopes','recycler_license_update_requests'] as $table) {
    foreach(sql("SELECT * FROM $table") as $row) {
        $file=$validator->validatedPath($row['document_path']);
        ensure($file!==null && str_contains(file_get_contents($file),'SYNTHETIC DEMONSTRATION ONLY'),'Invalid training evidence');
        if (isset($row['document_sha256'])) ensure(hash_equals($row['document_sha256'],hash_file('sha256',$file)),'Evidence changed');
    }
}
$range=ReportRange::fromQuery([]);
$admin=new AdminReport($db);
$filters=['category'=>'','area'=>'','campaign'=>'','page'=>1];
echo json_encode($admin->load('collections',$range,$filters)['cards'])."\n";
echo json_encode($admin->load('lots',$range,$filters)['cards'])."\n";
$report=(new RecyclerReport($db))->forOwner(20,$range);
echo json_encode(array_slice($report,0,11))."\n";
$lots=new ELot($db);
foreach ([20,21,22,26,27] as $owner) {
    $eligible=array_column($lots->eligibleForRecycler($owner),'lot_code');
    echo "$owner eligible ".json_encode($eligible)."\n";
}
if (!$marker['installed_at']) {
    ensure($lots->isEligible(7,20) && $lots->isEligible(8,20) && !$lots->isEligible(10,20)
        && $lots->isEligible(10,21) && !$lots->isEligible(7,27),'Check category, high-risk and replacement licence exclusions');
    ensure($report['awardedValue']==='75,900.00' && $report['awardedCount']===4 && $report['handedCount']===2,'Award mismatch');
    ensure(!sql("SELECT COUNT(*) FROM e_lots l WHERE NOT (".ELotSourceRisk::validSql().")")->fetchColumn(),'Invalid lot source');
    ensure(!sql("SELECT COUNT(*) FROM recycler_bids b JOIN e_lots l USING(e_lot_id)
        WHERE b.submitted_at<l.bidding_open_at OR b.submitted_at>=l.bidding_close_at
        OR b.reviewed_at<l.bidding_close_at")->fetchColumn(),'Invalid bidding dates');
}
