<?php
declare(strict_types=1);
// Isolated concurrency/crash acceptance. Never invokes the live worker or gateway.
require_once dirname(__DIR__) . '/app/autoload.php';
require_once APP_ROOT . '/tests/support/TestDatabase.php';
function check9(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo "PASS: $label\n";
}
function name9(string $name): void {
    if (!preg_match('/^ecolot_test_staff_race_n9_[a-f0-9]{12}$/D', $name)) throw new LogicException('Disposable name required');
}
function connect9(?string $name): PDO {
    if ($name !== null) name9($name);
    $c = require APP_ROOT . '/config/database.php';
    $dsn = sprintf('mysql:host=%s;port=%s;%scharset=utf8mb4', $c['host'], $c['port'], $name === null ? '' : "dbname=$name;");
    $db = new PDO($dsn, (string)$c['username'], (string)$c['password'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false]);
    if ($name !== null && $db->query('SELECT DATABASE()')->fetchColumn() !== $name) throw new LogicException('DB mismatch');
    $db->exec("SET time_zone = '+05:30'");
    $db->exec('SET SESSION innodb_lock_wait_timeout=10');
    return $db;
}
function env9(string $name): void {
    name9($name);
    // Fresh CLI process only: clear ALL staff live/test switches before local test setup.
    foreach (array_keys(getenv()) as $f) {
        if (str_starts_with($f,'ECOLOT_STAFF_') || str_starts_with($f,'ECOLOT_TEST_STAFF_')) putenv($f);
    }
    foreach (['ECOLOT_STAFF_ONBOARDING_STAGE'=>'1','ECOLOT_STAFF_DISPATCH_FAKE_TEST'=>'1','ECOLOT_STAFF_REISSUE_TEST'=>'1','ECOLOT_STAFF_RECONCILIATION_TEST'=>'1','ECOLOT_STAFF_ONBOARDING_DB'=>$name] as $f=>$v) putenv("$f=$v");
}
function row9(PDO $db, string $sql, array $params=[]): array {
    $q=$db->prepare($sql); $q->execute($params); $r=$q->fetch();
    if (!is_array($r)) throw new RuntimeException('Expected fixture row missing');
    return $r;
}
function scalar9(PDO $db,string $sql,array $params=[]): mixed {
    $q=$db->prepare($sql); $q->execute($params); return $q->fetchColumn();
}
function child9(): never {
    try {
        $p=json_decode((string)fgets(STDIN),true,512,JSON_THROW_ON_ERROR);
        $name=(string)$p['db']; env9($name); $db=connect9($name); $key=(string)$p['key'];
        echo "READY\n"; fflush(STDOUT);
        if (trim((string)fgets(STDIN)) !== 'GO') exit(90);
        $calls=0;
        try {
            switch ($p['op']) {
                case 'stage': (new AdminApprovedStaffProvisioningService($db))->stageApprovedWithEncryptedSms((int)$p['request'],1,$key); break;
                case 'dispatch':
                    $r=(new StaffActivationSmsDispatcher($db,$key))->dispatchNext(static function() use (&$calls): string { ++$calls; usleep(350000); return 'accepted'; });
                    if ($r===null) { echo "EMPTY\n"; exit(0); }
                    if ($r['state']!=='ACCEPTED' || $calls!==1) throw new RuntimeException('Unexpected fake outcome');
                    break;
                case 'crash':
                    (new StaffActivationSmsDispatcher($db,$key))->dispatchNext(static function(): never { exit(73); });
                    throw new RuntimeException('Crash callback not reached');
                case 'reissue': (new StaffActivationReissueService($db,$key))->reissue((int)$p['request'],1,'LOST_CODE',(int)$p['dispatch']); break;
                case 'activate': (new StaffFirstLoginActivationService($db))->activateWithAcceptedSms($p['mobile'],$p['code'],$p['password']); break;
                case 'lock':
                    $lock=$name.'_worker';
                    if ((int)scalar9($db,'SELECT GET_LOCK(?,0)',[$lock])!==0) throw new RuntimeException('Lock not held by peer');
                    echo "BUSY\n"; exit(0);
                default: throw new LogicException('Unknown operation');
            }
            echo "OK\n";
        } catch (DomainException $e) { echo "DENIED\n"; }
        exit(0);
    } catch (Throwable $e) {
        // Never echo exception messages, fixture credentials, provider bodies or keys.
        fwrite(STDERR,'Child error: '.get_class($e)."\n"); exit(91);
    }
}
function parallel9(array $payloads): array {
    $children=[]; $result=[];
    try {
        foreach ($payloads as $payload) {
            $proc=proc_open([PHP_BINARY,__FILE__,'--child'], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,APP_ROOT);
            if (!is_resource($proc)) throw new RuntimeException('Child process failed to launch');
            $children[]=['proc'=>$proc,'pipes'=>$pipes];
            stream_set_timeout($pipes[1],25); stream_set_timeout($pipes[2],25);
            fwrite($pipes[0],json_encode($payload,JSON_THROW_ON_ERROR)."\n"); fflush($pipes[0]);
        }
        foreach ($children as $child) if (trim((string)fgets($child['pipes'][1]))!=='READY') throw new RuntimeException('Child did not reach start barrier');
        foreach ($children as $child) { fwrite($child['pipes'][0],"GO\n"); fflush($child['pipes'][0]); }
        foreach ($children as $i=>$child) {
            $p=$child['pipes']; $line=fgets($p[1]);
            if (stream_get_meta_data($p[1])['timed_out']) throw new RuntimeException('Child timed out');
            $line=trim((string)$line);
            // Read bounded output and close before collecting exit code.
            $err=stream_get_contents($p[2],1024);
            if (stream_get_meta_data($p[2])['timed_out']) throw new RuntimeException('Child stderr timeout');
            foreach ($p as $pipe) fclose($pipe);
            $exit=proc_close($child['proc']); unset($children[$i]);
            if ($exit===73 && $line==='') $result[]='CRASH';
            elseif ($exit===0 && in_array($line,['OK','DENIED','EMPTY','BUSY'],true)) $result[]=$line;
            else throw new RuntimeException('Unexpected child exit '.$exit.' ('.$err.')');
        }
        return $result;
    } finally {
        foreach ($children as $child) {
            if (is_resource($child['proc'])) proc_terminate($child['proc'],9);
            foreach ($child['pipes'] as $pipe) if (is_resource($pipe)) fclose($pipe);
            if (is_resource($child['proc'])) proc_close($child['proc']);
        }
    }
}
function race9(array $a,array $b,string $label): void {
    $r=parallel9([$a,$b]); sort($r); check9($r===['DENIED','OK'],$label);
}
function code9(PDO $db,int $id,string $key): string {
    $j=row9($db,'SELECT * FROM staff_activation_sms_outbox WHERE dispatch_id=?',[$id]);
    $aad='EcoLotStaffSmsOutboxV1|'.$j['request_id'].'|'.$j['user_id'].'|'.$j['activation_id'];
    $code=openssl_decrypt(base64_decode($j['encrypted_code_b64'],true),'aes-256-gcm',base64_decode($key,true),OPENSSL_RAW_DATA,base64_decode($j['nonce_b64'],true),base64_decode($j['tag_b64'],true),$aad);
    if (!is_string($code) || !hash_equals($j['code_hash_snapshot'],hash('sha256',$code))) throw new RuntimeException('Test fixture decryption failed');
    return $code;
}
if (PHP_SAPI!=='cli') exit(2);
if (($argv[1]??'')==='--child' && $argc===2) child9();
if ($argc!==1 || !function_exists('proc_open') || !in_array('mysql',PDO::getAvailableDrivers(),true)) { fwrite(STDERR,"CLI, proc_open and PDO MySQL required. No test DB created.\n"); exit(2); }
$name='ecolot_test_staff_race_n9_'.bin2hex(random_bytes(6)); $server=null; $db=null; $created=false; $exit=0;
try {
    env9($name); $server=connect9(null); $server->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"); $created=true;
    echo "Created disposable database: $name\n";
    $db=connect9($name); TestDatabase::loadSchema($db);
    check9($db->query('SELECT DATABASE()')->fetchColumn()===$name,'Disposable target retained after schema loader');
    foreach (['database/migrations/20261122_staff_account_requests.sql','docs/staff-release-activation-tokens-phase4n5.sql','docs/staff-release-sms-outbox-phase4n5.sql'] as $file) {
        $sql=file_get_contents(APP_ROOT.'/'.$file); if (!is_string($sql)) throw new RuntimeException('Migration fixture missing'); $db->exec($sql);
    }
    check9((int)scalar9($db,'SELECT COUNT(*) FROM users')===0,'No real accounts copied');
    $db->exec("INSERT INTO users(user_id,full_name,mobile_number,password_hash,role,account_status) VALUES(1,'Fictional Admin','0710001001','unused','ADMIN','ACTIVE')");
    $db->exec('INSERT INTO administrators(user_id) VALUES(1)');
    $requests=[];
    for ($i=1;$i<=3;$i++) {
        $q=$db->prepare("INSERT INTO staff_account_requests(source_response_key,submitted_at,full_name,email,mobile_number,requested_role,organization_name,employee_reference) VALUES(?,CURRENT_TIMESTAMP,?,?,?,'COLLECTOR','Fictional Council',?)");
        $mobile='077000090'.$i; $q->execute([hash('sha256','race-'.$i),'Fictional Collector '.$i,'race'.$i.'@example.test',$mobile,'RACE-'.$i]);
        $id=(int)$db->lastInsertId(); $requests[]=$id;
        (new AdminStaffRequestReviewService($db))->review($id,1,'APPROVE','Fictional concurrency fixture only',true);
    }
    [$a,$b,$c]=$requests; $key=base64_encode(random_bytes(32)); $base=['db'=>$name,'key'=>$key];
    $stage=$base+['op'=>'stage','request'=>$a]; race9($stage,$stage,'Two independent concurrent provisioning attempts: one succeeds, one denied');
    check9((int)scalar9($db,'SELECT COUNT(*) FROM users')===2 && (int)scalar9($db,'SELECT COUNT(*) FROM staff_activation_tokens WHERE request_id=?',[$a])===1 && (int)scalar9($db,'SELECT COUNT(*) FROM staff_activation_sms_outbox WHERE request_id=?',[$a])===1,'Exactly one user/token/outbox after race');
    check9((int)scalar9($db,"SELECT COUNT(*) FROM audit_logs WHERE action_type='STAFF_REQUEST_PROVISIONED' AND entity_id=?",[$a])===1,'Exactly one provisioning audit');
    $dispatch=$base+['op'=>'dispatch']; $r=parallel9([$dispatch,$dispatch]); sort($r); check9($r===['EMPTY','OK'],'Two fake dispatchers compete: exactly one submits, other sees no job');
    $j=row9($db,'SELECT dispatch_id,state,attempt_count FROM staff_activation_sms_outbox WHERE request_id=?',[$a]);
    check9($j['state']==='ACCEPTED' && (int)$j['attempt_count']===1,'One durable provider attempt');
    $id=(int)$j['dispatch_id']; $oldCode=code9($db,$id,$key);
    $db->prepare('UPDATE staff_activation_sms_outbox SET finished_at=DATE_SUB(CURRENT_TIMESTAMP,INTERVAL 16 MINUTE) WHERE dispatch_id=?')->execute([$id]);
    $reissue=$base+['op'=>'reissue','request'=>$a,'dispatch'=>$id]; race9($reissue,$reissue,'Concurrent replacements from the same form: one succeeds');
    check9((int)scalar9($db,'SELECT COUNT(*) FROM staff_activation_sms_outbox WHERE request_id=?',[$a])===2,'One replacement row only');
    $replacement=(int)scalar9($db,'SELECT MAX(dispatch_id) FROM staff_activation_sms_outbox WHERE request_id=?',[$a]);
    $code=code9($db,$replacement,$key); check9($code!==$oldCode,'Token rotated'); unset($oldCode);
    check9(parallel9([$dispatch])===['OK'],'Replacement accepted by fake provider');
    $activate=$base+['op'=>'activate','mobile'=>'0770000901','code'=>$code,'password'=>'Fixture-Only-Password-9!'];
    race9($activate,$activate,'Concurrent activation: exactly one successful redemption'); unset($activate,$code);
    $account=row9($db,'SELECT u.account_status,u.password_hash,t.consumed_at FROM staff_activation_tokens t JOIN users u ON u.user_id=t.user_id WHERE t.request_id=?',[$a]);
    check9($account['account_status']==='ACTIVE' && $account['consumed_at']!==null && password_verify('Fixture-Only-Password-9!',$account['password_hash']),'Account active, password hashed and token consumed');
    check9((int)scalar9($db,"SELECT COUNT(*) FROM audit_logs WHERE action_type='STAFF_ACCOUNT_ACTIVATED' AND actor_user_id=(SELECT created_user_id FROM staff_account_requests WHERE request_id=?)",[$a])===1,'One activation audit');
    // One pending job is intentionally stranded after durable claim, before fake outcome return.
    $stager=new AdminApprovedStaffProvisioningService($db); $stager->stageApprovedWithEncryptedSms($b,1,$key);
    check9(parallel9([$base+['op'=>'crash']])===['CRASH'],'Worker process exits inside fake transport after durable claim');
    $crash=row9($db,'SELECT dispatch_id,state,attempt_count,finished_at FROM staff_activation_sms_outbox WHERE request_id=?',[$b]);
    check9($crash['state']==='SENDING' && (int)$crash['attempt_count']===1 && $crash['finished_at']===null,'Crashed job parked SENDING');
    check9(parallel9([$dispatch])===['EMPTY'],'Stranded job never automatically retried');
    $r=parallel9([$base+['op'=>'reissue','request'=>$b,'dispatch'=>(int)$crash['dispatch_id']]]); check9($r===['DENIED'],'Stranded job cannot be replaced');
    try { (new StaffActivationSmsReconciliationService($db))->reconcile($b,(int)$crash['dispatch_id'],1,'REJECTED','TEST-CRASH-9'); throw new RuntimeException('SENDING reconciliation allowed'); }
    catch (DomainException $e) { check9(true,'SENDING cannot be reconciled by existing API'); }
    $stager->stageApprovedWithEncryptedSms($c,1,$key); check9(parallel9([$dispatch])===['OK'],'Later unrelated pending job can progress without resending stranded job');
    check9(scalar9($db,'SELECT state FROM staff_activation_sms_outbox WHERE dispatch_id=?',[(int)$crash['dispatch_id']])==='SENDING','Stranded state unchanged');
    $lock=$name.'_worker'; check9((int)scalar9($db,'SELECT GET_LOCK(?,0)',[$lock])===1,'Disposable advisory lock acquired');
    try { check9(parallel9([$base+['op'=>'lock']])===['BUSY'],'Independent DB session cannot acquire held worker lock'); }
    finally { scalar9($db,'SELECT RELEASE_LOCK(?)',[$lock]); }
    $park=new StaffSmsCrashRecoveryService($db); $crashId=(int)$crash['dispatch_id'];
    try { $park->park($b,$crashId,1,'TEST-CRASH-9',true); throw new RuntimeException('Default enabled'); } catch (DomainException $e) { check9(true,'Crash recovery default OFF'); }
    putenv('ECOLOT_STAFF_CRASH_RECOVERY_TEST=1');
    try { $park->park($b,$crashId,1,'TEST-CRASH-9',false); throw new RuntimeException('Missing attestation accepted'); } catch (DomainException $e) { check9(true,'Worker stop attestation required'); }
    $peer=connect9($name); check9((int)scalar9($peer,'SELECT GET_LOCK(?,0)',[$lock])===1,'Peer owns worker lock');
    try { try { $park->park($b,$crashId,1,'TEST-CRASH-9',true); throw new RuntimeException('Busy lock accepted'); } catch (DomainException $e) { check9(true,'Maintenance denied while peer holds lock'); } }
    finally { scalar9($peer,'SELECT RELEASE_LOCK(?)',[$lock]); $peer=null; }
    try { $park->park($b,$crashId,999,'TEST-CRASH-9',true); throw new RuntimeException('Unknown admin accepted'); } catch (DomainException $e) { check9(true,'Unknown Admin denied'); }
    try { $park->park($b,$crashId+1,1,'TEST-CRASH-9',true); throw new RuntimeException('Stale dispatch accepted'); } catch (DomainException $e) { check9(true,'Stale dispatch denied'); }
    $db->exec("CREATE TRIGGER fail_crash_audit BEFORE INSERT ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic audit failure'");
    try { try { $park->park($b,$crashId,1,'TEST-CRASH-9',true); throw new RuntimeException('Audit failure accepted'); } catch (PDOException $e) { check9(true,'Injected audit failure denied'); } }
    finally { $db->exec('DROP TRIGGER fail_crash_audit'); }
    check9(scalar9($db,'SELECT state FROM staff_activation_sms_outbox WHERE dispatch_id=?',[$crashId])==='SENDING' && scalar9($db,'SELECT sms_delivery_status FROM staff_account_requests WHERE request_id=?',[$b])==='NOT_QUEUED','Audit failure rolls back both states');
    $park->park($b,$crashId,1,'TEST-CRASH-9',true);
    check9(scalar9($db,'SELECT state FROM staff_activation_sms_outbox WHERE dispatch_id=?',[$crashId])==='UNKNOWN' && scalar9($db,'SELECT sms_delivery_status FROM staff_account_requests WHERE request_id=?',[$b])==='QUEUED','Abandoned attempt parked UNKNOWN atomically');
    check9((int)scalar9($db,"SELECT COUNT(*) FROM audit_logs WHERE action_type='STAFF_SMS_OUTBOX_CRASH_PARKED' AND entity_id=?",[$b])===1,'One incident audit');
    try { $park->park($b,$crashId,1,'TEST-CRASH-9',true); throw new RuntimeException('Repeated parking accepted'); } catch (DomainException $e) { check9(true,'Repeated parking denied'); }
    check9(parallel9([$dispatch])===['EMPTY'],'Parked job never retried');
    (new StaffActivationSmsReconciliationService($db))->reconcile($b,$crashId,1,'REJECTED','TEST-CRASH-9');
    check9(scalar9($db,'SELECT state FROM staff_activation_sms_outbox WHERE dispatch_id=?',[$crashId])==='REJECTED','Separate synthetic provider reconciliation resolves parked job');
    putenv('ECOLOT_STAFF_CRASH_RECOVERY_TEST');
    echo "ALL PHASE 4N9 ISOLATED CONCURRENCY AND CRASH-CONTAINMENT TESTS PASSED.\nNO PRODUCTION DB OR REAL SMS USED.\n";
} catch (Throwable $e) { fwrite(STDERR,'Phase 4N9 failed: '.get_class($e).': '.$e->getMessage()."\n"); $exit=1; }
finally {
    $db=null;
    if ($created && $server instanceof PDO) {
        try { name9($name); $server->exec("DROP DATABASE `$name`"); echo "Cleaned up disposable database: $name\n"; }
        catch (Throwable $e) { fwrite(STDERR,"Cleanup failed for disposable database: $name\n"); $exit=1; }
    }
}
exit($exit);
