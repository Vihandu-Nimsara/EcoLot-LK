<?php
declare(strict_types=1);

/**
 * Phase 4E-B: TEST-ONLY orchestration of approved provisioning, simulated
 * external submission, and explicit retry using rotated activation credentials.
 *
 * Never connect this class to a public/Admin route or live SMS transport. An
 * actual production delivery workflow needs its own security rollout.
 */
final class StaffActivationDeliverySimulation
{
    /** @var Closure(string,string):string */
    private Closure $fakeTransport;

    /**
     * Fake transport receives (normalized mobile, transient code) and MUST
     * return exactly 'accepted', 'rejected' or 'unknown'. NEVER store the code.
     * @param callable(string,string):string $fakeTransport
     */
    public function __construct(private PDO $db, callable $fakeTransport)
    {
        $this->fakeTransport = Closure::fromCallable($fakeTransport);
    }

    private function guard(): void
    {
        $name = $this->db->query('SELECT DATABASE()')->fetchColumn();
        if (getenv('ECOLOT_STAFF_DELIVERY_SIMULATION') !== '1'
            || !is_string($name)
            || preg_match('/^ecolot_test_[a-z0-9_]+$/D', $name) !== 1) {
            throw new DomainException('SMS orchestration is restricted to disposable test databases.');
        }
    }

    /** @return array{request_id:int,user_id:int,outcome:string} */
    public function provisionAndSimulate(int $requestId, int $adminId): array
    {
        $this->guard();
        // The existing service verifies admin, approval audit, role, identity
        // uniqueness and transactionally creates only a PENDING staff account.
        $provisioned = (new AdminApprovedStaffProvisioningService($this->db))
            ->provision($requestId, $adminId);
        $this->reserve($requestId, (int) $provisioned['user_id'], $adminId);
        $mobile = $this->mobileForUser((int) $provisioned['user_id']);
        $outcome = $this->submit($requestId, (int) $provisioned['user_id'], $adminId,
            $mobile, (string) $provisioned['activation_code']);
        return ['request_id' => $requestId, 'user_id' => (int) $provisioned['user_id'], 'outcome' => $outcome];
    }

    /**
     * Manually reissue on explicit provider rejection only. All old codes
     * become invalid. UNKNOWN outcomes require human reconciliation first.
     * @return array{request_id:int,user_id:int,outcome:string}
     */
    public function reissueAfterRejection(int $requestId, int $adminId): array
    {
        $this->guard();
        if ($requestId <= 0 || $adminId <= 0 || $this->db->inTransaction()) {
            throw new InvalidArgumentException('Invalid recovery operation.');
        }
        $newCode = bin2hex(random_bytes(16));
        $newHash = hash('sha256', $newCode);
        $this->db->beginTransaction();
        try {
            $this->checkAdmin($adminId);
            $find = $this->db->prepare(
                "SELECT r.request_id, r.request_status, r.created_user_id, r.sms_delivery_status,
                        u.user_id, u.account_status, u.must_change_password, u.role,
                        t.activation_id, t.consumed_at
                 FROM staff_account_requests r
                 INNER JOIN users u ON u.user_id = r.created_user_id
                 INNER JOIN staff_activation_tokens t ON t.request_id = r.request_id
                    AND t.user_id = u.user_id
                 WHERE r.request_id = :id FOR UPDATE"
            );
            $find->execute(['id' => $requestId]);
            $r = $find->fetch(PDO::FETCH_ASSOC);
            if (!is_array($r) || $r['request_status'] !== 'APPROVED'
                || $r['sms_delivery_status'] !== 'FAILED'
                || $r['account_status'] !== 'PENDING'
                || (int) $r['must_change_password'] !== 1
                || !in_array($r['role'], ['MUNICIPAL_OFFICER', 'COLLECTOR'], true)
                || $r['consumed_at'] !== null) {
                throw new DomainException('Only rejected delivery for a pending approved staff account can be reissued.');
            }
            $history = $this->db->prepare(
                "SELECT COUNT(*) AS total, MAX(created_at) AS latest
                 FROM audit_logs
                 WHERE entity_type = 'STAFF_ACCOUNT_REQUEST'
                   AND entity_id = :id
                   AND action_type = 'STAFF_ACTIVATION_CODE_REISSUED'"
            );
            $history->execute(['id' => $requestId]);
            $row = $history->fetch(PDO::FETCH_ASSOC);
            if ((int) ($row['total'] ?? 0) >= 3) {
                throw new DomainException('Reissue limit reached; manual security review required.');
            }
            // Explicit cooldown from most recent rejected submission (also
            // enforced for the first reissue). Never auto-retry ambiguous sends.
            $cooldown = $this->db->prepare(
                "SELECT TIMESTAMPDIFF(SECOND, MAX(created_at), CURRENT_TIMESTAMP) FROM audit_logs
                 WHERE entity_type='STAFF_ACCOUNT_REQUEST' AND entity_id=:id
                   AND action_type IN ('STAFF_ACTIVATION_SMS_REJECTED',
                                       'STAFF_ACTIVATION_CODE_REISSUED')"
            );
            $cooldown->execute(['id' => $requestId]);
            $last = $cooldown->fetchColumn();
            if ($last !== null && (int) $last < 120) {
                throw new DomainException('Wait at least 2 minutes before requesting a new code.');
            }
            $token = $this->db->prepare(
                'UPDATE staff_activation_tokens
                 SET code_hash=:hash, expires_at=DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 24 HOUR),
                     attempt_count=0
                 WHERE activation_id=:id AND consumed_at IS NULL'
            );
            $token->execute(['hash' => $newHash, 'id' => (int) $r['activation_id']]);
            if ($token->rowCount() !== 1) {
                throw new DomainException('Activation credential could not be rotated.');
            }
            $this->queue($requestId, (int) $r['user_id']);
            $this->audit($adminId, $requestId, 'STAFF_ACTIVATION_CODE_REISSUED',
                ['result' => 'old_code_invalidated', 'attempt' => (int) ($row['total'] ?? 0) + 1]);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        $userId = (int) $r['user_id'];
        $outcome = $this->submit($requestId, $userId, $adminId, $this->mobileForUser($userId), $newCode);
        return ['request_id' => $requestId, 'user_id' => $userId, 'outcome' => $outcome];
    }

