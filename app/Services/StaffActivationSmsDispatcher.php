<?php
declare(strict_types=1);

/**
 * Phase 4I candidate: single-attempt, durable SMS dispatch for the Phase 4H outbox.
 * CLI one-job worker available; OFF by default. No automatic retries.
 *
 * A SENDING row whose owner crashes MUST be reconciled manually; a new call never
 * claims it again. Provider acceptance is not proof of delivery to a handset.
 */
final class StaffActivationSmsDispatcher
{
    private string $key;

    public function __construct(private PDO $db, string $base64EncryptionKey)
    {
        if (!function_exists('openssl_decrypt')) {
            throw new RuntimeException('PHP OpenSSL is required for encrypted staff SMS dispatch.');
        }
        $key = base64_decode($base64EncryptionKey, true);
        if (!is_string($key) || strlen($key) !== 32) {
            throw new InvalidArgumentException('A 32-byte base64 outbox encryption key is required.');
        }
        $this->key = $key;
    }

    /**
     * Attempt at most one PENDING job. A provided fake transport is allowed ONLY in
     * an explicitly opted-in disposable test DB and receives (mobile, activationCode).
     * Its outcome must be exactly accepted|rejected|unknown. A thrown exception is
     * always UNKNOWN; never infer a definitive rejection from a timeout.
     *
     * Without a fake transport, the existing Notify.lk gateway is used, but only
     * after multiple explicit production switches and exact DB binding are verified.
     * A real gateway exception is always UNKNOWN.
     *
     * @param ?callable(string,string):string $fakeTransport
     * @return ?array{dispatch_id:int,state:string,provider_accepted:bool,handset_delivered:bool}
     */
    public function dispatchNext(?callable $fakeTransport = null): ?array
    {
        $this->requireEnabled($fakeTransport !== null);
        if ($this->db->inTransaction()) {
            throw new LogicException('SMS dispatcher must own its transaction.');
        }

        // Phase A: claim and mark SENDING durably BEFORE touching the provider.
        // Crash at any later point can never cause an automatic duplicate send.
        $this->db->beginTransaction();
        try {
            $q = $this->db->query(
                "SELECT d.*, u.mobile_number, u.account_status, u.must_change_password, u.role,
                        r.request_status, r.created_user_id, r.sms_delivery_status,
                        r.mobile_number AS request_mobile_number,
                        reviewer.role AS reviewer_role,
                        reviewer.account_status AS reviewer_status,
                        t.code_hash, t.consumed_at,
                        (t.expires_at > CURRENT_TIMESTAMP) AS token_valid
                 FROM staff_activation_sms_outbox d
                 JOIN users u ON u.user_id=d.user_id
                 JOIN administrators a ON a.user_id=d.queued_by_admin_user_id
                 JOIN users reviewer ON reviewer.user_id=a.user_id
                 JOIN staff_account_requests r ON r.request_id=d.request_id
                 JOIN staff_activation_tokens t ON t.activation_id=d.activation_id
                       AND t.user_id=d.user_id AND t.request_id=d.request_id
                 WHERE d.state='PENDING'
                 ORDER BY d.dispatch_id ASC LIMIT 1 FOR UPDATE"
            );
            $job = $q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($job)) {
                $this->db->commit();
                return null;
            }
            $id = (int) $job['dispatch_id'];
            $requestId = (int) $job['request_id'];
            $adminId = (int) $job['queued_by_admin_user_id'];
            $mobile = MobileNumber::normalize((string) $job['mobile_number']);

            $eligible = $job['request_status'] === 'APPROVED'
                && (int) $job['created_user_id'] === (int) $job['user_id']
                && $job['account_status'] === 'PENDING'
                && (int) $job['must_change_password'] === 1
                && in_array($job['role'], ['MUNICIPAL_OFFICER', 'COLLECTOR'], true)
                && $job['reviewer_role'] === 'ADMIN'
                && $job['reviewer_status'] === 'ACTIVE'
                && $mobile === MobileNumber::normalize((string) $job['request_mobile_number'])
                && $job['sms_delivery_status'] === 'NOT_QUEUED'
                && (int) $job['token_valid'] === 1
                && $job['consumed_at'] === null
                && hash_equals((string) $job['code_hash'], (string) $job['code_hash_snapshot'])
                && $mobile !== null;

            if (!$eligible) {
                $u = $this->db->prepare(
                    "UPDATE staff_activation_sms_outbox
                     SET state='CANCELLED', finished_at=CURRENT_TIMESTAMP
                     WHERE dispatch_id=:id AND state='PENDING'"
                );
                $u->execute(['id' => $id]);
                if ($u->rowCount() !== 1) {
                    throw new RuntimeException('Could not cancel ineligible dispatch.');
                }
                $this->db->prepare(
                    "UPDATE staff_account_requests SET sms_delivery_status='FAILED'
                     WHERE request_id=:id AND created_user_id=:uid"
                )->execute(['id' => $requestId, 'uid' => (int) $job['user_id']]);
                $this->audit($adminId, $requestId, 'STAFF_SMS_OUTBOX_CANCELLED',
                    ['dispatch_id' => $id, 'reason' => 'not_eligible']);
                $this->db->commit();
                return ['dispatch_id' => $id, 'state' => 'CANCELLED',
                    'provider_accepted' => false, 'handset_delivered' => false];
            }

            // Decrypt exactly once while locked; never persist plaintext code.
            $encrypted = base64_decode((string) $job['encrypted_code_b64'], true);
            $nonce = base64_decode((string) $job['nonce_b64'], true);
            $tag = base64_decode((string) $job['tag_b64'], true);
            if (!is_string($encrypted) || !is_string($nonce) || !is_string($tag)
                || strlen($nonce) !== 12 || strlen($tag) !== 16) {
                throw new DomainException('Staff SMS outbox ciphertext is invalid; manual review required.');
            }
            $aad = 'EcoLotStaffSmsOutboxV1|' . $requestId . '|' . (int) $job['user_id']
                . '|' . (int) $job['activation_id'];
            $code = openssl_decrypt($encrypted, 'aes-256-gcm', $this->key,
                OPENSSL_RAW_DATA, $nonce, $tag, $aad);
            if (!is_string($code)
                || preg_match('/^[0-9a-f]{32}$/D', $code) !== 1
                || !hash_equals((string) $job['code_hash_snapshot'], hash('sha256', $code))) {
                throw new DomainException('Staff SMS outbox integrity check failed; no message sent.');
            }
            $receipt = bin2hex(random_bytes(16));
            $receiptHash = hash('sha256', $receipt);
            $u = $this->db->prepare(
                "UPDATE staff_activation_sms_outbox
                 SET state='SENDING', claim_receipt_hash=:hash,
                     claimed_at=CURRENT_TIMESTAMP, sending_at=CURRENT_TIMESTAMP,
                     attempt_count=attempt_count+1
                 WHERE dispatch_id=:id AND state='PENDING'"
            );
            $u->execute(['hash' => $receiptHash, 'id' => $id]);
            if ($u->rowCount() !== 1) {
                throw new RuntimeException('SMS dispatch claim was lost.');
            }
            $this->audit($adminId, $requestId, 'STAFF_SMS_OUTBOX_SEND_STARTED',
                ['dispatch_id' => $id]);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }

