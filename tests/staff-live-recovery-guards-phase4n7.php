<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/autoload.php';
ob_start();
function chkN7(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: '.$label);
    echo 'PASS: '.$label.PHP_EOL;
}
function denyN7(callable $fn,string $label): void {
    try { $fn(); } catch (DomainException $e) { chkN7(true,$label); return; }
    throw new RuntimeException('FAIL: '.$label);
}
final class NoDbN7 extends PDO {
    public function __construct() {}
    public function query(string $query, ?int $fetchMode=null, mixed ...$args): PDOStatement|false {
        throw new LogicException('Unexpected DB access');
    }
}
final class N7Statement extends PDOStatement {
    public function __construct(private mixed $value) {}
    public function fetchColumn(int $column=0): mixed { return $this->value; }
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args): array { return $this->value; }
}
final class N7Schema extends PDO {
    public function __construct(private string $name,private array $engines) {}
    public function query(string $query, ?int $fetchMode=null,mixed ...$args): PDOStatement|false {
        if ($query==='SELECT DATABASE()') return new N7Statement($this->name);
        if (str_contains($query,'information_schema.TABLES')) return new N7Statement($this->engines);
        throw new LogicException('Unexpected DB query');
    }
}
function renderN7(bool $live, bool $eligible): string {
    $basePath='/EcoLot-LK/public'; $requestId=42; $notice=null;
    $activationData=['live'=>$live,'account'=>['user_id'=>7,'account_status'=>'PENDING',
        'expires_at'=>'2026-11-24 12:00:00','consumed_at'=>null,'attempt_count'=>0],
        'jobs'=>[['dispatch_id'=>9,'state'=>'ACCEPTED','created_at'=>'2026-11-23 12:00:00','finished_at'=>'2026-11-23 12:00:01']],
        'reasons'=>$eligible?['LOST_CODE'=>'Lost code']:[]];
    ob_start(); require APP_ROOT.'/app/Views/admin/staff-activation-management.php'; return (string)ob_get_clean();
}
$keys=array_unique(array_merge(StaffLiveRecoveryGuard::REQUIRED, StaffLiveProvisioningGuard::FORBIDDEN,
    ['DB_DATABASE','ECOLOT_STAFF_ONBOARDING_DB','ECOLOT_STAFF_SMS_OUTBOX_KEY_B64','ECOLOT_STAFF_ADMIN_PROVISION_LIVE','ECOLOT_STAFF_ONBOARDING_STAGE']));
