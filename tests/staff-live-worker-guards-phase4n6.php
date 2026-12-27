<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/autoload.php';
function check6(bool $v, string $label): void { if (!$v) throw new RuntimeException('FAIL: '.$label); echo 'PASS: '.$label.PHP_EOL; }
function deny6(callable $fn, string $label): void { try { $fn(); } catch (DomainException $e) { check6(true,$label); return; } throw new RuntimeException('FAIL: '.$label); }
$required=['ECOLOT_STAFF_RELEASE_REVIEWED','ECOLOT_STAFF_MIGRATIONS_REVIEWED','ECOLOT_STAFF_DISPATCH_REVIEWED','ECOLOT_STAFF_DISPATCH_SEND','ECOLOT_STAFF_SMS_SEND','ECOLOT_STAFF_ACTIVATION_LIVE','ECOLOT_STAFF_ACTIVATION_REVIEWED'];
$test=['ECOLOT_STAFF_DISPATCH_FAKE_TEST','ECOLOT_TEST_STAFF_ACTIVATION','ECOLOT_STAFF_ADMIN_PROVISION_TEST','ECOLOT_STAFF_REISSUE_TEST','ECOLOT_STAFF_ATOMIC_TEST','ECOLOT_STAFF_OUTBOX_TEST'];
$old=[];
foreach (array_merge($required,$test,['ECOLOT_STAFF_ONBOARDING_DB']) as $f) { $old[$f]=getenv($f); putenv($f); }
try {
    deny6(fn()=>StaffActivationLiveDispatchGuard::requireEnvironment(),'Default OFF');
    putenv('ECOLOT_STAFF_ONBOARDING_DB=ecolot_lk');
    foreach ($required as $f) putenv($f.'=1');
    StaffActivationLiveDispatchGuard::requireEnvironment(); check6(true,'Complete synthetic environment permits preflight only');
    foreach ($required as $f) { putenv($f); deny6(fn()=>StaffActivationLiveDispatchGuard::requireEnvironment(),'Missing '.$f.' denied'); putenv($f.'=1'); }
    foreach ($test as $f) { putenv($f.'=1'); deny6(fn()=>StaffActivationLiveDispatchGuard::requireEnvironment(),'Mixed '.$f.' denied'); putenv($f); }
    foreach (['production','ecolot_test_worker','ecolot_lk_backup',''] as $name) { putenv('ECOLOT_STAFF_ONBOARDING_DB='.$name); deny6(fn()=>StaffActivationLiveDispatchGuard::requireEnvironment(),'Unexpected database binding denied'); }
    deny6(fn()=>StaffActivationLiveDispatchGuard::requireProvider([]),'Missing provider configuration denied');
    $cfg=['endpoint'=>'https://app.notify.lk/api/v1/send','user_id'=>'fixture','api_key'=>'fixture','sender_id'=>'NotifyDEMO'];
    deny6(fn()=>StaffActivationLiveDispatchGuard::requireProvider($cfg),'Demo sender denied');
    $cfg['sender_id']='Fixture'; $cfg['endpoint']='https://example.test';
    deny6(fn()=>StaffActivationLiveDispatchGuard::requireProvider($cfg),'Wrong endpoint denied');
    foreach ($required as $f) putenv($f);
    $script=escapeshellarg(APP_ROOT.'/scripts/staff_activation_sms_worker.php');
    $php=escapeshellarg(PHP_BINARY);
    exec($php.' '.$script.' 2>&1',$out,$status); check6($status===2 && str_contains(implode(' ',$out),'No SMS attempted'),'No argument exits before DB');
    $out=[]; exec($php.' '.$script.' --send-one 2>&1',$out,$status); check6($status===1 && str_contains(implode(' ',$out),'stopped safely'),'Explicit command with missing flags fails before DB');
    echo "ALL PHASE 4N6 OFFLINE WORKER GUARD TESTS PASSED. NO DB OR SMS USED.\n";
} finally { foreach ($old as $f=>$v) putenv($v===false?$f:$f.'='.$v); }