        // Phase B: provider I/O OUTSIDE any DB transaction, at most once.
        // No retries, even for network failure, exceptions or unknown responses.
        $outcome = 'unknown';
        try {
            if ($fakeTransport !== null) {
                $value = $fakeTransport($mobile, $code);
                if (in_array($value, ['accepted', 'rejected', 'unknown'], true)) {
                    $outcome = $value;
                }
            } else {
                (new StaffActivationSmsGateway())->sendActivationCode($mobile, $code);
                $outcome = 'accepted';
            }
        } catch (Throwable $ignored) {
            // Provider may have accepted. Never log an exception containing SMS/PII.
            $outcome = 'unknown';
        }
        unset($code, $encrypted, $nonce, $tag, $receipt);

        // Phase C: record an outcome without creating any retryable PENDING state.
        // If this write fails, SENDING remains parked for manual reconciliation.
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare(
                'SELECT state, claim_receipt_hash, user_id
                 FROM staff_activation_sms_outbox WHERE dispatch_id=:id FOR UPDATE'
            );
            $q->execute(['id' => $id]);
            $current = $q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($current) || $current['state'] !== 'SENDING'
                || !hash_equals((string) $current['claim_receipt_hash'], $receiptHash)) {
                throw new RuntimeException('Dispatch needs manual reconciliation after provider attempt.');
            }
            $state = match ($outcome) {
                'accepted' => 'ACCEPTED',
                'rejected' => 'REJECTED',
                default => 'UNKNOWN',
            };
            $u = $this->db->prepare(
                'UPDATE staff_activation_sms_outbox
                 SET state=:state, finished_at=CURRENT_TIMESTAMP
                 WHERE dispatch_id=:id AND state=\'SENDING\''
            );
            $u->execute(['state' => $state, 'id' => $id]);
            if ($u->rowCount() !== 1) {
                throw new RuntimeException('Failed to finalize SMS dispatch.');
            }
            // Existing UI field models the request's delivery workflow, not handset receipt.
            $legacy = $outcome === 'rejected' ? 'FAILED' : 'QUEUED';
            $this->db->prepare(
                'UPDATE staff_account_requests SET sms_delivery_status=:status
                 WHERE request_id=:id AND created_user_id=:uid'
            )->execute(['status' => $legacy, 'id' => $requestId,
                'uid' => (int) $current['user_id']]);
            $this->audit($adminId, $requestId, 'STAFF_SMS_OUTBOX_OUTCOME', [
                'dispatch_id' => $id,
                'provider_result' => $outcome,
                'handset_delivered' => false,
            ]);
            $this->db->commit();
            return ['dispatch_id' => $id, 'state' => $state,
                'provider_accepted' => $outcome === 'accepted', 'handset_delivered' => false];
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    private function requireEnabled(bool $fake): void
    {
        $expected = getenv('ECOLOT_STAFF_ONBOARDING_DB');
        if (!is_string($expected) || preg_match('/^[A-Za-z0-9_]+$/D', $expected) !== 1) {
            throw new DomainException('Explicit staff onboarding database binding required.');
        }
        $current = $this->db->query('SELECT DATABASE()')->fetchColumn();
        if (!is_string($current) || !hash_equals($expected, $current)) {
            throw new DomainException('Staff SMS dispatch database binding mismatch.');
        }
        if ($fake) {
            if (getenv('ECOLOT_STAFF_DISPATCH_FAKE_TEST') !== '1'
                || preg_match('/^ecolot_test_[a-z0-9_]+$/D', $current) !== 1
                || getenv('ECOLOT_STAFF_DISPATCH_SEND') === '1') {
                throw new DomainException('Fake SMS dispatch requires isolated disposable test database.');
            }
        } else {
            StaffActivationLiveDispatchGuard::requireEnvironment();
            StaffActivationLiveDispatchGuard::requireDatabase($this->db);
            if ((int)$this->db->query("SELECT COALESCE(IS_USED_LOCK('ecolot_lk_staff_sms_worker_v1')=CONNECTION_ID(),0)")->fetchColumn() !== 1) {
                throw new DomainException('Live dispatcher requires the worker lock on this connection.');
            }
            $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 2);
            StaffActivationLiveDispatchGuard::requireProvider(require $root . '/config/sms.php');
        }
    }

    private function audit(int $adminId, int $requestId, string $event, array $details): void
    {
        $q = $this->db->prepare(
            "INSERT INTO audit_logs (actor_user_id,action_type,entity_type,entity_id,details)
             VALUES (:admin,:event,'STAFF_ACCOUNT_REQUEST',:request_id,:details)"
        );
        $q->execute([
            'admin' => $adminId, 'event' => $event, 'request_id' => $requestId,
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
        ]);
    }
}
