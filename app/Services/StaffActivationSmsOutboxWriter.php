<?php
declare(strict_types=1);

/**
 * Phase 4H: production-candidate encrypted outbox STAGING ONLY.
 * No transport/dispatcher or public route is implemented here.
 * Caller owns the exact same PDO transaction as staff provisioning.
 * Never expose the transient activation code to HTML, logs, or audit details.
 */
final class StaffActivationSmsOutboxWriter
{
    private string $key;

    public function __construct(private PDO $db, string $base64Key)
    {
        if (!function_exists('openssl_encrypt')) {
            throw new RuntimeException('PHP OpenSSL is required for staff SMS outbox.');
        }
        $decoded = base64_decode($base64Key, true);
        if (!is_string($decoded) || strlen($decoded) !== 32) {
            throw new InvalidArgumentException('A 32-byte base64 encryption key is required.');
        }
        $this->key = $decoded;
    }

    /** Stage exactly one verified activation inside the caller's transaction. */
    public function stageWithinTransaction(int $requestId, int $userId, int $adminId, string $code): int
    {
        if (!$this->db->inTransaction()) {
            throw new LogicException('Outbox staging requires the existing account transaction.');
        }
        if ($requestId <= 0 || $userId <= 0 || $adminId <= 0
            || preg_match('/^[0-9a-f]{32}$/D', $code) !== 1) {
            throw new InvalidArgumentException('Invalid activation outbox staging input.');
        }

        $check = $this->db->prepare(
            "SELECT r.request_id, r.request_status, r.created_user_id, r.sms_delivery_status,
                    u.account_status, u.must_change_password, u.role,
                    t.activation_id, t.code_hash, t.consumed_at,
                    (t.expires_at > CURRENT_TIMESTAMP) AS token_valid
             FROM staff_account_requests r
             JOIN users u ON u.user_id = r.created_user_id
             JOIN staff_activation_tokens t ON t.request_id = r.request_id
                                        AND t.user_id = u.user_id
             WHERE r.request_id = :request_id FOR UPDATE"
        );
        $check->execute(['request_id' => $requestId]);
        $r = $check->fetch(PDO::FETCH_ASSOC);
        if (!is_array($r) || (int) $r['created_user_id'] !== $userId
            || $r['request_status'] !== 'APPROVED' || $r['account_status'] !== 'PENDING'
            || (int) $r['must_change_password'] !== 1
            || !in_array($r['role'], ['MUNICIPAL_OFFICER', 'COLLECTOR'], true)
            || $r['sms_delivery_status'] !== 'NOT_QUEUED'
            || (int) $r['token_valid'] !== 1 || $r['consumed_at'] !== null
            || !hash_equals((string) $r['code_hash'], hash('sha256', $code))) {
            throw new DomainException('Approved pending staff token is not eligible for SMS staging.');
        }

        $activeAdmin = $this->db->prepare(
            "SELECT u.user_id FROM users u JOIN administrators a ON a.user_id=u.user_id
             WHERE u.user_id=:id AND u.role='ADMIN' AND u.account_status='ACTIVE'
             LIMIT 1 FOR UPDATE"
        );
        $activeAdmin->execute(['id' => $adminId]);
        if ($activeAdmin->fetchColumn() === false) {
            throw new DomainException('Active administrator required to stage staff SMS.');
        }
        $auditCheck = $this->db->prepare(
            "SELECT COUNT(*) FROM audit_logs
             WHERE entity_type='STAFF_ACCOUNT_REQUEST' AND entity_id=:request_id
               AND action_type='STAFF_REQUEST_PROVISIONED' AND actor_user_id=:admin_id"
        );
        $auditCheck->execute(['request_id' => $requestId, 'admin_id' => $adminId]);
        if ((int) $auditCheck->fetchColumn() !== 1) {
            throw new DomainException('Matching account provisioning audit event required.');
        }
        $prior = $this->db->prepare(
            'SELECT COUNT(*) FROM staff_activation_sms_outbox WHERE request_id=:request_id'
        );
        $prior->execute(['request_id' => $requestId]);
        if ((int) $prior->fetchColumn() !== 0) {
            throw new DomainException('An SMS outbox entry already exists for this request.');
        }

        // AAD matches the earlier tested Phase 4E-C outbox decryption contract.
        $aad = 'EcoLotStaffSmsOutboxV1|' . $requestId . '|' . $userId . '|'
            . (int) $r['activation_id'];
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($code, 'aes-256-gcm', $this->key,
            OPENSSL_RAW_DATA, $nonce, $tag, $aad, 16);
        if (!is_string($ciphertext) || strlen($tag) !== 16) {
            throw new RuntimeException('Could not encrypt staff activation SMS payload.');
        }
        $insert = $this->db->prepare(
            'INSERT INTO staff_activation_sms_outbox
                (request_id, user_id, activation_id, queued_by_admin_user_id,
                 code_hash_snapshot, encrypted_code_b64, nonce_b64, tag_b64)
             VALUES
                (:request_id, :user_id, :activation_id, :admin_id,
                 :hash, :ciphertext, :nonce, :tag)'
        );
        $insert->execute([
            'request_id' => $requestId,
            'user_id' => $userId,
            'activation_id' => (int) $r['activation_id'],
            'admin_id' => $adminId,
            'hash' => hash('sha256', $code),
            'ciphertext' => base64_encode($ciphertext),
            'nonce' => base64_encode($nonce),
            'tag' => base64_encode($tag),
        ]);
        $dispatchId = (int) $this->db->lastInsertId();
        if ($dispatchId <= 0) {
            throw new RuntimeException('Outbox ID not assigned.');
        }
        $audit = $this->db->prepare(
            "INSERT INTO audit_logs (actor_user_id,action_type,entity_type,entity_id,details)
             VALUES (:admin, 'STAFF_SMS_OUTBOX_STAGED', 'STAFF_ACCOUNT_REQUEST', :request_id, :details)"
        );
        $audit->execute([
            'admin' => $adminId,
            'request_id' => $requestId,
            'details' => json_encode(['dispatch_id' => $dispatchId], JSON_THROW_ON_ERROR),
        ]);
        return $dispatchId;
    }
}