    private function checkAdmin(int $adminId): void
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM users u JOIN administrators a ON a.user_id=u.user_id
             WHERE u.user_id=:id AND u.role='ADMIN' AND u.account_status='ACTIVE'
             LIMIT 1 FOR UPDATE"
        );
        $stmt->execute(['id' => $adminId]);
        if ($stmt->fetchColumn() === false) throw new DomainException('Active CEA Admin required.');
    }

    private function reserve(int $requestId, int $userId, int $adminId): void
    {
        $this->db->beginTransaction();
        try {
            $this->checkAdmin($adminId);
            $this->queue($requestId, $userId);
            $this->audit($adminId, $requestId, 'STAFF_ACTIVATION_SMS_SUBMISSION_STARTED',
                ['status' => 'QUEUED', 'simulated' => true]);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function queue(int $requestId, int $userId): void
    {
        $q = $this->db->prepare(
            "UPDATE staff_account_requests SET sms_delivery_status='QUEUED'
             WHERE request_id=:rid AND created_user_id=:uid
               AND sms_delivery_status IN ('NOT_QUEUED', 'FAILED')"
        );
        $q->execute(['rid'=>$requestId, 'uid'=>$userId]);
        if ($q->rowCount() !== 1) throw new DomainException('SMS submission already started or unavailable.');
    }

    private function mobileForUser(int $id): string
    {
        $stmt = $this->db->prepare('SELECT mobile_number FROM users WHERE user_id=:id');
        $stmt->execute(['id'=>$id]);
        $number = $stmt->fetchColumn();
        if (!is_string($number) || MobileNumber::normalize($number) === null) {
            throw new RuntimeException('Staff mobile number unavailable.');
        }
        return $number;
    }

    private function submit(int $requestId, int $userId, int $adminId,
        string $mobile, string $code): string
    {
        $outcome = 'unknown';
        try {
            $value = ($this->fakeTransport)($mobile, $code);
            if ($value === 'accepted' || $value === 'rejected') $outcome = $value;
        } catch (Throwable $ignored) {
            // Intentionally do not log exception: third-party exceptions may
            // accidentally include the secret, mobile, or HTTP request.
        }
        $status = $outcome === 'rejected' ? 'FAILED' : 'QUEUED';
        $action = match ($outcome) {
            'accepted' => 'STAFF_ACTIVATION_SMS_PROVIDER_ACCEPTED',
            'rejected' => 'STAFF_ACTIVATION_SMS_REJECTED',
            default => 'STAFF_ACTIVATION_SMS_OUTCOME_UNKNOWN',
        };
        $this->db->beginTransaction();
        try {
            $u = $this->db->prepare(
                'UPDATE staff_account_requests SET sms_delivery_status=:status
                 WHERE request_id=:rid AND created_user_id=:uid AND sms_delivery_status=\'QUEUED\''
            );
            $u->execute(['status'=>$status, 'rid'=>$requestId, 'uid'=>$userId]);
            if ($u->rowCount() === 0 && $status !== 'QUEUED') {
                throw new RuntimeException('Could not save provider submission status.');
            }
            $this->audit($adminId, $requestId, $action,
                ['provider_result'=>$outcome, 'handset_delivery_confirmed'=>false, 'simulated'=>true]);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        return $outcome;
    }

    private function audit(int $actorId, int $requestId, string $action, array $data): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO audit_logs (actor_user_id, action_type, entity_type, entity_id, details)
             VALUES (:actor, :action, \'STAFF_ACCOUNT_REQUEST\', :id, :details)'
        );
        $stmt->execute(['actor'=>$actorId, 'action'=>$action, 'id'=>$requestId,
            'details'=>json_encode($data, JSON_THROW_ON_ERROR)]);
    }
}
