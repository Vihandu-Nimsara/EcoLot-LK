<?php
declare(strict_types=1);

/** Phase 4N1: isolated recovery candidate. No HTTP or live transport. */
final class StaffActivationReissueService
{
    private string $key;
    public function __construct(private PDO $db, string $base64Key)
    {
        $key = base64_decode($base64Key, true);
        if (!is_string($key) || strlen($key) !== 32 || !function_exists('openssl_encrypt')) {
            throw new InvalidArgumentException('Valid outbox key required.');
        }
        $this->key = $key;
    }

    /** Rotate a pending invitation, retaining prior outbox history. Never return the code. */
    public function reissue(int $requestId, int $adminId, string $reason, ?int $expectedDispatchId = null, bool $live = false, ?string $verificationRef = null): array
    {
        $expected = getenv('ECOLOT_STAFF_ONBOARDING_DB');
        if ($live) {
            $configuredKey = StaffLiveRecoveryGuard::requireEnvironment();
            if (!hash_equals((string)base64_decode($configuredKey, true), $this->key)
                || $expectedDispatchId === null) {
                throw new DomainException('Live recovery key or dispatch reference mismatch.');
            }
            StaffLiveRecoveryGuard::requireVerification($verificationRef);
            StaffLiveRecoveryGuard::requireDatabase($this->db);
        } elseif (getenv('ECOLOT_STAFF_RECOVERY_LIVE') === '1'
            || getenv('ECOLOT_STAFF_REISSUE_TEST') !== '1' || !is_string($expected)
            || preg_match('/^ecolot_test_[a-z0-9_]+$/D', $expected) !== 1
            || getenv('ECOLOT_STAFF_SMS_SEND') === '1'
            || getenv('ECOLOT_STAFF_DISPATCH_SEND') === '1'
            || getenv('ECOLOT_STAFF_ACTIVATION_LIVE') === '1') {
            throw new DomainException('Isolated reissue mode is disabled.');
        }
        if ($this->db->query('SELECT DATABASE()')->fetchColumn() !== $expected) {
            throw new DomainException('Reissue database mismatch.');
        }
        if ($requestId <= 0 || $adminId <= 0 || ($expectedDispatchId !== null && $expectedDispatchId <= 0) || !in_array($reason,
            ['LOST_CODE','EXPIRED','LOCKED','DELIVERY_FAILED'], true) || $this->db->inTransaction()) {
            throw new InvalidArgumentException('Invalid reissue request.');
        }
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare("SELECT u.user_id FROM users u JOIN administrators a ON a.user_id=u.user_id WHERE u.user_id=? AND u.role='ADMIN' AND u.account_status='ACTIVE' FOR UPDATE");
            $q->execute([$adminId]);
            if ($q->fetchColumn() === false) throw new DomainException('Active administrator required.');
            $q = $this->db->prepare("SELECT r.created_user_id, r.request_status, r.requested_role, r.mobile_number AS request_mobile, r.reviewed_by_admin_user_id, r.reviewed_at, r.review_note, u.mobile_number, u.role, u.account_status, u.must_change_password, t.activation_id, t.code_hash, t.consumed_at, t.attempt_count, (t.expires_at <= CURRENT_TIMESTAMP) AS expired FROM staff_account_requests r JOIN users u ON u.user_id=r.created_user_id JOIN staff_activation_tokens t ON t.user_id=u.user_id AND t.request_id=r.request_id WHERE r.request_id=? FOR UPDATE");
            $q->execute([$requestId]);
            $r = $q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($r) || $r['request_status'] !== 'APPROVED' || $r['account_status'] !== 'PENDING'
                || (int)$r['must_change_password'] !== 1 || $r['consumed_at'] !== null
                || !in_array($r['role'], ['MUNICIPAL_OFFICER','COLLECTOR'], true)
                || $r['role'] !== $r['requested_role'] || $r['reviewed_by_admin_user_id'] === null
                || $r['reviewed_at'] === null || trim((string)$r['review_note']) === ''
                || MobileNumber::normalize((string)$r['mobile_number']) === null
                || MobileNumber::normalize((string)$r['mobile_number']) !== MobileNumber::normalize((string)$r['request_mobile'])) {
                throw new DomainException('No eligible pending invitation.');
            }
            $q = $this->db->prepare("SELECT COUNT(*) FROM audit_logs WHERE entity_type='STAFF_ACCOUNT_REQUEST' AND entity_id=? AND action_type='STAFF_REQUEST_APPROVED' AND actor_user_id=?");
            $q->execute([$requestId,(int)$r['reviewed_by_admin_user_id']]);
            if ((int)$q->fetchColumn() < 1) throw new DomainException('Missing approval audit.');
            $q = $this->db->prepare("SELECT COUNT(*) FROM audit_logs WHERE entity_type='STAFF_ACCOUNT_REQUEST' AND entity_id=? AND action_type='STAFF_REQUEST_PROVISIONED'");
            $q->execute([$requestId]);
            if ((int)$q->fetchColumn() !== 1) throw new DomainException('Missing unique provisioning audit.');
            $q = $this->db->prepare("SELECT dispatch_id, state, code_hash_snapshot, user_id, activation_id, (finished_at IS NOT NULL AND finished_at <= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 15 MINUTE)) AS cooled FROM staff_activation_sms_outbox WHERE request_id=? ORDER BY dispatch_id DESC FOR UPDATE");
            $q->execute([$requestId]);
            $jobs = $q->fetchAll(PDO::FETCH_ASSOC);
            // At most two reissues per initial invitation; never silently resolve uncertain sends.
            if (count($jobs) < 1 || count($jobs) >= 3) throw new DomainException('Reissue limit or history invalid.');
            foreach ($jobs as $job) {
                if (!in_array($job['state'], ['ACCEPTED','REJECTED','CANCELLED'], true)
                    || (int)$job['user_id'] !== (int)$r['created_user_id']
                    || (int)$job['activation_id'] !== (int)$r['activation_id']) {
                    throw new DomainException('Outstanding or uncertain SMS requires reconciliation.');
                }
            }
            $last = $jobs[0];
            if ($expectedDispatchId !== null && (int)$last['dispatch_id'] !== $expectedDispatchId) {
                throw new DomainException('Invitation changed; reload before replacing.');
            }
            if (!hash_equals((string)$r['code_hash'], (string)$last['code_hash_snapshot']) || (int)$last['cooled'] !== 1) {
                throw new DomainException('Reissue cooldown or token mismatch.');
            }
            $eligibleReason = match ($reason) {
                'EXPIRED' => (int)$r['expired'] === 1,
                'LOCKED' => (int)$r['attempt_count'] >= 5,
                'DELIVERY_FAILED' => in_array($last['state'], ['REJECTED','CANCELLED'], true),
                'LOST_CODE' => $last['state'] === 'ACCEPTED',
            };
            if (!$eligibleReason) throw new DomainException('Reissue reason does not match invitation state.');
            $code = bin2hex(random_bytes(16));
            $hash = hash('sha256', $code);
            $uid = (int)$r['created_user_id']; $aid = (int)$r['activation_id'];
            $nonce = random_bytes(12); $tag = '';
            $cipher = openssl_encrypt($code, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $nonce, $tag,
                "EcoLotStaffSmsOutboxV1|{$requestId}|{$uid}|{$aid}", 16);
            unset($code);
            if (!is_string($cipher) || strlen($tag) !== 16) throw new RuntimeException('Encryption failed.');
            $q = $this->db->prepare("UPDATE staff_activation_tokens SET code_hash=?, expires_at=DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 24 HOUR), attempt_count=0 WHERE activation_id=? AND consumed_at IS NULL");
            $q->execute([$hash,$aid]);
            if ($q->rowCount() !== 1) throw new RuntimeException('Token rotation failed.');
            $q = $this->db->prepare("UPDATE staff_account_requests SET sms_delivery_status='NOT_QUEUED' WHERE request_id=? AND created_user_id=?");
            $q->execute([$requestId,$uid]);
            $q = $this->db->prepare("INSERT INTO staff_activation_sms_outbox (request_id,user_id,activation_id,queued_by_admin_user_id,code_hash_snapshot,encrypted_code_b64,nonce_b64,tag_b64) VALUES (?,?,?,?,?,?,?,?)");
            $q->execute([$requestId,$uid,$aid,$adminId,$hash,base64_encode($cipher),base64_encode($nonce),base64_encode($tag)]);
            $id = (int)$this->db->lastInsertId();
            if ($id <= 0) throw new RuntimeException('Outbox insertion failed.');
            $q = $this->db->prepare("INSERT INTO audit_logs(actor_user_id,action_type,entity_type,entity_id,details) VALUES (?,'STAFF_ACTIVATION_REISSUED','STAFF_ACCOUNT_REQUEST',?,?)");
            $q->execute([$adminId,$requestId,json_encode(['reason'=>$reason,'prior_dispatch_id'=>(int)$last['dispatch_id'],'dispatch_id'=>$id,'mode'=>$live?'LIVE':'TEST','verification_ref'=>$live?$verificationRef:null], JSON_THROW_ON_ERROR)]);
            $this->db->commit();
            return ['request_id'=>$requestId,'user_id'=>$uid,'dispatch_id'=>$id,'account_status'=>'PENDING','sms_outbox_status'=>'STAGED_NOT_SENT'];
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }
}
