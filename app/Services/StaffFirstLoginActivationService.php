<?php
declare(strict_types=1);

/**
 * Phase 4J: redeem an approved invitation and set the initial password.
 * Legacy activate() is disposable-test-only. activateWithAcceptedSms() requires
 * a matching ACCEPTED outbox message, and never initiates SMS itself.
 * HTTP environment/CSRF/rate limits are enforced by StaffActivationController.
 */
final class StaffFirstLoginActivationService
{
    private const MAX_ATTEMPTS = 5;
    private const GENERIC_FAILURE = 'Activation could not be completed. Check your details or contact an administrator.';
    private PDO $db;

    public function __construct(?PDO $connection = null)
    {
        $this->db = $connection ?? Database::connection();
    }

    /**
     * Test-only first-login password setup for the original Phase 4B fixtures.
     * The activation code is not logged or persisted, and must not enter PHP sessions.
     *
     * @return array{user_id:int,role:string}
     */
    public function activate(string $mobile, string $activationCode, string $newPassword): array
    {
        // Legacy Phase 4B entry point is for isolated integration tests ONLY.
        // It does not attest that an activation SMS was accepted by the provider.
        $database = $this->db->query('SELECT DATABASE()')->fetchColumn();
        if (!is_string($database) || preg_match('/^ecolot_test_[a-z0-9_]+$/D', $database) !== 1) {
            throw new DomainException('Legacy activation requires a disposable test database.');
        }
        return $this->activateInternal($mobile, $activationCode, $newPassword, false);
    }

    /**
     * Production-candidate redemption: require an ACCEPTED SMS outbox entry
     * tied to the SAME unconsumed token and code hash. A provider response is
     * not proof of handset delivery; presenting the code proves possession.
     * Caller must enforce HTTP CSRF, HTTPS, rate limits and DB binding.
     * @return array{user_id:int,role:string}
     */
    public function activateWithAcceptedSms(string $mobile, string $activationCode, string $newPassword): array
    {
        return $this->activateInternal($mobile, $activationCode, $newPassword, true);
    }

    /** @return array{user_id:int,role:string} */
    private function activateInternal(
        string $mobile,
        string $activationCode,
        string $newPassword,
        bool $requireAcceptedSms
    ): array {
        $normalizedMobile = MobileNumber::normalize($mobile);
        $code = strtolower(trim($activationCode));
        if ($normalizedMobile === null || preg_match('/^[0-9a-f]{32}$/D', $code) !== 1) {
            throw new DomainException(self::GENERIC_FAILURE);
        }
        // At least 12 Unicode characters; cap both characters and bytes for password_hash.
        $characters = function_exists('mb_strlen') ? mb_strlen($newPassword, 'UTF-8') : strlen($newPassword);
        if ($characters < 12 || $characters > 128 || strlen($newPassword) > 255
            || preg_match('//u', $newPassword) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $newPassword) === 1
            || hash_equals($code, strtolower($newPassword))
            || hash_equals($normalizedMobile, $newPassword)) {
            throw new InvalidArgumentException('Use a different, strong password of 12–128 characters.');
        }
        if ($this->db->inTransaction()) {
            throw new LogicException('Staff activation requires its own transaction.');
        }

