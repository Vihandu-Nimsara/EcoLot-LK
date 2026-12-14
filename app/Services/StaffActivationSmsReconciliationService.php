<?php
declare(strict_types=1);

/** Guarded test and live reconciliation. No transport, no resend, no SENDING override. */
final class StaffActivationSmsReconciliationService
{
    public function __construct(private PDO $db) {}

    /** Record independently confirmed provider submission outcome, not handset receipt.
     * Evidence reference is an opaque case ID, never an SMS body. Live authenticity is an operator responsibility.
     * @return array{dispatch_id:int,state:string,handset_delivered:bool}
     */
    public function reconcile(int $requestId, int $dispatchId, int $adminId, string $outcome, string $evidenceRef, bool $live = false): array
    {
        $expected = getenv('ECOLOT_STAFF_ONBOARDING_DB');
        if ($live) {
            StaffLiveReconciliationGuard::requireEnvironment();
            StaffLiveReconciliationGuard::requireEvidence($evidenceRef);
        } elseif (getenv(StaffLiveReconciliationGuard::FLAG) === '1'
            || getenv('ECOLOT_STAFF_RECONCILIATION_TEST') !== '1'
            || !is_string($expected) || preg_match('/^ecolot_test_[a-z0-9_]+$/D', $expected) !== 1
            || getenv('ECOLOT_STAFF_SMS_SEND') === '1' || getenv('ECOLOT_STAFF_DISPATCH_SEND') === '1'
            || getenv('ECOLOT_STAFF_ACTIVATION_LIVE') === '1') {
            throw new DomainException('Isolated reconciliation mode is disabled.');
        }
        if (min($requestId, $dispatchId, $adminId) <= 0 || !in_array($outcome, ['ACCEPTED','REJECTED'], true)
            || (!$live && preg_match('/^TEST-[A-Z0-9-]{3,48}$/D', $evidenceRef) !== 1)) {
            throw new DomainException('Invalid reconciliation request.');
        }
        if ($live) StaffLiveRecoveryGuard::requireDatabase($this->db);
        if ($this->db->query('SELECT DATABASE()')->fetchColumn() !== $expected || $this->db->inTransaction()) {
            throw new DomainException('Reconciliation database mismatch or active transaction.');
        }
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare("SELECT u.user_id FROM users u JOIN administrators a ON a.user_id=u.user_id WHERE u.user_id=? AND u.role='ADMIN' AND u.account_status='ACTIVE' FOR UPDATE");
            $q->execute([$adminId]);
            if ($q->fetchColumn() === false) throw new DomainException('Active administrator required.');
            $q = $this->db->prepare("SELECT r.request_status,r.created_user_id,r.sms_delivery_status,r.requested_role,u.role,u.account_status,u.must_change_password,t.activation_id,t.code_hash,t.consumed_at FROM staff_account_requests r JOIN users u ON u.user_id=r.created_user_id JOIN staff_activation_tokens t ON t.user_id=u.user_id AND t.request_id=r.request_id WHERE r.request_id=? FOR UPDATE");
            $q->execute([$requestId]); $r = $q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($r) || $r['request_status'] !== 'APPROVED' || $r['sms_delivery_status'] !== 'QUEUED'
                || $r['account_status'] !== 'PENDING' || (int)$r['must_change_password'] !== 1 || $r['consumed_at'] !== null
                || !in_array($r['role'], ['MUNICIPAL_OFFICER','COLLECTOR'], true) || $r['role'] !== $r['requested_role']) {
                throw new DomainException('No eligible pending invitation.');
            }
            $q = $this->db->prepare("SELECT dispatch_id,user_id,activation_id,state,code_hash_snapshot,attempt_count,finished_at FROM staff_activation_sms_outbox WHERE request_id=? ORDER BY dispatch_id DESC FOR UPDATE");
            $q->execute([$requestId]); $jobs = $q->fetchAll(PDO::FETCH_ASSOC); $j = $jobs[0] ?? null;
            if (!is_array($j) || (int)$j['dispatch_id'] !== $dispatchId || $j['state'] !== 'UNKNOWN'
                || (int)$j['attempt_count'] !== 1 || $j['finished_at'] === null
                || (int)$j['user_id'] !== (int)$r['created_user_id'] || (int)$j['activation_id'] !== (int)$r['activation_id']
                || !hash_equals((string)$j['code_hash_snapshot'], (string)$r['code_hash'])) {
                throw new DomainException('Only the latest completed UNKNOWN dispatch can be reconciled.');
            }
            foreach (array_slice($jobs,1) as $old) {
                if (!in_array($old['state'], ['ACCEPTED','REJECTED','CANCELLED'], true)) {
                    throw new DomainException('Other unresolved dispatch exists.');
                }
            }
            $q = $this->db->prepare("UPDATE staff_activation_sms_outbox SET state=?,finished_at=CURRENT_TIMESTAMP WHERE dispatch_id=? AND state='UNKNOWN'");
            $q->execute([$outcome,$dispatchId]);
            if ($q->rowCount() !== 1) throw new RuntimeException('Reconciliation update lost.');
            $q = $this->db->prepare('UPDATE staff_account_requests SET sms_delivery_status=? WHERE request_id=? AND created_user_id=?');
            $q->execute([$outcome === 'ACCEPTED' ? 'QUEUED' : 'FAILED',$requestId,(int)$r['created_user_id']]);
            $q = $this->db->prepare("INSERT INTO audit_logs(actor_user_id,action_type,entity_type,entity_id,details) VALUES (?,'STAFF_SMS_OUTBOX_RECONCILED','STAFF_ACCOUNT_REQUEST',?,?)");
            $q->execute([$adminId,$requestId,json_encode(['dispatch_id'=>$dispatchId,'previous_state'=>'UNKNOWN','provider_result'=>$outcome,'evidence_ref'=>$evidenceRef,'evidence_mode'=>$live?'OPERATOR_ATTESTED':'SYNTHETIC_TEST','handset_delivered'=>false],JSON_THROW_ON_ERROR)]);
            $this->db->commit();
            return ['dispatch_id'=>$dispatchId,'state'=>$outcome,'handset_delivered'=>false];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
}
