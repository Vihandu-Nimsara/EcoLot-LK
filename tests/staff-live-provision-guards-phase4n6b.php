<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/autoload.php';
ob_start();
function assert6b(bool $ok, string $name): void { if (!$ok) throw new RuntimeException('FAIL: '.$name); echo 'PASS: '.$name.PHP_EOL; }
function deny6b(callable $fn, string $name): void { try { $fn(); } catch (DomainException $e) { assert6b(true,$name); return; } throw new RuntimeException('FAIL: '.$name); }
final class N6bStatement extends PDOStatement {
    public function __construct(private mixed $value) {}
    public function fetchColumn(int $column = 0): mixed { return $this->value; }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array { return $this->value; }
}
final class N6bPdo extends PDO {
    public function __construct(private string $name, private array $engines) {}
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        if ($query === 'SELECT DATABASE()') return new N6bStatement($this->name);
        if (str_contains($query, 'information_schema.TABLES')) return new N6bStatement($this->engines);
        throw new LogicException('Unexpected mock DB query');
    }
}
function render6b(string $status, bool $live, ?int $created = null): string {
    $staffProvisionTestUiEnabled=false; $staffProvisionLiveUiEnabled=$live;
    $basePath='/EcoLot-LK/public'; $userUrl=$basePath.'/admin/users';
    $h=static fn($value): string => htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    $requestData=['state'=>'ready','summary'=>['total'=>1,'pending'=>0,'approved'=>1,'rejected'=>0],
        'listing'=>['rows'=>[['request_id'=>42,'request_status'=>$status,'created_user_id'=>$created,
        'sms_delivery_status'=>'NOT_QUEUED','full_name'=>'Test Fixture','email'=>'fixture@example.test',
        'mobile_number'=>'0770000101','requested_role'=>'COLLECTOR','organization_name'=>'Fictional Council',
        'employee_reference'=>'TEST-FICTIONAL','submitted_at'=>'2026-11-23 12:00:00','review_note'=>'Verified fixture']],
        'page'=>1,'pages'=>1,'filtered_total'=>1]];
    ob_start(); require APP_ROOT.'/app/Views/admin/staff-account-requests-live.php'; return (string)ob_get_clean();
}
$keys = array_merge(StaffLiveProvisioningGuard::REQUIRED, StaffLiveProvisioningGuard::FORBIDDEN, ['DB_DATABASE','ECOLOT_STAFF_ONBOARDING_DB','ECOLOT_STAFF_SMS_OUTBOX_KEY_B64']);
$old=[]; $https=$_SERVER['HTTPS'] ?? null;
foreach ($keys as $f) { $old[$f]=getenv($f); putenv($f); }
try {
    deny6b(fn()=>StaffLiveProvisioningGuard::requireEnvironment(),'Default OFF');
    $_SERVER['HTTPS']='on';
    putenv('DB_DATABASE=ecolot_lk'); putenv('ECOLOT_STAFF_ONBOARDING_DB=ecolot_lk');
    $key=base64_encode(random_bytes(32)); putenv('ECOLOT_STAFF_SMS_OUTBOX_KEY_B64='.$key);
    foreach (StaffLiveProvisioningGuard::REQUIRED as $f) putenv($f.'=1');
    assert6b(StaffLiveProvisioningGuard::requireEnvironment()===$key,'Synthetic complete environment permits preflight only');
    foreach (StaffLiveProvisioningGuard::REQUIRED as $f) { putenv($f); deny6b(fn()=>StaffLiveProvisioningGuard::requireEnvironment(),'Missing '.$f.' denied'); putenv($f.'=1'); }
    foreach (StaffLiveProvisioningGuard::FORBIDDEN as $f) { putenv($f.'=1'); deny6b(fn()=>StaffLiveProvisioningGuard::requireEnvironment(),'Mixed '.$f.' denied'); putenv($f); }
    $_SERVER['HTTPS']='off'; $_SERVER['HTTP_X_FORWARDED_PROTO']='https';
    deny6b(fn()=>StaffLiveProvisioningGuard::requireEnvironment(),'HTTP denied even with proxy header'); $_SERVER['HTTPS']='on';
    putenv('DB_DATABASE=ecolot_test_fake'); deny6b(fn()=>StaffLiveProvisioningGuard::requireEnvironment(),'Wrong configured database denied'); putenv('DB_DATABASE=ecolot_lk');
    putenv('ECOLOT_STAFF_ONBOARDING_DB=ecolot_lk_backup'); deny6b(fn()=>StaffLiveProvisioningGuard::requireEnvironment(),'Wrong onboarding binding denied'); putenv('ECOLOT_STAFF_ONBOARDING_DB=ecolot_lk');
    $tables=array_fill_keys(['users','administrators','audit_logs','staff_account_requests','staff_activation_tokens','staff_activation_sms_outbox','municipal_officers','collectors'],'InnoDB');
    StaffLiveProvisioningGuard::requireDatabase(new N6bPdo('ecolot_lk',$tables)); assert6b(true,'Synthetic transactional schema permits preflight only');
    deny6b(fn()=>StaffLiveProvisioningGuard::requireDatabase(new N6bPdo('ecolot_test_fake',$tables)),'Actual selected DB mismatch denied');
    $bad=$tables; unset($bad['staff_activation_tokens']); deny6b(fn()=>StaffLiveProvisioningGuard::requireDatabase(new N6bPdo('ecolot_lk',$bad)),'Missing activation table denied');
    $bad=$tables; $bad['collectors']='MyISAM'; deny6b(fn()=>StaffLiveProvisioningGuard::requireDatabase(new N6bPdo('ecolot_lk',$bad)),'Nontransactional profile table denied');
    Auth::login(['id'=>1,'role'=>'ADMIN']);
    $html=render6b('APPROVED',true);
    assert6b(str_contains($html,'PROVISION_LIVE_STAFF') && str_contains($html,'name="_csrf_token"') && !str_contains($html,'PROVISION_TEST_STAFF'),'Live approved UI has distinct confirmation and CSRF');
    assert6b(!str_contains(render6b('APPROVED',false),'PROVISION_LIVE_STAFF'),'Default OFF hides live form');
    assert6b(!str_contains(render6b('PENDING',true),'PROVISION_LIVE_STAFF') && !str_contains(render6b('REJECTED',true),'PROVISION_LIVE_STAFF') && !str_contains(render6b('APPROVED',true,99),'PROVISION_LIVE_STAFF'),'Live UI denies unapproved or linked requests');
    putenv('ECOLOT_STAFF_SMS_OUTBOX_KEY_B64=bad'); deny6b(fn()=>StaffLiveProvisioningGuard::requireEnvironment(),'Invalid key denied');
    putenv('ECOLOT_STAFF_ADMIN_PROVISION_LIVE');
    Auth::login(['id'=>1,'role'=>'ADMIN']);
    $_POST=['_csrf_token'=>Csrf::token(),'confirm_provision'=>'PROVISION_LIVE_STAFF'];
    ob_start(); (new AdminController())->provisionStaffRequest('1'); $response=ob_get_clean();
    assert6b(http_response_code()===503 && str_contains($response,'disabled'),'Live POST default OFF before DB');
    $_POST['_csrf_token']='bad'; ob_start(); (new AdminController())->provisionStaffRequest('1'); ob_end_clean();
    assert6b(http_response_code()===403,'Live POST invalid CSRF denied');
    echo "ALL PHASE 4N6B OFFLINE LIVE PROVISION GUARD TESTS PASSED. NO DATABASE OR SMS USED.\n";
} finally {
    foreach ($old as $f=>$v) putenv($v===false?$f:$f.'='.$v);
    if ($https===null) unset($_SERVER['HTTPS']); else $_SERVER['HTTPS']=$https;
    unset($_SERVER['HTTP_X_FORWARDED_PROTO']); $_POST=[]; Auth::logout();
}
