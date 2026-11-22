<?php
declare(strict_types=1);

/**
 * Phase 4E-C: TEST-ONLY persistent SMS outbox / state-machine contract.
 * Requires an explicit test flag and a disposable ecolot_test_* database.
 * No HTTP, SMS gateway, app route, scheduled task or production write support.
 *
 * IMPORTANT: Phase 4A commits before this outbox can be staged. For production,
 * provisioning and outbox creation MUST be refactored into one DB transaction.
 */
final class StaffActivationSmsOutboxTest
{
    private string $key;

    public function __construct(private PDO $db, string $base64Key)
    {
        if (!function_exists('openssl_encrypt') || !function_exists('openssl_decrypt')) {
            throw new RuntimeException('The PHP OpenSSL extension is required.');
        }
        $decoded = base64_decode($base64Key, true);
        if (!is_string($decoded) || strlen($decoded) !== 32) {
            throw new InvalidArgumentException('The test outbox needs a 32-byte base64 encryption key.');
        }
        $this->key = $decoded;
    }

    private function guard(): void
    {
        $database = $this->db->query('SELECT DATABASE()')->fetchColumn();
        if (getenv('ECOLOT_STAFF_OUTBOX_TEST') !== '1'
            || !is_string($database)
            || preg_match('/^ecolot_test_[a-z0-9_]+$/D', $database) !== 1) {
            throw new DomainException('SMS outbox is restricted to disposable test databases.');
        }
    }

