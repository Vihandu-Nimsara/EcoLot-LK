<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
if ($argc!==6 || $argv[1]!=='--park-unknown-confirm-all-workers-stopped') { fwrite(STDERR,"No change. Explicit maintenance command and reviewed environment required.\n"); exit(2); }
require_once dirname(__DIR__).'/app/autoload.php';
try {
    StaffSmsCrashRecoveryService::requireLiveEnvironment();
    foreach (array_slice($argv,2,3) as $id) if (filter_var($id,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])===false) throw new DomainException('Invalid ID.');
    $config=require APP_ROOT.'/config/database.php';
    if (($config['database']??null)!=='ecolot_lk') throw new DomainException('Configured DB mismatch.');
    (new StaffSmsCrashRecoveryService(Database::connection()))->park((int)$argv[2],(int)$argv[3],(int)$argv[4],$argv[5],true,true);
    echo "Parked UNKNOWN. No SMS sent. Independent provider evidence still required.\n";
} catch (Throwable $e) { fwrite(STDERR,"Maintenance stopped; inspect state and incident record before retrying.\n"); exit(1); }
