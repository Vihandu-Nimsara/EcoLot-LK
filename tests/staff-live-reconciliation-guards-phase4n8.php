<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/autoload.php';
ob_start();
function checkN8(bool $ok,string $label): void { if (!$ok) throw new RuntimeException('FAIL: '.$label); echo 'PASS: '.$label.PHP_EOL; }
function denyN8(callable $f,string $label): void { try { $f(); } catch (DomainException $e) { checkN8(true,$label); return; } throw new RuntimeException('FAIL: '.$label); }
final class NoDbN8 extends PDO {
    public function __construct() {}
    public function query(string $q,?int $mode=null,mixed ...$args): PDOStatement|false { throw new LogicException('Unexpected DB'); }
}
function htmlN8(bool $live,bool $allowed,string $state): string {
    $basePath='/EcoLot-LK/public'; $requestId=42; $notice=null;
    $activationData=['live'=>$live,'canReconcile'=>$allowed,'account'=>['user_id'=>7,'account_status'=>'PENDING','expires_at'=>'2026-11-24','consumed_at'=>null,'attempt_count'=>0], 'jobs'=>[['dispatch_id'=>9,'state'=>$state,'created_at'=>'2026-11-23','finished_at'=>'2026-11-23']], 'reasons'=>[]];
    ob_start(); require APP_ROOT.'/app/Views/admin/staff-activation-management.php'; return (string)ob_get_clean();
}
$flags=array_unique(array_merge(StaffLiveRecoveryGuard::REQUIRED,StaffLiveProvisioningGuard::FORBIDDEN,[StaffLiveReconciliationGuard::FLAG,'DB_DATABASE','ECOLOT_STAFF_ONBOARDING_DB','ECOLOT_STAFF_SMS_OUTBOX_KEY_B64']));
$old=[]; $https=$_SERVER['HTTPS']??null;
foreach ($flags as $f) { $old[$f]=getenv($f); putenv($f); }
try {
    $svc=new StaffActivationSmsReconciliationService(new NoDbN8());
    $ref='PROVIDER-CASE123456';
    denyN8(fn()=>$svc->reconcile(1,1,1,'ACCEPTED',$ref,true),'Default OFF before DB');
    $_SERVER['HTTPS']='on'; putenv('DB_DATABASE=ecolot_lk'); putenv('ECOLOT_STAFF_ONBOARDING_DB=ecolot_lk'); putenv('ECOLOT_STAFF_SMS_OUTBOX_KEY_B64='.base64_encode(random_bytes(32)));
    foreach (StaffLiveRecoveryGuard::REQUIRED as $f) putenv($f.'=1');
    putenv(StaffLiveReconciliationGuard::FLAG.'=1');
    StaffLiveReconciliationGuard::requireEnvironment(); checkN8(true,'Synthetic live preflight only');
    foreach (StaffLiveRecoveryGuard::REQUIRED as $f) { putenv($f); denyN8(fn()=>StaffLiveReconciliationGuard::requireEnvironment(),'Missing '.$f); putenv($f.'=1'); }
    foreach (StaffLiveProvisioningGuard::FORBIDDEN as $f) { putenv($f.'=1'); denyN8(fn()=>StaffLiveReconciliationGuard::requireEnvironment(),'Mixed '.$f); putenv($f); }
    foreach (['','TEST-TICKET-001','PROVIDER-TEST-123456','PROVIDER-DEMO-123456','PROVIDER-FAKE-123456','PROVIDER-<script>','PROVIDER-123','PROVIDER-'.str_repeat('X',41)] as $bad) denyN8(fn()=>$svc->reconcile(1,1,1,'REJECTED',$bad,true),'Invalid evidence denied before DB');
    StaffLiveReconciliationGuard::requireEvidence($ref); checkN8(true,'Opaque reference format only; evidence not verified automatically');
    denyN8(fn()=>$svc->reconcile(1,1,1,'PENDING',$ref,true),'Retryable outcome denied before DB');
    denyN8(fn()=>$svc->reconcile(0,1,1,'ACCEPTED',$ref,true),'Invalid request denied before DB');
    denyN8(fn()=>$svc->reconcile(1,1,1,'ACCEPTED','TEST-TICKET-001'),'Test mode denied in live environment');
    $_SERVER['HTTPS']='off'; denyN8(fn()=>StaffLiveReconciliationGuard::requireEnvironment(),'HTTP denied'); $_SERVER['HTTPS']='on';
    putenv('DB_DATABASE=ecolot_test_fake'); denyN8(fn()=>StaffLiveReconciliationGuard::requireEnvironment(),'Wrong configured DB denied'); putenv('DB_DATABASE=ecolot_lk');
    Auth::login(['id'=>1,'role'=>'ADMIN']);
    $html=htmlN8(true,true,'UNKNOWN'); checkN8(str_contains($html,'RECONCILE_LIVE_PROVIDER') && str_contains($html,'_csrf_token') && str_contains($html,'provider_evidence_ref'),'Live form distinct confirmation, evidence and CSRF');
    foreach ([[false,true,'UNKNOWN'],[true,false,'UNKNOWN'],[true,true,'SENDING'],[true,true,'CLAIMED'],[true,true,'ACCEPTED']] as $v) checkN8(!str_contains(htmlN8(...$v),'RECONCILE_LIVE_PROVIDER'),'Ineligible form hidden');
    $_POST=['_csrf_token'=>Csrf::token(),'confirm_reconcile'=>'RECONCILE_LIVE_PROVIDER','expected_dispatch_id'=>'9','provider_outcome'=>'REJECTED','provider_evidence_ref'=>$ref];
    $controller=new AdminStaffActivationController(new NoDbN8());
    $submit=static function() use($controller): int { ob_start(); $controller->submit('42'); ob_end_clean(); return http_response_code(); };
    $_POST['confirm_reissue']='REISSUE_LIVE_CODE'; checkN8($submit()===400,'Conflicting actions rejected'); unset($_POST['confirm_reissue']);
    $_POST['provider_evidence_ref']=''; checkN8($submit()===400,'Missing evidence denied before DB'); $_POST['provider_evidence_ref']=$ref;
    $_POST['provider_outcome']='PENDING'; checkN8($submit()===400,'Retryable outcome denied by controller'); $_POST['provider_outcome']='REJECTED';
    $_POST['confirm_reconcile']=''; checkN8($submit()===400,'Explicit confirmation required'); $_POST['confirm_reconcile']='RECONCILE_LIVE_PROVIDER';
    putenv(StaffLiveReconciliationGuard::FLAG); checkN8($submit()===503,'Disabled live POST denied before DB');
    $_POST['_csrf_token']='bad'; checkN8($submit()===403,'Invalid CSRF denied');
    echo "ALL PHASE 4N8 OFFLINE LIVE RECONCILIATION GUARD TESTS PASSED. NO DATABASE OR SMS USED.\n";
} finally {
    foreach ($old as $f=>$v) putenv($v===false?$f:$f.'='.$v);
    if ($https===null) unset($_SERVER['HTTPS']); else $_SERVER['HTTPS']=$https;
    $_POST=[]; Auth::logout();
}
