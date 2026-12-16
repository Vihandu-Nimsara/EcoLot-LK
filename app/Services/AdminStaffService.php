<?php
declare(strict_types=1);

final class AdminStaffService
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

    public function editableStaff(int $adminId, int $userId): array
    {
        $this->requireAdmin($adminId);
        return $this->staff($userId);
    }

    public function edit(int $adminId, int $userId, string $name, string $email): void
    {
        $name = trim($name);
        $email = strtolower(trim($email));
        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name, 'UTF-8') > 120
            || preg_match('/[[:cntrl:]]/u', $name)) {
            throw new DomainException('Enter a valid staff name.');
        }
        if ($email !== '' && (strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
            throw new DomainException('Enter a valid staff email address.');
        }

        try {
            $this->mutate($adminId, $userId, 'STAFF_UPDATED', function (array $staff) use ($userId, $name, $email): array {
                $contact = $email === '' ? null : $email;
                $changed = array_keys(array_diff_assoc(
                    ['full_name' => $name, 'email' => $contact],
                    ['full_name' => $staff['full_name'], 'email' => $staff['email']]
                ));
                if (!$changed) {
                    throw new DomainException('Change the name or email before saving.');
                }
                $this->query('UPDATE users SET full_name = ?, email = ? WHERE user_id = ?', [$name, $contact, $userId]);
                return ['fields' => $changed];
            });
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                throw new DomainException('This email address is already in use.', 0, $error);
            }
            throw $error;
        }
    }

    public function deactivate(int $adminId, int $userId, string $reason, bool $confirmed): void
    {
        $reason = trim($reason);
        if (!$confirmed || !mb_check_encoding($reason, 'UTF-8') || mb_strlen($reason, 'UTF-8') < 5
            || mb_strlen($reason, 'UTF-8') > 500 || preg_match('/[[:cntrl:]]/u', $reason)) {
            throw new DomainException(!$confirmed
                ? 'Select the confirmation checkbox to deactivate this account.'
                : 'Enter a reason of 5–500 characters on one line.');
        }
        $this->mutate($adminId, $userId, 'STAFF_DEACTIVATED', function (array $staff) use ($userId, $reason): array {
            if ($this->hasOutstandingWork($userId, $staff['role'])) {
                $guidance = $staff['role'] === 'COLLECTOR'
                    ? 'Check assigned collection schedules and draft E-Lots.'
                    : 'Check unfinished schedules, open campaigns, pending request or risk reviews, and E-Lots pending verification, open for bidding or awarded.';
                throw new DomainException('Resolve outstanding work before deactivating this account. ' . $guidance);
            }
            $this->query("UPDATE users SET account_status = 'DISABLED' WHERE user_id = ?", [$userId]);
            return ['from' => 'ACTIVE', 'to' => 'DISABLED', 'reason' => $reason];
        });
    }

    private function requireAdmin(int $id, bool $lock = false): void
    {
        if (!$this->query("SELECT u.user_id FROM users u JOIN administrators a USING (user_id)
            WHERE u.user_id = ? AND u.role = 'ADMIN' AND u.account_status = 'ACTIVE'"
            . ($lock ? ' FOR UPDATE' : ''), [$id])->fetchColumn()) {
            throw new DomainException('An active administrator is required.');
        }
    }

    private function staff(int $id, bool $lock = false): array
    {
        $staff = $this->query("SELECT u.user_id, u.full_name, u.email, u.mobile_number, u.role,
            u.account_status, u.must_change_password, u.created_by_admin_user_id
            FROM users u LEFT JOIN collectors c USING (user_id) LEFT JOIN municipal_officers o USING (user_id)
            WHERE u.user_id = ? AND (
                (u.role = 'COLLECTOR' AND c.user_id IS NOT NULL AND o.user_id IS NULL)
                OR (u.role = 'MUNICIPAL_OFFICER' AND o.user_id IS NOT NULL AND c.user_id IS NULL)
            )" . ($lock ? ' FOR UPDATE' : ''), [$id])->fetch(PDO::FETCH_ASSOC);
        if (!$staff) {
            throw new OutOfBoundsException('Staff account unavailable.');
        }
        return $staff;
    }

    private function hasOutstandingWork(int $id, string $role): bool
    {
        if ($role === 'COLLECTOR') {
            return (bool) $this->query("SELECT 1 FROM schedule_assignments a
                JOIN area_collection_schedules s USING (schedule_id)
                WHERE a.collector_user_id = ? AND a.unassigned_at IS NULL
                  AND s.schedule_status NOT IN ('COMPLETED', 'CANCELLED')
                UNION ALL SELECT 1 FROM e_lots
                WHERE created_by_collector_user_id = ? AND lot_status = 'DRAFT'
                LIMIT 1", [$id, $id])->fetchColumn();
        }

        return (bool) $this->query("SELECT 1 FROM area_collection_schedules s
            WHERE s.created_by_officer_user_id = ? AND (
                s.schedule_status NOT IN ('COMPLETED', 'CANCELLED')
                OR EXISTS (
                    SELECT 1 FROM e_waste_requests req WHERE req.schedule_id = s.schedule_id
                      AND (req.request_status = 'PENDING_REVIEW' OR req.risk_review_status = 'PENDING')
                )
                OR EXISTS (
                    SELECT 1 FROM schedule_collections sc
                    JOIN collection_records cr USING (schedule_collection_id)
                    JOIN collection_record_items ci USING (collection_record_id)
                    JOIN e_lot_items li USING (record_item_id)
                    JOIN e_lots l USING (e_lot_id)
                    WHERE sc.schedule_id = s.schedule_id
                      AND l.lot_status IN ('PENDING_VERIFICATION', 'OPEN_FOR_BIDDING', 'AWARDED')
                )
            )
            UNION ALL SELECT 1 FROM monthly_campaigns
            WHERE created_by_officer_user_id = ? AND campaign_status = 'OPEN'
            LIMIT 1", [$id, $id])->fetchColumn();
    }

    private function mutate(int $adminId, int $userId, string $action, callable $change): void
    {
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->db->beginTransaction();
        try {
            $this->requireAdmin($adminId, true);
            $staff = $this->staff($userId, true);
            if ($staff['account_status'] !== 'ACTIVE' || (int) $staff['must_change_password'] !== 0) {
                throw new DomainException('Only active staff who completed password setup can be changed here.');
            }
            $details = $change($staff);
            $this->query("INSERT INTO audit_logs (actor_user_id, action_type, entity_type, entity_id, details)
                VALUES (?, ?, 'USER', ?, ?)", [$adminId, $action, $userId, json_encode($details, JSON_THROW_ON_ERROR)]);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    private function query(string $sql, array $parameters): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }

    /**
     * Legacy test-only direct staff creation.
     *
     * Must only be called after an authenticated Admin request
     * has passed authorization and CSRF validation.
     *
     * Returns the temporary password once, after commit, in disposable tests only.
     * Never persist or log the plaintext password.
     */
    public function createStaff(
        int $adminId,
        string $fullName,
        string $email,
        string $mobile,
        string $role
    ): array {
        // Never create ACTIVE staff with reusable temporary credentials on a live DB.
        // Retain this legacy method only for isolated regression fixtures.
        $database = $this->db->query('SELECT DATABASE()')->fetchColumn();
        if (!is_string($database) || preg_match('/^ecolot_test_[a-z0-9_]+$/D', $database) !== 1) {
            throw new DomainException('Legacy direct staff creation requires a disposable test database.');
        }
        $fullName = trim($fullName);
        $email = strtolower(trim($email));
        $role = strtoupper(trim($role));
        $mobileNumber = MobileNumber::normalize($mobile);

        $nameLength = function_exists('mb_strlen')
            ? mb_strlen($fullName, 'UTF-8')
            : strlen($fullName);

        if (
            $fullName === ''
            || $nameLength > 120
            || preg_match('//u', $fullName) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $fullName)
        ) {
            throw new InvalidArgumentException(
                'Enter a valid staff name.'
            );
        }

        if (
            strlen($email) > 255
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
        ) {
            throw new InvalidArgumentException(
                'Enter a valid email address.'
            );
        }

        if ($mobileNumber === null) {
            throw new InvalidArgumentException(
                'Enter a valid mobile number.'
            );
        }

        if (!isset(self::STAFF_TABLES[$role])) {
            throw new InvalidArgumentException(
                'Only Municipal Officers and Collectors can be created.'
            );
        }

        if ($adminId <= 0) {
            throw new InvalidArgumentException(
                'Invalid administrator.'
            );
        }

        if ($this->db->inTransaction()) {
            throw new LogicException(
                'Staff creation requires its own transaction.'
            );
        }

        // Cryptographically secure temporary credential.
        $temporaryPassword = bin2hex(random_bytes(16));

        $passwordHash = password_hash(
            $temporaryPassword,
            PASSWORD_DEFAULT
        );

        $this->db->beginTransaction();

        try {
            // Verify the acting administrator inside the transaction.
            $check = $this->db->prepare(
                "SELECT u.user_id
                 FROM users u
                 INNER JOIN administrators a
                    ON a.user_id = u.user_id
                 WHERE u.user_id = :admin_id
                   AND u.role = 'ADMIN'
                   AND u.account_status = 'ACTIVE'
                 LIMIT 1
                 FOR UPDATE"
            );

            $check->execute(['admin_id' => $adminId]);

            if (!$check->fetch()) {
                throw new RuntimeException(
                    'Administrator is not authorized.'
                );
            }

            $statement = $this->db->prepare(
                "INSERT INTO users (
                    full_name,
                    mobile_number,
                    email,
                    password_hash,
                    role,
                    account_status,
                    must_change_password,
                    created_by_admin_user_id
                ) VALUES (
                    :full_name,
                    :mobile_number,
                    :email,
                    :password_hash,
                    :role,
                    'ACTIVE',
                    1,
                    :admin_id
                )"
            );

            $statement->execute([
                'full_name' => $fullName,
                'mobile_number' => $mobileNumber,
                'email' => $email,
                'password_hash' => $passwordHash,
                'role' => $role,
                'admin_id' => $adminId,
            ]);

            $userId = (int) $this->db->lastInsertId();

            // Table name comes strictly from the whitelist.
            $staffTable = self::STAFF_TABLES[$role];

            $profile = $this->db->prepare(
                "INSERT INTO `{$staffTable}` (user_id)
                 VALUES (:user_id)"
            );

            $profile->execute(['user_id' => $userId]);

            // Persist an audit event, without sensitive credentials.
            $audit = $this->db->prepare(
                "INSERT INTO audit_logs (
                    actor_user_id,
                    action_type,
                    entity_type,
                    entity_id,
                    details
                ) VALUES (
                    :actor_id,
                    'STAFF_CREATED',
                    'USER',
                    :user_id,
                    :details
                )"
            );

            $audit->execute([
                'actor_id' => $adminId,
                'user_id' => $userId,
                'details' => json_encode(
                    ['created_role' => $role],
                    JSON_THROW_ON_ERROR
                ),
            ]);

            $this->db->commit();

            return [
                'user_id' => $userId,
                'role' => $role,
                'temporary_password' => $temporaryPassword,
                'must_change_password' => true,
            ];

        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }
    }
}
