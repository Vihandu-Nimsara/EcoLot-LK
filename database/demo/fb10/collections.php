<?php
declare(strict_types=1);

// Age in days, title, catalogue entry, count, kg, outcome and offers in LKR.
// Use the MySQL session clock to execute each transition within its actual window.
$routes=[
 [54,'Print room clear-out','Printers / Scanners',9,74.25,'COMPLETED',18500,16400],
 [34,'Community hall display panels','LCD TVs / Monitors',6,48.30,'COMPLETED',13200,14500],
 [23,'Training centre switches','Network equipment',16,23.60,'COMPLETED',27100,24000],
 [14,'Home audio collection','Bluetooth speakers / Earbuds',18,6.75,'SCHEDULED',8900,8100],
 [10,'School media equipment','Projectors / Speakers',8,26.40,'PENDING',21400,17900],
 [9,'Library printing equipment','Printers / Scanners',5,34.80,'CLOSED',8700,9200],
 [8,'Apartment fan collection','Fans / Hair dryers',11,19.25,'OPEN',0,4300],
 [7,'Branch network upgrade','Network equipment',24,38.20,'OPEN',32500,29100],
 [6,'Retail counter equipment','Barcode readers / POS machines',12,21.50,'WITHDRAW',13700,0],
 [5,'Damaged household computers','Computer hardware',7,42.35,'OPEN',0,12100],
 [4,'Workshop motor drives','Inverters / VFDs',6,56.70,'OPEN',0,0],
 [3,'Residential audio equipment','Radios, DVD players',10,18.75,'OPEN',0,0],
 [2,'School computer lab','Computer hardware',15,86.50,'REVIEW',0,0],
 [1,'Neighbourhood LED collection','LED lamps',40,5.20,'COLLECTION',0,0],
];
$lots=new ELot($db);
$officerLots=new OfficerELot($db);
$bids=new RecyclerBidService($db);
$months=[];
foreach ($routes as $i=>[$age,$title,$item,$qty,$kg,$outcome,$first,$second]) {
    $day=$today-$age*86400;
    $area=$i%6;
    $month=date('Y-m-01',$day);
    at($day-8*86400);
    $campaign=$months[$month]??=add('monthly_campaigns',['created_by_officer_user_id'=>2,
        'campaign_name'=>'Colombo circular collection — '.date('F Y',$day),'campaign_month'=>$month]);
    $schedule=add('area_collection_schedules',['campaign_id'=>$campaign,'postal_area_id'=>array_values($areas)[$area],
        'created_by_officer_user_id'=>2,'collection_date'=>date('Y-m-d',$day),
        'request_cutoff_at'=>date('Y-m-d H:i:s',$day-21600),'request_capacity'=>18,'schedule_status'=>'OPEN']);
    at($day-4*86400);
    $high=$age===5;
    $condition=$high?'DAMAGED':'WORKING';
    $risk=$high?'HIGH':($age===4?'MEDIUM':'LOW');
    $category=(int)sql('SELECT category_id FROM e_waste_items WHERE waste_item_id=?',[$items[$item]])->fetchColumn();
    $request=add('e_waste_requests',['public_user_id'=>10+$area,'schedule_id'=>$schedule,'pickup_address'=>$addresses[$area],
        'request_status'=>$high?'PENDING_REVIEW':'APPROVED','risk_review_status'=>$high?'PENDING':'NOT_REQUIRED']);
    $ri=add('request_items',['request_id'=>$request,'waste_item_id'=>$items[$item],'quantity'=>$qty,
        'estimated_weight_kg'=>ceil($kg),'item_condition'=>$condition,'applied_risk_level'=>$risk]);
    at($day-2*86400);
    if ($high) sql("UPDATE e_waste_requests SET request_status='APPROVED',risk_review_status='APPROVED',
        reviewed_at=NOW(),reviewed_by_officer_user_id=2,review_note='Separate pickup confirmed with the collection supervisor.' WHERE request_id=?",[$request]);
    at($day-14400);
    add('schedule_assignments',['schedule_id'=>$schedule,'collector_user_id'=>3,'vehicle_id'=>$vehicle,'assigned_by_officer_user_id'=>2]);
    sql("UPDATE area_collection_schedules SET schedule_status='COLLECTION_SUBMITTED' WHERE schedule_id=?",[$schedule]);
    at($day+14*3600);
    $batch=add('schedule_collections',['schedule_id'=>$schedule,'submitted_by_collector_user_id'=>3]);
    $record=add('collection_records',['schedule_collection_id'=>$batch,'request_id'=>$request,'pickup_result'=>'COLLECTED',
        'pickup_attempted_at'=>date('Y-m-d 10:30:00',$day),'collector_note'=>"Count and weight checked at pickup. $title."]);
    $line=add('collection_record_items',['collection_record_id'=>$record,'request_item_id'=>$ri,'actual_quantity'=>$qty,
        'actual_weight_kg'=>$kg,'actual_condition'=>$condition,'item_result'=>'COLLECTED','actual_risk_level'=>$risk]);
    if ($outcome==='COLLECTION') continue;
    at($day+15*3600);
    actor(2,'MUNICIPAL_OFFICER');
    (new ScheduleCollection($db))->decide($batch,2,'VERIFIED','Manifest reconciled with recorded quantities and weights.');
    // The collection model timestamps its decision with PHP wall time.
    sql('UPDATE schedule_collections SET verified_at=NOW() WHERE schedule_collection_id=?',[$batch]);
    at($day+16*3600);
    actor(3,'COLLECTOR');
    $lot=$lots->createCollectorLot(3,$title,$category,[$line]);
    $lots->submitCollectorLot($lot,3);
    if ($outcome==='REVIEW') continue;
    $open=$day+18*3600;
    $close=in_array($outcome,['OPEN','WITHDRAW'])?$today+(23-$age)*86400+17*3600:$open+($outcome==='CLOSED'?7:3)*86400;
    at($open-1800);
    actor(2,'MUNICIPAL_OFFICER');
    $officerLots->act($lot,2,['action'=>'approve','note'=>'Verified source and single-category manifest.',
        'open'=>date('Y-m-d\TH:i:s',$open),'close'=>date('Y-m-d\TH:i:s',$close)]);
    $offers=[];
    foreach ([20=>$first,21=>$second] as $owner=>$amount) {
        if (!$amount) continue;
        at($open+($owner-19)*3600);
        actor($owner);
        $offers[$owner]=$bids->placeBid($owner,$lot,(string)$amount);
    }
    if ($outcome==='WITHDRAW') {
        at($open+14400);
        actor(20);
        $bids->withdrawBid(20,$offers[20]);
    }
    if (in_array($outcome,['OPEN','WITHDRAW','CLOSED'])) continue;
    at($close+3600);
    actor(2,'MUNICIPAL_OFFICER');
    $winner=$offers[$first>$second?20:21];
    $officerLots->act($lot,2,['action'=>'award','bid_id'=>$winner,'note'=>'Highest eligible offer after close.']);
    if ($outcome==='PENDING') continue;
    $handover=sql('SELECT * FROM handover_records WHERE winning_bid_id=?',[$winner])->fetch();
    $transfer=$outcome==='SCHEDULED'?$today+5*86400+36000:$close+2*86400-18000;
    at($outcome==='SCHEDULED'?$close+7200:$transfer+900);
    $officerLots->act($lot,2,['action'=>'handover','expected_handover'=>OfficerELot::handoverVersion($handover),
        'handover_status'=>$outcome,'date'=>date('Y-m-d\TH:i:s',$transfer),
        'note'=>$outcome==='SCHEDULED'?'Loading bay appointment confirmed.':'Signed receipt and weight reconciled.']);
}
at(0);
sql("UPDATE monthly_campaigns SET campaign_status='CLOSED' WHERE campaign_month<DATE_FORMAT(CURRENT_DATE,'%Y-%m-01') AND campaign_id NOT IN (SELECT campaign_id FROM area_collection_schedules WHERE schedule_status<>'COMPLETED')");
