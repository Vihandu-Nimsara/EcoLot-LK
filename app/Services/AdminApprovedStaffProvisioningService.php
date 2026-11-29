<?php
declare(strict_types=1);

/**
 * Phase 4A: create an UNUSABLE (PENDING) staff account from a VERIFIED, APPROVED request.
 * No SMS delivery, login activation or route/UI is connected in this phase.
 * Do not replace this with AdminStaffService::createStaff(), which creates ACTIVE users.
 */
final class AdminApprovedStaffProvisioningService
{
    private PDO $db;

    private const STAFF_TABLES = [
        'MUNICIPAL_OFFICER' => 'municipal_officers',
        'COLLECTOR' => 'collectors',
    ];

    public function __construct(?PDO $connection = null)
    {
        $this->db = $connection ?? Database::connection();
    }

    /**
     * @return array{user_id:int,request_id:int,role:string,activation_code:string,expires_at:string}
     * The caller receives a ONE-TIME secret and MUST NOT log or render it to Admin HTML.
     * This legacy API is restricted to disposable databases; never use it in production.
     */
    public function provision(int $requestId, int $adminId): array
    {
        // Legacy plaintext-code API is retained only for isolated regression tests.
        // The atomic encrypted staging method is the only supported rollout path.
        $database = $this->db->query('SELECT DATABASE()')->fetchColumn();
        if (!is_string($database) || preg_match('/^ecolot_test_[a-z0-9_]+$/D', $database) !== 1) {
            throw new DomainException('Legacy staff provisioning requires a disposable test database.');
        }
        if ($requestId <= 0 || $adminId <= 0) {
            throw new InvalidArgumentException('Invalid request or administrator.');
        }
        if ($this->db->inTransaction()) {
            throw new LogicException('Staff provisioning requires its own transaction.');
        }
        $this->db->beginTransaction();
        try {
            $created = $this->provisionInsideTransaction($requestId, $adminId);
            $this->db->commit();
            return $created;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    /**
     * INTERNAL TEST SEAM ONLY. Caller owns transaction; never commits here.
     * NEVER wire this to a production controller. The existing provision() API
     * remains unchanged; real rollout needs a separately reviewed promotion.
     */
    public function provisionWithinAtomicTestTransaction(int $requestId, int $adminId): array
    {
        if (getenv('ECOLOT_STAFF_ATOMIC_TEST') !== '1') {
            throw new DomainException('Atomic staff staging is disabled by default.');
        }
        $name = $this->db->query('SELECT DATABASE()')->fetchColumn();
        if (!is_string($name) || preg_match('/^ecolot_test_[a-z0-9_]+$/D', $name) !== 1) {
            throw new DomainException('Atomic staff staging requires a disposable test database.');
        }
        if (!$this->db->inTransaction()) {
            throw new LogicException('Atomic staff staging requires a caller-owned transaction.');
        }
        return $this->provisionInsideTransaction($requestId, $adminId);
    }


    /**
     * Stage a verified staff account and encrypted SMS job
     * in one transaction. No network delivery or activation here.
     *
     * Disabled by default AND restricted to an explicitly named database.
     * This is not a general-purpose account creation API; production rollout
     * still needs reviewed migrations, key operations and dispatcher.
     *
     * @return array{request_id:int,user_id:int,role:string,dispatch_id:int}
     */
    public function stageApprovedWithEncryptedSms(
        int $requestId,
        int $adminId,
        string $base64EncryptionKey,
        bool $live = false
    ): array {
        if (getenv('ECOLOT_STAFF_ONBOARDING_STAGE') !== '1') {
            throw new DomainException('Staff onboarding atomic staging is disabled.');
        }
        $allowedDatabase = getenv('ECOLOT_STAFF_ONBOARDING_DB');
        if (!is_string($allowedDatabase)
            || preg_match('/^[A-Za-z0-9_]+$/D', $allowedDatabase) !== 1) {
            throw new DomainException('An explicit onboarding database must be configured.');
        }
        // Test callers retain their existing contract. Live mode requires independent gates.
        if ($live) {
            $configuredKey = StaffLiveProvisioningGuard::requireEnvironment();
            if (!hash_equals($configuredKey, $base64EncryptionKey)) {
                throw new DomainException('Live staging key mismatch.');
            }
            StaffLiveProvisioningGuard::requireDatabase($this->db);
        } elseif (preg_match('/^ecolot_test_[a-z0-9_]+$/D', $allowedDatabase) !== 1) {
            throw new DomainException('Phase 4K-A requires a disposable test database.');
        }
        $actualDatabase = $this->db->query('SELECT DATABASE()')->fetchColumn();
        if (!is_string($actualDatabase) || !hash_equals($allowedDatabase, $actualDatabase)) {
            throw new DomainException('Staff onboarding database mismatch.');
        }
        if ($requestId <= 0 || $adminId <= 0) {
            throw new InvalidArgumentException('Invalid request or administrator.');
        }
        if ($this->db->inTransaction()) {
            throw new LogicException('Atomic staging owns its database transaction.');
        }
        // Validate encryption key before any database mutation.
        $outbox = new StaffActivationSmsOutboxWriter($this->db, $base64EncryptionKey);
        $this->db->beginTransaction();
        try {
            $created = $this->provisionInsideTransaction($requestId, $adminId);
            $dispatchId = $outbox->stageWithinTransaction(
                $requestId,
                (int) $created['user_id'],
                $adminId,
                (string) $created['activation_code']
            );
            // Do not return the one-time credential to Admin UI or logs.
            unset($created['activation_code']);
            $this->db->commit();
            return [
                'request_id' => $requestId,
                'user_id' => (int) $created['user_id'],
                'role' => (string) $created['role'],
                'dispatch_id' => $dispatchId,
            ];
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    /** Validate, create PENDING user/profile, token, request link and audit in the active transaction. */
    private function provisionInsideTransaction(int $requestId, int $adminId): array
    {
        if ($requestId <= 0 || $adminId <= 0 || !$this->db->inTransaction()) {
            throw new LogicException('Invalid or missing provisioning transaction.');
        }
        // High-entropy, one-use activation credential. Only its hash is stored.
        $activationCode = bin2hex(random_bytes(16));
        $activationHash = hash('sha256', $activationCode);
        // Login must remain impossible until activation. Discard the random password.
        $unusablePasswordHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
        if ($unusablePasswordHash === false) {
            throw new RuntimeException('Failed to prepare account password.');
        }

        $admin = $this->db->prepare(
            "SELECT u.user_id FROM users u
             INNER JOIN administrators a ON a.user_id = u.user_id
             WHERE u.user_id = :admin_id AND u.role = 'ADMIN'
               AND u.account_status = 'ACTIVE' LIMIT 1 FOR UPDATE"
        );
        $admin->execute(['admin_id' => $adminId]);
        if ($admin->fetchColumn() === false) {
            throw new DomainException('An active CEA administrator account is required.');
        }

        // Serialize concurrent provisioning of the same application.
        $lock = $this->db->prepare(
            'SELECT request_id, full_name, email, mobile_number, requested_role,
                    request_status, reviewed_by_admin_user_id, reviewed_at, review_note,
                    created_user_id
             FROM staff_account_requests
             WHERE request_id = :request_id FOR UPDATE'
        );
        $lock->execute(['request_id' => $requestId]);
        $request = $lock->fetch(PDO::FETCH_ASSOC);
        if ($request === false) {
            throw new DomainException('Staff request not found.');
        }
        if ($request['request_status'] !== 'APPROVED'
            || $request['reviewed_by_admin_user_id'] === null
            || $request['reviewed_at'] === null
            || $request['created_user_id'] !== null
            || trim((string) $request['review_note']) === '') {
            throw new DomainException('Only verified, approved, unprovisioned requests can create staff accounts.');
        }

        // Require the matching audit event from Phase 3, not a manually edited DB status.
        $approved = $this->db->prepare(
            "SELECT audit_id FROM audit_logs
             WHERE entity_type = 'STAFF_ACCOUNT_REQUEST'
               AND entity_id = :request_id
               AND action_type = 'STAFF_REQUEST_APPROVED'
               AND actor_user_id = :review_admin_id
             LIMIT 1"
        );
        $approved->execute([
            'request_id' => $requestId,
            'review_admin_id' => (int) $request['reviewed_by_admin_user_id'],
        ]);
        if ($approved->fetchColumn() === false) {
            throw new DomainException('Official review audit record is missing; provisioning blocked.');
        }

        $role = (string) $request['requested_role'];
        if (!isset(self::STAFF_TABLES[$role])) {
            throw new DomainException('Unsupported staff role.');
        }
        $name = trim((string) $request['full_name']);
        $email = strtolower(trim((string) $request['email']));
        $mobile = MobileNumber::normalize((string) $request['mobile_number']);
        $nameLength = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
        if ($name === '' || $nameLength > 120 || preg_match('//u', $name) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $name) === 1
            || strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || $mobile === null) {
            throw new DomainException('Applicant data is no longer valid for account provisioning.');
        }

        // Fail closed. An existing account should be reconciled manually, not reassigned.
        $existing = $this->db->prepare(
            'SELECT user_id FROM users
             WHERE mobile_number = :mobile OR email = :email LIMIT 1 FOR UPDATE'
        );
        $existing->execute(['mobile' => $mobile, 'email' => $email]);
        if ($existing->fetchColumn() !== false) {
            throw new DomainException('The applicant mobile or email already belongs to an account. Reconcile manually.');
        }

        $insert = $this->db->prepare(
            "INSERT INTO users
              (full_name, mobile_number, email, password_hash, role,
               account_status, must_change_password, created_by_admin_user_id)
             VALUES
              (:name, :mobile, :email, :password_hash, :role,
               'PENDING', 1, :admin_id)"
        );
        $insert->execute([
            'name' => $name,
            'mobile' => $mobile,
            'email' => $email,
            'password_hash' => $unusablePasswordHash,
            'role' => $role,
            'admin_id' => $adminId,
        ]);
        $userId = (int) $this->db->lastInsertId();
        if ($userId <= 0) {
            throw new RuntimeException('New user ID was not assigned.');
        }

        // Whitelist-derived profile table only.
        $table = self::STAFF_TABLES[$role];
        $profile = $this->db->prepare("INSERT INTO `{$table}` (user_id) VALUES (:user_id)");
        $profile->execute(['user_id' => $userId]);

        $activation = $this->db->prepare(
            'INSERT INTO staff_activation_tokens
              (request_id, user_id, code_hash, expires_at)
             VALUES (:request_id, :user_id, :code_hash,
                     DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 24 HOUR))'
        );
        $activation->execute([
            'request_id' => $requestId,
            'user_id' => $userId,
            'code_hash' => $activationHash,
        ]);

        $link = $this->db->prepare(
            "UPDATE staff_account_requests
             SET created_user_id = :user_id
             WHERE request_id = :request_id AND request_status = 'APPROVED'
               AND created_user_id IS NULL"
        );
        $link->execute(['user_id' => $userId, 'request_id' => $requestId]);
        if ($link->rowCount() !== 1) {
            throw new DomainException('Request was provisioned elsewhere.');
        }

        $audit = $this->db->prepare(
            'INSERT INTO audit_logs (actor_user_id, action_type, entity_type, entity_id, details)
             VALUES (:admin_id, :action_type, :entity_type, :request_id, :details)'
        );
        $audit->execute([
            'admin_id' => $adminId,
            'action_type' => 'STAFF_REQUEST_PROVISIONED',
            'entity_type' => 'STAFF_ACCOUNT_REQUEST',
            'request_id' => $requestId,
            'details' => json_encode([
                'created_user_id' => $userId,
                'role' => $role,
                'account_status' => 'PENDING',
                'sms_status' => 'NOT_QUEUED',
            ], JSON_THROW_ON_ERROR),
        ]);

        $expires = $this->db->prepare(
            'SELECT expires_at FROM staff_activation_tokens WHERE request_id = :request_id'
        );
        $expires->execute(['request_id' => $requestId]);
        $expiresAt = $expires->fetchColumn();
        if (!is_string($expiresAt)) {
            throw new RuntimeException('Activation expiry could not be retrieved.');
        }
        return [
            'user_id' => $userId,
            'request_id' => $requestId,
            'role' => $role,
            'activation_code' => $activationCode,
            'expires_at' => $expiresAt,
        ];
    }
}
