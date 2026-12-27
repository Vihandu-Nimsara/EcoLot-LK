<?php
declare(strict_types=1);

// Build a one-page document with byte offsets as in recycler-bids-fixture.php.
function evidence(string $company,string $number,string $expiry,array $coverage): string {
    $lines=['SYNTHETIC DEMONSTRATION ONLY','Not a regulatory licence. No legal validity.',
        $company, "Training reference $number", "Expiry scenario $expiry", 'Activity: RECYCLING'];
    foreach ($coverage as $cat=>$high) {
        $name=sql('SELECT category_name FROM waste_categories WHERE category_id=?',[$cat])->fetchColumn();
        $lines[]=$name.($high?' - includes high risk':' - standard only');
    }
    $lines[]='Only the listed categories and activity are in scope.';
    $pageContent="BT /F1 14 Tf 42 765 Td 28 TL\n";
    foreach($lines as $line) $pageContent.='('.strtr($line,['('=>'\\(',')'=>'\\)']).") Tj T*\n";
    $pageContent.="ET\n";
    $objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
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
    return $document;
}

$lic=new RecyclerLicenseReviewService($db);
$cap=new RecyclerCapabilityReviewService($db);
$act=new RecyclerAuthorizedActivityReviewService($db);
$final=new RecyclerApprovalService($db);
// Contact, business, town, operating capabilities, documented risk coverage, review state.
$companies=[
 20=>['Yasara Wickrama','Kelani Circuit Recovery','Peliyagoda',[2=>0,5=>0,1=>0],[2=>1,5=>0,1=>0,3=>0],'verified'],
 21=>['Tharindu Dias','Lihini Materials','Moratuwa',[2=>1,5=>1,3=>0],[2=>1,5=>1,3=>0],'verified'],
 22=>['Asha Nadarajah','Mora Component Works','Ratmalana',[5=>0],[5=>0],'expired'],
 23=>['Ruwan Fernando','Kotte Resource Loop','Kotte',[2=>0],[2=>0],'pending'],
 24=>['Nirosha Perera','Biyagama Reclaim','Biyagama',[3=>0],[3=>0],'review'],
 25=>['Imran Hameed','Serendib Parts Exchange','Kolonnawa',[5=>0],[2=>0],'rejected'],
 27=>['Madhavi Abeysekera','Siyane Recovery','Gampaha',[2=>0],[2=>0],'verified'],
 26=>['Shehani Liyanage','Diyawanna Reuse','Nawala',[2=>0,5=>0],[2=>0,5=>0],'verified'],
];
foreach ($companies as $owner=>[$person,$company,$town,$operations,$coverage,$state]) {
    at($today-(in_array($state,['verified','expired'])?110:3)*86400);
    account($owner,$person,'RECYCLER');
    add('authorized_recyclers',['user_id'=>$owner,'company_name'=>$company,
        'business_address'=>($owner+10)." River Park Road, $town",'district'=>in_array($owner,[20,24,27])?'Gampaha':'Colombo']);
    $number="FB10-SWML-$owner";
    $expiry=date('Y-m-d',strtotime($state==='expired'?'-10 days':'+240 days'));
    $relative='uploads/recycler-licenses/'.bin2hex(random_bytes(24)).'.pdf';
    $path=APP_ROOT.'/storage/'.$relative;
    file_put_contents($path,evidence($company,$number,$expiry,$coverage));
    ensure((new RecyclerLicenseDocumentValidator())->validatedPath($relative)!==null,'Invalid PDF');
    $license=add('recycler_licenses',['recycler_user_id'=>$owner,'license_number'=>$number,'expiry_date'=>$expiry,'document_path'=>$relative]);
    $activity=add('recycler_authorized_activities',['recycler_user_id'=>$owner,'activity_type'=>'RECYCLING']);
    foreach ($operations as $category=>$high) add('recycler_capabilities',['recycler_user_id'=>$owner,'category_id'=>$category,'can_handle_high_risk'=>$high]);
    if ($state==='pending') continue;
    if ($state==='rejected') {
        $reason='Submitted schedule covers domestic material only. Office equipment was requested.';
        $lic->review($owner,1,$license,'REJECT',$reason);
        $final->review($owner,1,'REJECT',$reason);
        continue;
    }
    $lic->review($owner,1,$license,'APPROVE');
    foreach ($operations as $category=>$high) {
        $lic->proposeScope($owner,1,['license_id'=>(string)$license,'document_sha256'=>hash_file('sha256',$path),
            'category_id'=>(string)$category,'activity_type'=>'RECYCLING','covers_high_risk'=>(string)$coverage[$category],
            'authorization_basis'=>'SWML','waste_description'=>'Listed electronic equipment for material recovery',
            'evidence_reference'=>"Training schedule $number, page 1",'licence_conditions'=>'Only listed categories and risk levels']);
        $scope=(int)sql('SELECT MAX(scope_id) FROM recycler_license_scopes WHERE license_id=?',[$license])->fetchColumn();
        if ($state==='review') continue;
        $lic->reviewScope($owner,$scope,1,'VERIFIED','Matched against the synthetic schedule on page one.',true);
        $cap->review($owner,$category,1,'APPROVE','Documented category and risk level confirmed.');
    }
    if ($state==='review') continue;
    $act->review($owner,$activity,1,'APPROVE','Recycling listed on the submitted schedule.');
    $final->review($owner,1,'APPROVE');
    if ($state==='expired') {
        at($today-9*86400);
        sql("UPDATE recycler_licenses SET license_status='EXPIRED' WHERE license_id=?",[$license]);
    }
}
$changes=new RecyclerCapabilityChangeService($db);
foreach ([
    [26,5,'DEACTIVATE','','Office processing line closed for maintenance.','APPROVE'],
    [26,3,'ADD','0','Expand into industrial component recovery.','REJECT'],
    [20,3,'ADD','0','Open the newly documented inverter recovery line.',null],
    [20,2,'UPDATE','1','Extend domestic processing to high-risk equipment.',null],
    [20,1,'DEACTIVATE','','Vehicle electronics line is closing this quarter.',null],
] as $i=>[$owner,$category,$type,$risk,$reason,$decision]) {
    at($today-(5-$i)*86400);
    actor($owner);
    $change=$changes->submit($owner,['category_id'=>(string)$category,'request_type'=>$type,
        'requested_can_handle_high_risk'=>$risk,'request_reason'=>$reason]);
    if ($decision) {
        actor(1,'ADMIN');
        $changes->review($owner,1,$change,$decision,$decision==='APPROVE'?'No outstanding office obligations.':'Industrial equipment is outside the documented scope.');
    }
}
foreach ([22,27] as $owner) {
    actor($owner);
    at($today-86400);
    $tmp=tempnam(sys_get_temp_dir(),'fb10');
    $expiry=date('Y-m-d',strtotime('+1 year'));
    file_put_contents($tmp,evidence($companies[$owner][1],"FB10-SWML-{$owner}R",$expiry,[5=>0]));
    try {
        // The same CLI-only upload adapter as the existing renewal regression suite.
        $renewal=new RecyclerLicenseRenewalService($db,static fn(string $p):bool=>$p===$tmp && is_file($p));
        $update=$renewal->submit($owner,['license_number'=>"FB10-SWML-{$owner}R",'expiry_date'=>$expiry,'explanation'=>'Annual renewal for the existing processing facility.'],
            ['name'=>'renewal.pdf','tmp_name'=>$tmp,'error'=>UPLOAD_ERR_OK,'size'=>filesize($tmp)]);
    } finally { unlink($tmp); }
    if ($owner===27) {
        actor(1,'ADMIN');
        $renewal->review(27,1,$update,'APPROVE','New document accepted. Scope requires a separate review.');
    }
}
