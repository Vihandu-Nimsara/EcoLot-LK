<?php
declare(strict_types=1);

/** CLI maintenance only: quarantine a confirmed abandoned attempt; never send or infer an outcome. */
final class StaffSmsCrashRecoveryService
{
    public const LIVE_LOCK = 'ecolot_lk_staff_sms_worker_v1';

    public static function requireLiveEnvironment(): void
    {
        if (PHP_SAPI !== 'cli' || getenv('DB_DATABASE') !== 'ecolot_lk' || getenv('ECOLOT_STAFF_ONBOARDING_DB') !== 'ecolot_lk') {
            throw new DomainException('Approved CLI database required.');
        }
        foreach (['ECOLOT_STAFF_CRASH_RECOVERY_LIVE','ECOLOT_STAFF_RELEASE_REVIEWED','ECOLOT_STAFF_MIGRATIONS_REVIEWED','ECOLOT_STAFF_DISPATCH_REVIEWED','ECOLOT_STAFF_RECOVERY_REVIEWED'] as $flag) {
            if (getenv($flag) !== '1') throw new DomainException('Maintenance gates closed.');
        }
        foreach (array_merge(StaffLiveProvisioningGuard::FORBIDDEN, ['ECOLOT_STAFF_CRASH_RECOVERY_TEST']) as $flag) {
            if (getenv($flag) === '1') throw new DomainException('Disable sending and test modes.');
        }
    }

    public function __construct(private PDO $db) {}

    public function park(int $requestId, int $dispatchId, int $adminId, string $incident, bool $workersStopped, bool $live = false): void
    {
        $name = getenv('ECOLOT_STAFF_ONBOARDING_DB');
        if (PHP_SAPI !== 'cli' || !$workersStopped || min($requestId,$dispatchId,$adminId) <= 0) throw new DomainException('Explicit maintenance attestation required.');
        if ($live) {
            self::requireLiveEnvironment();
            if (preg_match('/^INCIDENT-[A-Z0-9-]{8,40}$/D',$incident) !== 1 || preg_match('/(?:^|-)(TEST|DEMO|FAKE|SYNTHETIC)(?:-|$)/',$incident)) throw new DomainException('Incident reference required.');
            StaffActivationLiveDispatchGuard::requireDatabase($this->db);
        } elseif (getenv('ECOLOT_STAFF_CRASH_RECOVERY_TEST') !== '1' || getenv('ECOLOT_STAFF_CRASH_RECOVERY_LIVE') === '1' || !is_string($name) || !preg_match('/^ecolot_test_staff_race_n9_[a-f0-9]{12}$/D',$name) || getenv('ECOLOT_STAFF_SMS_SEND') === '1' || getenv('ECOLOT_STAFF_DISPATCH_SEND') === '1' || getenv('ECOLOT_STAFF_ACTIVATION_LIVE') === '1' || !preg_match('/^TEST-[A-Z0-9-]{3,40}$/D',$incident)) {
            throw new DomainException('Isolated maintenance disabled.');
        }
        if ($this->db->inTransaction() || $this->db->query('SELECT DATABASE()')->fetchColumn() !== $name) throw new DomainException('Database mismatch.');
        $lock = $live ? self::LIVE_LOCK : $name.'_worker';
        $q=$this->db->prepare('SELECT GET_LOCK(?,0)'); $q->execute([$lock]);
        if ((int)$q->fetchColumn() !== 1) throw new DomainException('Worker lock busy.');
        try {
            $this->db->beginTransaction();
            $q=$this->db->prepare("SELECT u.user_id FROM users u JOIN administrators a ON a.user_id=u.user_id WHERE u.user_id=? AND u.role='ADMIN' AND u.account_status='ACTIVE' FOR UPDATE");
            $q->execute([$adminId]); if ($q->fetchColumn()===false) throw new DomainException('Active Admin required.');
            $q=$this->db->prepare("SELECT r.request_status,r.created_user_id,r.sms_delivery_status,r.requested_role,u.role,u.account_status,u.must_change_password,t.activation_id,t.code_hash,t.consumed_at FROM staff_account_requests r JOIN users u ON u.user_id=r.created_user_id JOIN staff_activation_tokens t ON t.user_id=u.user_id AND t.request_id=r.request_id WHERE r.request_id=? FOR UPDATE");
            $q->execute([$requestId]); $r=$q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($r) || $r['request_status']!=='APPROVED' || $r['sms_delivery_status']!=='NOT_QUEUED' || $r['account_status']!=='PENDING' || (int)$r['must_change_password']!==1 || $r['consumed_at']!==null || !in_array($r['role'],['COLLECTOR','MUNICIPAL_OFFICER'],true) || $r['requested_role']!==$r['role']) throw new DomainException('Invitation not eligible.');
            $q=$this->db->prepare('SELECT dispatch_id,user_id,activation_id,state,attempt_count,claim_receipt_hash,claimed_at,sending_at,finished_at,code_hash_snapshot FROM staff_activation_sms_outbox WHERE request_id=? ORDER BY dispatch_id DESC FOR UPDATE');
            $q->execute([$requestId]); $jobs=$q->fetchAll(PDO::FETCH_ASSOC); $j=$jobs[0]??null;
            if (!is_array($j) || (int)$j['dispatch_id']!==$dispatchId || $j['state']!=='SENDING' || (int)$j['attempt_count']!==1 || $j['claimed_at']===null || $j['sending_at']===null || $j['finished_at']!==null || !preg_match('/^[a-f0-9]{64}$/D',(string)$j['claim_receipt_hash']) || (int)$j['user_id']!==(int)$r['created_user_id'] || (int)$j['activation_id']!==(int)$r['activation_id'] || !hash_equals((string)$j['code_hash_snapshot'],(string)$r['code_hash'])) throw new DomainException('Only current abandoned SENDING attempt is eligible.');
            foreach (array_slice($jobs,1) as $old) if (!in_array($old['state'],['ACCEPTED','REJECTED','CANCELLED'],true)) throw new DomainException('Another unresolved dispatch exists.');
            $q=$this->db->prepare("UPDATE staff_activation_sms_outbox SET state='UNKNOWN',finished_at=CURRENT_TIMESTAMP WHERE dispatch_id=? AND state='SENDING'"); $q->execute([$dispatchId]); if ($q->rowCount()!==1) throw new RuntimeException('Dispatch update lost.');
            $q=$this->db->prepare("UPDATE staff_account_requests SET sms_delivery_status='QUEUED' WHERE request_id=? AND created_user_id=? AND sms_delivery_status='NOT_QUEUED'"); $q->execute([$requestId,(int)$r['created_user_id']]); if ($q->rowCount()!==1) throw new RuntimeException('Request update lost.');
            $q=$this->db->prepare("INSERT INTO audit_logs(actor_user_id,action_type,entity_type,entity_id,details) VALUES (?,'STAFF_SMS_OUTBOX_CRASH_PARKED','STAFF_ACCOUNT_REQUEST',?,?)");
            $q->execute([$adminId,$requestId,json_encode(['dispatch_id'=>$dispatchId,'previous_state'=>'SENDING','state'=>'UNKNOWN','incident_ref'=>$incident,'workers_stopped_attestation'=>true,'mode'=>$live?'OPERATOR_ATTESTED':'SYNTHETIC_TEST','handset_delivered'=>false],JSON_THROW_ON_ERROR)]);
            $this->db->commit();
        } catch (Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
        finally { $q=$this->db->prepare('SELECT RELEASE_LOCK(?)'); $q->execute([$lock]); }
    }
}