        $this->db->beginTransaction();
        try {
            // Lock the token and account together; a racing second activation must fail.
            $statement = $this->db->prepare(
                "SELECT t.activation_id, t.code_hash, t.attempt_count, t.consumed_at,
                        (t.expires_at > CURRENT_TIMESTAMP) AS not_expired,
                        u.user_id, u.role
                 FROM users u
                 INNER JOIN staff_activation_tokens t ON t.user_id = u.user_id
                 INNER JOIN staff_account_requests r ON r.request_id = t.request_id
                 WHERE u.mobile_number = :mobile AND u.account_status = 'PENDING'
                   AND u.must_change_password = 1
                   AND u.role IN ('MUNICIPAL_OFFICER', 'COLLECTOR')
                   AND r.request_status = 'APPROVED'
                   AND r.created_user_id = u.user_id
                 LIMIT 1 FOR UPDATE"
            );
            $statement->execute(['mobile' => $normalizedMobile]);
            $account = $statement->fetch(PDO::FETCH_ASSOC);
            if ($account === false
                || $account['consumed_at'] !== null
                || (int) $account['not_expired'] !== 1
                || (int) $account['attempt_count'] >= self::MAX_ATTEMPTS) {
                throw new DomainException(self::GENERIC_FAILURE);
            }

            if ($requireAcceptedSms) {
                // The selected token is row-locked. Do not allow activation
                // when the provider rejected, timed out, or never attempted SMS.
                $delivery = $this->db->prepare(
                    "SELECT dispatch_id FROM staff_activation_sms_outbox
                     WHERE activation_id = :activation_id AND user_id = :user_id
                       AND code_hash_snapshot = :code_hash AND state = 'ACCEPTED'
                     LIMIT 1 FOR UPDATE"
                );
                $delivery->execute([
                    'activation_id' => (int) $account['activation_id'],
                    'user_id' => (int) $account['user_id'],
                    'code_hash' => (string) $account['code_hash'],
                ]);
                if ($delivery->fetchColumn() === false) {
                    throw new DomainException(self::GENERIC_FAILURE);
                }
            }

            $expected = (string) $account['code_hash'];
            if (!hash_equals($expected, hash('sha256', $code))) {
                // Deliberately commit a failed attempt: rolling back would undo the lockout.
                $fail = $this->db->prepare(
                    'UPDATE staff_activation_tokens SET attempt_count = attempt_count + 1
                     WHERE activation_id = :id AND consumed_at IS NULL'
                );
                $fail->execute(['id' => (int) $account['activation_id']]);
                if ($fail->rowCount() !== 1) {
                    throw new RuntimeException('Activation attempt could not be recorded.');
                }
                $this->db->commit();
                throw new DomainException(self::GENERIC_FAILURE);
            }

            // Prefer Argon2id when available. Bcrypt silently truncates at
            // 72 bytes, so never accept a longer password on fallback.
            $algorithm = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
            if ($algorithm === PASSWORD_DEFAULT && strlen($newPassword) > 72) {
                throw new InvalidArgumentException('Password is too long for this server. Use at most 72 UTF-8 bytes.');
            }
            $newHash = password_hash($newPassword, $algorithm);
            if ($newHash === false) {
                throw new RuntimeException('Password could not be secured.');
            }
            $update = $this->db->prepare(
                "UPDATE users
                 SET password_hash = :password_hash, account_status = 'ACTIVE',
                     must_change_password = 0
                 WHERE user_id = :user_id AND account_status = 'PENDING'
                   AND must_change_password = 1
                   AND role IN ('MUNICIPAL_OFFICER', 'COLLECTOR')"
            );
            $update->execute([
                'password_hash' => $newHash,
                'user_id' => (int) $account['user_id'],
            ]);
            if ($update->rowCount() !== 1) {
                throw new DomainException(self::GENERIC_FAILURE);
            }

            $consume = $this->db->prepare(
                'UPDATE staff_activation_tokens
                 SET consumed_at = CURRENT_TIMESTAMP
                 WHERE activation_id = :id AND consumed_at IS NULL
                   AND expires_at > CURRENT_TIMESTAMP
                   AND attempt_count < :max_attempts'
            );
            $consume->execute([
                'id' => (int) $account['activation_id'],
                'max_attempts' => self::MAX_ATTEMPTS,
            ]);
            if ($consume->rowCount() !== 1) {
                throw new DomainException(self::GENERIC_FAILURE);
            }

            // Audit is transactional: failure must roll back password, status and token use.
            $audit = $this->db->prepare(
                'INSERT INTO audit_logs (actor_user_id, action_type, entity_type, entity_id, details)
                 VALUES (:user_id, :action_type, :entity_type, :entity_id, :details)'
            );
            $audit->execute([
                'user_id' => (int) $account['user_id'],
                'action_type' => 'STAFF_ACCOUNT_ACTIVATED',
                'entity_type' => 'USER',
                'entity_id' => (int) $account['user_id'],
                'details' => json_encode(['method' => 'one_time_staff_activation'], JSON_THROW_ON_ERROR),
            ]);
            $this->db->commit();
            return ['user_id' => (int) $account['user_id'], 'role' => (string) $account['role']];
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }
}
