<?php
declare(strict_types=1);

// Only the disposable Compose instance may run this CLI fixture.
function ensure(bool $ok, string $why): void {
    if (!$ok) throw new RuntimeException($why);
}
ensure(PHP_SAPI === 'cli' && is_file('/.dockerenv') && __DIR__ === '/var/www/html/database/demo/fb10'
    && getenv('APP_ENV') === 'fb10' && getenv('DB_HOST') === 'db'
    && getenv('DB_DATABASE') === 'ecolot_test_fb10' && getenv('DB_PORT') === '3306', 'Refusing non-demo target');
require dirname(__DIR__, 3).'/app/autoload.php';
date_default_timezone_set('Asia/Colombo');
umask(0077);
Session::start();
$db = Database::connection();
function sql(string $query, array $params=[]): PDOStatement {
    global $db;
    $s=$db->prepare($query);
    $s->execute($params);
    return $s;
}
function add(string $table,array $values): int {
    global $db;
    $fields=implode(',',array_keys($values));
    $marks=implode(',',array_fill(0,count($values),'?'));
    sql("INSERT INTO $table ($fields) VALUES ($marks)",array_values($values));
    return (int)$db->lastInsertId();
}
function actor(int $id, string $role='RECYCLER'): void {
    Session::put('auth_user',['id'=>$id,'role'=>$role,'name'=>'FB10']);
}
function at(int $time): void {
    global $db;
    $db->exec("SET SESSION timestamp=$time");
}
function mobile(int $n): string { return sprintf('94770098%03d',$n); }
function account(int $id,string $name,string $role): void {
    add('users',['user_id'=>$id,'full_name'=>$name,'email'=>"member$id@fb10.example.test",
        'mobile_number'=>mobile($id),'password_hash'=>password_hash('LotDemo!4826',PASSWORD_DEFAULT),
        'role'=>$role,'account_status'=>'ACTIVE','mobile_verified_at'=>sql('SELECT NOW()')->fetchColumn()]);
}
ensure((int)sql("SELECT @@hostname='fb10-db' AND DATABASE()='ecolot_test_fb10' AND @@foreign_key_checks=1")->fetchColumn()===1,'Wrong MySQL server');
ensure((int)sql('SELECT GET_LOCK("fb10-seed",0)')->fetchColumn()===1,'Seed already running');
$marker=sql('SELECT installed_at FROM fb10_install WHERE id=10')->fetch();
ensure((bool)$marker,'Missing demo marker');
$sms=require APP_ROOT.'/config/sms.php';
ensure(!$sms['api_key'] && !$sms['user_id'] && !$sms['endpoint'] && !getenv('NOTIFY_LK_API_KEY')
    && !getenv('ECOLOT_STAFF_DISPATCH_SEND') && !getenv('ECOLOT_STAFF_SMS_SEND'),'SMS must be offline');