    /**
     * Call ONLY inside a caller-owned transaction, after a verified PENDING
     * staff user and matching token exist. Future production code MUST put
     * account creation, token creation and outbox staging in that SAME transaction.
     * Code exists in memory only and is AES-256-GCM encrypted before DB insert.
     */
    public function stageWithinTransaction(int $requestId, int $userId, int $adminId, string $code): int
    {
        $this->guard();
        if (!$this->db->inTransaction()) {
            throw new LogicException('Outbox staging requires a caller-owned transaction.');
        }
        if ($requestId <= 0 || $userId <= 0 || $adminId <= 0
            || preg_match('/^[0-9a-f]{32}$/D', $code) !== 1) {
            throw new InvalidArgumentException('Invalid outbox staging input.');
        }
        $this->requireActiveAdmin($adminId);
        $q = $this->db->prepare(
            "SELECT r.request_id, r.request_status, r.created_user_id,
                    r.reviewed_by_admin_user_id, r.sms_delivery_status,
                    u.account_status, u.must_change_password, u.role,
                    t.activation_id, t.code_hash, t.consumed_at,
                    (t.expires_at > CURRENT_TIMESTAMP) AS token_valid
             FROM staff_account_requests r
             INNER JOIN users u ON u.user_id = r.created_user_id
             INNER JOIN staff_activation_tokens t ON t.request_id = r.request_id
                                    AND t.user_id = u.user_id
             WHERE r.request_id = :request_id FOR UPDATE"
        );
        $q->execute(['request_id' => $requestId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || (int) $row['created_user_id'] !== $userId
            || $row['request_status'] !== 'APPROVED' || $row['account_status'] !== 'PENDING'
            || (int) $row['must_change_password'] !== 1
            || !in_array($row['role'], ['MUNICIPAL_OFFICER', 'COLLECTOR'], true)
            || (int) $row['token_valid'] !== 1 || $row['consumed_at'] !== null
            || !hash_equals((string) $row['code_hash'], hash('sha256', $code))) {
            throw new DomainException('Only a current approved pending staff activation may be staged.');
        }
        $status = (string) $row['sms_delivery_status'];
        if (!in_array($status, ['NOT_QUEUED', 'FAILED'], true)) {
            throw new DomainException('Existing SMS state forbids staging.');
        }
        $audit = $this->db->prepare(
            "SELECT COUNT(*) FROM audit_logs
             WHERE entity_type='STAFF_ACCOUNT_REQUEST' AND entity_id=:id
               AND action_type='STAFF_REQUEST_PROVISIONED'"
        );
        $audit->execute(['id' => $requestId]);
        if ((int) $audit->fetchColumn() !== 1) {
            throw new DomainException('Missing or inconsistent provisioning audit event.');
        }
        $unfinished = $this->db->prepare(
            "SELECT COUNT(*) FROM staff_activation_sms_outbox
             WHERE request_id=:id AND state IN ('PENDING','CLAIMED','SENDING','ACCEPTED','UNKNOWN')"
        );
        $unfinished->execute(['id' => $requestId]);
        if ((int) $unfinished->fetchColumn() !== 0) {
            throw new DomainException('Unresolved or accepted SMS job exists; no duplicate allowed.');
        }
        // On reissue a NEW token hash is necessary; same code can never re-enqueue.
        $snapshot = hash('sha256', $code);
        $aad = $this->aad($requestId, $userId, (int) $row['activation_id']);
        $nonce = random_bytes(12);
        $tag = '';
        $encrypted = openssl_encrypt($code, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA,
            $nonce, $tag, $aad, 16);
        if (!is_string($encrypted) || strlen($tag) !== 16) {
            throw new RuntimeException('Staff outbox encryption unavailable.');
        }
        $insert = $this->db->prepare(
            "INSERT INTO staff_activation_sms_outbox
              (request_id, user_id, activation_id, queued_by_admin_user_id,
               code_hash_snapshot, encrypted_code_b64, nonce_b64, tag_b64)
             VALUES (:request_id, :user_id, :activation_id, :admin_id,
                     :snapshot, :encrypted, :nonce, :tag)"
        );
        $insert->execute([
            'request_id' => $requestId, 'user_id' => $userId,
            'activation_id' => (int) $row['activation_id'], 'admin_id' => $adminId,
            'snapshot' => $snapshot, 'encrypted' => base64_encode($encrypted),
            'nonce' => base64_encode($nonce), 'tag' => base64_encode($tag),
        ]);
        $id = (int) $this->db->lastInsertId();
        $this->audit($adminId, $requestId, 'STAFF_SMS_OUTBOX_STAGED', ['dispatch_id'=>$id]);
        return $id;
    }

    /** Claim once; loss of this receipt parks the job for manual review. */
    public function claimNext(): ?array
    {
        $this->guard();
        if ($this->db->inTransaction()) throw new LogicException('claimNext owns its transaction.');
        $this->db->beginTransaction();
        try {
            $q = $this->db->query(
                "SELECT dispatch_id, request_id, queued_by_admin_user_id
                 FROM staff_activation_sms_outbox
                 WHERE state='PENDING' ORDER BY dispatch_id ASC LIMIT 1 FOR UPDATE"
            );
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                $this->db->commit();
                return null;
            }
            $receipt = bin2hex(random_bytes(16));
            $update = $this->db->prepare(
                "UPDATE staff_activation_sms_outbox
                 SET state='CLAIMED', claim_receipt_hash=:hash, claimed_at=CURRENT_TIMESTAMP,
                     attempt_count=attempt_count+1
                 WHERE dispatch_id=:id AND state='PENDING'"
            );
            $update->execute(['hash'=>hash('sha256', $receipt), 'id'=>(int) $row['dispatch_id']]);
            if ($update->rowCount() !== 1) throw new RuntimeException('Could not claim outbox job.');
            $this->audit((int) $row['queued_by_admin_user_id'], (int) $row['request_id'],
                'STAFF_SMS_OUTBOX_CLAIMED', ['dispatch_id'=>(int) $row['dispatch_id']]);
            $this->db->commit();
            // Never log or persist the receipt plaintext.
            return ['dispatch_id'=>(int) $row['dispatch_id'], 'receipt'=>$receipt];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Test fake-transport ONLY: callable(mobile,code) returns accepted|rejected|unknown.
     * Mark SENDING AND COMMIT before calling it, so repeated calls never transmit
     * twice. Any crash/timeout leaves SENDING for explicit reconciliation.
     */
    public function simulateClaimed(int $id, string $receipt, callable $fakeTransport): string
    {
        $this->guard();
        if ($this->db->inTransaction()) throw new LogicException('simulateClaimed owns its transaction.');
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare(
                "SELECT d.*, u.mobile_number, u.account_status, u.must_change_password,
                        r.request_status, r.created_user_id,
                        t.code_hash, t.consumed_at,
                        (t.expires_at > CURRENT_TIMESTAMP) AS token_valid
                 FROM staff_activation_sms_outbox d
                 JOIN users u ON u.user_id=d.user_id
                 JOIN staff_account_requests r ON r.request_id=d.request_id
                 JOIN staff_activation_tokens t ON t.activation_id=d.activation_id
                 WHERE d.dispatch_id=:id FOR UPDATE"
            );
            $q->execute(['id'=>$id]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || $row['state'] !== 'CLAIMED'
                || !hash_equals((string) $row['claim_receipt_hash'], hash('sha256', $receipt))) {
                throw new DomainException('Dispatch claim is unavailable or already used.');
            }
            if ($row['account_status'] !== 'PENDING' || (int) $row['must_change_password'] !== 1
                || $row['request_status'] !== 'APPROVED'
                || (int) $row['created_user_id'] !== (int) $row['user_id']
                || (int) $row['token_valid'] !== 1 || $row['consumed_at'] !== null
                || !hash_equals((string) $row['code_hash'], (string) $row['code_hash_snapshot'])) {
                throw new DomainException('Activation token or account no longer eligible for SMS.');
            }
            $encrypted = base64_decode((string) $row['encrypted_code_b64'], true);
            $nonce = base64_decode((string) $row['nonce_b64'], true);
            $tag = base64_decode((string) $row['tag_b64'], true);
            if (!is_string($encrypted) || !is_string($nonce) || !is_string($tag)
                || strlen($nonce) !== 12 || strlen($tag) !== 16) {
                throw new RuntimeException('Corrupted encrypted outbox entry.');
            }
            $code = openssl_decrypt($encrypted, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA,
                $nonce, $tag, $this->aad((int) $row['request_id'], (int) $row['user_id'],
                    (int) $row['activation_id']));
            if (!is_string($code) || !hash_equals((string) $row['code_hash_snapshot'], hash('sha256', $code))) {
                throw new DomainException('Outbox decryption or token integrity failed.');
            }
            $update = $this->db->prepare(
                "UPDATE staff_activation_sms_outbox SET state='SENDING', sending_at=CURRENT_TIMESTAMP
                 WHERE dispatch_id=:id AND state='CLAIMED'"
            );
            $update->execute(['id'=>$id]);
            if ($update->rowCount() !== 1) throw new RuntimeException('SMS send claim was lost.');
            $this->audit((int) $row['queued_by_admin_user_id'], (int) $row['request_id'],
                'STAFF_SMS_OUTBOX_SEND_STARTED', ['dispatch_id'=>$id]);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        $outcome = 'unknown';
        try {
            // Code and mobile are transient test-process memory ONLY.
            $value = $fakeTransport((string) $row['mobile_number'], $code);
            if ($value === 'accepted' || $value === 'rejected') $outcome = $value;
        } catch (Throwable $ignored) {
            // Never log transport exception: could contain sensitive request data.
        }
        // Release secrets in our local variables before the next transaction.
        unset($code, $encrypted);
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare(
                "SELECT request_id, user_id, queued_by_admin_user_id, state, claim_receipt_hash
                 FROM staff_activation_sms_outbox WHERE dispatch_id=:id FOR UPDATE"
            );
            $q->execute(['id'=>$id]);
            $now = $q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($now) || $now['state'] !== 'SENDING'
                || !hash_equals((string) $now['claim_receipt_hash'], hash('sha256', $receipt))) {
                throw new RuntimeException('Dispatch outcome needs manual reconciliation.');
            }
            $next = match ($outcome) {
                'accepted' => 'ACCEPTED', 'rejected' => 'REJECTED', default => 'UNKNOWN',
            };
            $u = $this->db->prepare(
                'UPDATE staff_activation_sms_outbox SET state=:state, finished_at=CURRENT_TIMESTAMP
                 WHERE dispatch_id=:id AND state=\'SENDING\''
            );
            $u->execute(['state'=>$next, 'id'=>$id]);
            if ($u->rowCount() !== 1) throw new RuntimeException('Could not finalize SMS outcome.');
            $legacyStatus = $outcome === 'rejected' ? 'FAILED' : 'QUEUED';
            $update = $this->db->prepare(
                'UPDATE staff_account_requests SET sms_delivery_status=:status
                 WHERE request_id=:id AND created_user_id=:uid'
            );
            $update->execute(['status'=>$legacyStatus, 'id'=>(int) $now['request_id'],
                'uid'=>(int) $now['user_id']]);
            $this->audit((int) $now['queued_by_admin_user_id'], (int) $now['request_id'],
                'STAFF_SMS_OUTBOX_OUTCOME', ['dispatch_id'=>$id, 'provider_result'=>$outcome,
                    'handset_delivered'=>false]);
            $this->db->commit();
            return $outcome;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /** Manual-only terminal state for a parked CLAIMED/SENDING job. No resend. */
    public function markUnknownForReconciliation(int $id, int $adminId): void
    {
        $this->guard();
        if ($this->db->inTransaction()) throw new LogicException('Reconciliation owns its transaction.');
        $this->db->beginTransaction();
        try {
            $this->requireActiveAdmin($adminId);
            $q = $this->db->prepare(
                "SELECT request_id, state FROM staff_activation_sms_outbox WHERE dispatch_id=:id FOR UPDATE"
            );
            $q->execute(['id'=>$id]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || !in_array($row['state'], ['CLAIMED', 'SENDING'], true)) {
                throw new DomainException('Only unresolved dispatch can be marked UNKNOWN.');
            }
            $this->db->prepare(
                "UPDATE staff_activation_sms_outbox SET state='UNKNOWN', finished_at=CURRENT_TIMESTAMP
                 WHERE dispatch_id=:id"
            )->execute(['id'=>$id]);
            $this->db->prepare(
                "UPDATE staff_account_requests SET sms_delivery_status='QUEUED'
                 WHERE request_id=:id"
            )->execute(['id'=>(int) $row['request_id']]);
            $this->audit($adminId, (int) $row['request_id'], 'STAFF_SMS_OUTBOX_MANUAL_UNKNOWN',
                ['dispatch_id'=>$id, 'needs_provider_reconciliation'=>true]);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function requireActiveAdmin(int $id): void
    {
        $q = $this->db->prepare(
            "SELECT u.user_id FROM users u JOIN administrators a ON a.user_id=u.user_id
             WHERE u.user_id=:id AND u.role='ADMIN' AND u.account_status='ACTIVE'
             LIMIT 1 FOR UPDATE"
        );
        $q->execute(['id'=>$id]);
        if ($q->fetchColumn() === false) throw new DomainException('Active CEA Admin required.');
    }

    private function audit(int $admin, int $request, string $event, array $details): void
    {
        $q = $this->db->prepare(
            "INSERT INTO audit_logs (actor_user_id,action_type,entity_type,entity_id,details)
             VALUES (:admin,:event,'STAFF_ACCOUNT_REQUEST',:request,:details)"
        );
        $q->execute(['admin'=>$admin, 'event'=>$event, 'request'=>$request,
            'details'=>json_encode($details, JSON_THROW_ON_ERROR)]);
    }

    private function aad(int $requestId, int $userId, int $tokenId): string
    {
        return 'EcoLotStaffSmsOutboxV1|' . $requestId . '|' . $userId . '|' . $tokenId;
    }
}