$old=[]; $https=$_SERVER['HTTPS']??null;
foreach ($keys as $f) { $old[$f]=getenv($f); putenv($f); }
try {
    denyN7(fn()=>StaffLiveRecoveryGuard::requireEnvironment(),'Default OFF');
    $_SERVER['HTTPS']='on';
    putenv('DB_DATABASE=ecolot_lk'); putenv('ECOLOT_STAFF_ONBOARDING_DB=ecolot_lk');
    $key=base64_encode(random_bytes(32)); putenv('ECOLOT_STAFF_SMS_OUTBOX_KEY_B64='.$key);
    foreach (StaffLiveRecoveryGuard::REQUIRED as $f) putenv($f.'=1');
    chkN7(StaffLiveRecoveryGuard::requireEnvironment()===$key,'Synthetic recovery preflight only; independent of new-account provisioning switch');
    foreach (StaffLiveRecoveryGuard::REQUIRED as $f) {
        putenv($f); denyN7(fn()=>StaffLiveRecoveryGuard::requireEnvironment(),'Missing '.$f.' denied'); putenv($f.'=1');
    }
    foreach (StaffLiveProvisioningGuard::FORBIDDEN as $f) {
        putenv($f.'=1'); denyN7(fn()=>StaffLiveRecoveryGuard::requireEnvironment(),'Mixed '.$f.' denied'); putenv($f);
    }
    $_SERVER['HTTPS']='off'; denyN7(fn()=>StaffLiveRecoveryGuard::requireEnvironment(),'HTTP denied'); $_SERVER['HTTPS']='on';
    putenv('DB_DATABASE=ecolot_test_fake'); denyN7(fn()=>StaffLiveRecoveryGuard::requireEnvironment(),'Wrong configured DB denied'); putenv('DB_DATABASE=ecolot_lk');
    putenv('ECOLOT_STAFF_ONBOARDING_DB=ecolot_lk_backup'); denyN7(fn()=>StaffLiveRecoveryGuard::requireEnvironment(),'Wrong onboarding DB denied'); putenv('ECOLOT_STAFF_ONBOARDING_DB=ecolot_lk');
    foreach ([null,'','TEST-CASE12345','VERIFY-TEST-CASE12345','VERIFY-ABC','VERIFY-<script>','VERIFY-12345678'.str_repeat('A',40)] as $ref) {
        denyN7(fn()=>StaffLiveRecoveryGuard::requireVerification($ref),'Invalid or synthetic identity reference denied');
    }
    StaffLiveRecoveryGuard::requireVerification('VERIFY-CASE123456'); chkN7(true,'Opaque reference syntax accepted; authenticity not verified');
    $engines=array_fill_keys(['users','administrators','audit_logs','staff_account_requests','staff_activation_tokens','staff_activation_sms_outbox','municipal_officers','collectors'],'InnoDB');
    StaffLiveRecoveryGuard::requireDatabase(new N7Schema('ecolot_lk',$engines)); chkN7(true,'Synthetic transactional schema permits preflight only');
    denyN7(fn()=>StaffLiveRecoveryGuard::requireDatabase(new N7Schema('ecolot_test_fake',$engines)),'Selected DB mismatch denied');
    $bad=$engines; unset($bad['staff_activation_sms_outbox']);
    denyN7(fn()=>StaffLiveRecoveryGuard::requireDatabase(new N7Schema('ecolot_lk',$bad)),'Missing outbox denied');
    $bad=$engines; $bad['users']='MyISAM';
    denyN7(fn()=>StaffLiveRecoveryGuard::requireDatabase(new N7Schema('ecolot_lk',$bad)),'Nontransactional account table denied');
    $svc=new StaffActivationReissueService(new NoDbN7(),$key);
    denyN7(fn()=>$svc->reissue(1,1,'LOST_CODE',null,true,'VERIFY-CASE123456'),'Live service requires dispatch reference before DB');
    denyN7(fn()=>$svc->reissue(1,1,'LOST_CODE',1,true,null),'Live service requires identity reference before DB');
    denyN7(fn()=>(new StaffActivationReissueService(new NoDbN7(),base64_encode(random_bytes(32))))->reissue(1,1,'LOST_CODE',1,true,'VERIFY-CASE123456'),'Live service rejects mismatched encryption key before DB');
    denyN7(fn()=>$svc->reissue(1,1,'LOST_CODE',1),'Test service cannot run in live recovery mode');
    Auth::login(['id'=>1,'role'=>'ADMIN']);
    $html=renderN7(true,true);
    chkN7(str_contains($html,'REISSUE_LIVE_CODE') && str_contains($html,'verification_ref') && str_contains($html,'_csrf_token') && !str_contains($html,'REISSUE_TEST_CODE'),'Live UI distinct confirmation, identity case and CSRF');
    $html=renderN7(false,true);
    chkN7(str_contains($html,'REISSUE_TEST_CODE') && !str_contains($html,'REISSUE_LIVE_CODE'),'Existing isolated UI remains separate');
    chkN7(!str_contains(renderN7(true,false),'REISSUE_LIVE_CODE'),'Ineligible invitation has no action');
    $_POST=['_csrf_token'=>Csrf::token(),'confirm_reissue'=>'REISSUE_LIVE_CODE','reason'=>'LOST_CODE','expected_dispatch_id'=>'9'];
    ob_start(); (new AdminStaffActivationController(new NoDbN7()))->submit('42'); $msg=ob_get_clean();
    chkN7(http_response_code()===400 && str_contains($msg,'verification reference'),'Live POST missing identity reference denied before DB');
    $_POST['verification_ref']='VERIFY-CASE123456'; putenv('ECOLOT_STAFF_RECOVERY_LIVE');
    ob_start(); (new AdminStaffActivationController(new NoDbN7()))->submit('42'); $msg=ob_get_clean();
    chkN7(http_response_code()===503 && str_contains($msg,'disabled'),'Live POST disabled before DB');
    $_POST['_csrf_token']='bad';
    ob_start(); (new AdminStaffActivationController(new NoDbN7()))->submit('42'); ob_end_clean();
    chkN7(http_response_code()===403,'Live POST invalid CSRF denied');
    echo "ALL PHASE 4N7 OFFLINE LIVE RECOVERY GUARD TESTS PASSED. NO DATABASE OR SMS USED.\n";
} finally {
    foreach ($old as $f=>$v) putenv($v===false?$f:$f.'='.$v);
    if ($https===null) unset($_SERVER['HTTPS']); else $_SERVER['HTTPS']=$https;
    $_POST=[]; Auth::logout();
}