$key=getenv('ECOLOT_STAFF_SMS_OUTBOX_KEY_B64');
ensure(strlen(base64_decode($key,true))===32,'Demo key missing');
$cmd=$argv[1]??'';
$dir=APP_ROOT.'/storage/uploads/recycler-licenses';
if ($cmd==='activation') {
    ensure((bool)$marker['installed_at'],'Seed first');
    putenv('ECOLOT_STAFF_DISPATCH_FAKE_TEST=1');
    $sent=(new StaffActivationSmsDispatcher($db,$key))->dispatchNext(
        static function(string $phone,string $code): string {
            echo "Local fake delivery for $phone — $code\n";
            return 'accepted';
        });
    echo ($sent['state']??'No pending dispatch')."\n";
    exit;
}
if ($marker['installed_at']) {
    echo "Existing installation retained from ".$marker['installed_at']."\n";
    require __DIR__.'/summary.php';
    exit;
}
ensure($cmd==='seed','Run seed first');
foreach (['users','staff_account_requests','monthly_campaigns','risk_rules','audit_logs'] as $table) {
    ensure(!sql("SELECT 1 FROM $table LIMIT 1")->fetchColumn(),'Nonempty or interrupted demo. Use a fresh project.');
}
ensure(sql('SELECT COUNT(*) FROM waste_categories')->fetchColumn()==6,'Canonical catalogue missing');
ensure(!is_dir($dir) || count(scandir($dir))===2,'Refusing nonempty storage');
if (!is_dir($dir)) ensure(mkdir($dir,0700,true),'Private directory unavailable');
$today=strtotime('today');
at($today-120*86400);
account(1,'Malini Jayawardena','ADMIN');
add('administrators',['user_id'=>1]);
actor(1,'ADMIN');
foreach ([2=>'Kasun Abeyratne',3=>'Dinesh Silva',4=>'Pavithra Gunaratne',5=>'Shan Perera',6=>'Nimali Fernando'] as $id=>$name) {
    $officer=in_array($id,[2,4]);
    account($id,$name,$officer?'MUNICIPAL_OFFICER':'COLLECTOR');
    add($officer?'municipal_officers':'collectors',['user_id'=>$id]);
}
$areas=sql('SELECT area_name,postal_area_id FROM postal_code_areas ORDER BY postal_area_id')->fetchAll(PDO::FETCH_KEY_PAIR);
$addresses=[];
foreach (['Nadeesha Peiris','Arun Sivalingam','Hiruni De Alwis','Rizwan Faiz','Anjali Dias','Ishara Madushan'] as $i=>$name) {
    account(10+$i,$name,'PUBLIC_USER');
    $addresses[$i]=(12+$i).' Nelum Lane, '.array_keys($areas)[$i];
    add('public_profiles',['user_id'=>10+$i,'postal_area_id'=>array_values($areas)[$i],'address'=>$addresses[$i]]);
}
$vehicle=add('vehicles',['vehicle_number'=>'WP DEMO 8421','vehicle_type'=>'Box truck','availability_status'=>'AVAILABLE']);
$items=sql('SELECT item_name,waste_item_id FROM e_waste_items')->fetchAll(PDO::FETCH_KEY_PAIR);
sql("UPDATE e_waste_items SET item_status='INACTIVE' WHERE item_name='Telephone / Fax / Intercom equipment'");
sql("UPDATE e_waste_items SET default_risk_level='MEDIUM' WHERE item_name='Inverters / VFDs'");
sql("UPDATE e_waste_items SET default_risk_level='HIGH' WHERE item_name='UPS units / UPS batteries'");
$riskService=new AdminRiskRuleService($db);
foreach ($riskService->profiles() as $p) {
    if(!in_array($p['item_name'],['Computer hardware','Network equipment']))continue;
    $riskService->save(1,(int)$p['waste_item_id'],['condition_type'=>'DAMAGED','risk_level'=>'HIGH',
        'action_note'=>'Refer damaged units to the review team before acceptance.',
        'rule_status'=>$p['item_name']==='Computer hardware'?'ACTIVE':'INACTIVE',
        'revision'=>AdminRiskRuleService::revision($p,null)]);
}
require __DIR__.'/recyclers.php';
require __DIR__.'/collections.php';
at(0);
actor(1,'ADMIN');
(new AdminStaffService($db))->deactivate(1,6,'Completed seasonal collection contract',true);
$review=new AdminStaffRequestReviewService($db);
foreach (['Kavindi Wijesena','Naveen Raman','Sajith Rodrigo','Amaya Peris','Mahesh Weerasekara','Farah Iqbal'] as $i=>$name) {
    $fields=['full_name'=>$name,'email'=>"appointment$i@fb10.example.test",'mobile_number'=>mobile(30+$i),
        'requested_role'=>$i%2?'COLLECTOR':'MUNICIPAL_OFFICER','organization_name'=>'Colombo Municipal Council',
        'employee_reference'=>'CMC-FB10-'.(300+$i)];
    [$fields,$errors]=StaffApplicationService::validate($fields);
    ensure(!$errors,'Invalid applicant');
    if ($i%2) {
        add('staff_account_requests',$fields+['source_response_key'=>hash('sha256',"fb10-csv-$i"),'submitted_at'=>date('Y-m-d H:i:s',time()-86400*($i+1))]);
    } else {
        (new StaffApplicationService())->submit($db,$fields,bin2hex(random_bytes(32)));
    }
    $id=(int)sql('SELECT request_id FROM staff_account_requests WHERE email=?',[$fields['email']])->fetchColumn();
    if ($i<2) continue;
    if ($i===2) {
        $review->review($id,1,'REJECT','Appointment reference could not be confirmed with the issuing office.',false);
        continue;
    }
    $review->review($id,1,'APPROVE','Fictional appointment and mobile confirmed through the municipal personnel office.',true);
    if ($i===4) (new AdminApprovedStaffProvisioningService($db))->stageApprovedWithEncryptedSms($id,1,$key);
}
require __DIR__.'/summary.php';
sql('UPDATE fb10_install SET installed_at=NOW() WHERE id=10');
