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
