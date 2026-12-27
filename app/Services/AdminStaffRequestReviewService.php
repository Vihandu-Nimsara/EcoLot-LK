<?php
declare(strict_types=1);

/** CEA Admin decision only. Does NOT create accounts, credentials or SMS jobs. */
final class AdminStaffRequestReviewService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::connection();
    }

    /**
     * Persist exactly one decision and its audit event atomically.
     * Approval confirms that the human reviewer independently verified the appointment.
     * @throws InvalidArgumentException|DomainException|PDOException
     */
    public function review(int $requestId, int $adminId, string $decision, string $note, bool $verified): void
    {
        if ($requestId <= 0 || $adminId <= 0) {
            throw new InvalidArgumentException('Invalid request or administrator.');
        }
        if (!in_array($decision, ['APPROVE', 'REJECT'], true)) {
            throw new InvalidArgumentException('Invalid review decision.');
        }
        $note = trim($note);
        $noteLength = function_exists('mb_strlen') ? mb_strlen($note, 'UTF-8') : strlen($note);
        if ($noteLength < 10 || $noteLength > 500
            || preg_match('//u', $note) !== 1
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $note) === 1) {
            throw new InvalidArgumentException('Review note must be 10–500 valid characters.');
        }
        if ($decision === 'APPROVE' && !$verified) {
            throw new InvalidArgumentException('Independent official appointment verification is required for approval.');
        }
        if ($this->db->inTransaction()) {
            throw new LogicException('Review service requires its own database transaction.');
        }

        $this->db->beginTransaction();
        try {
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

            // This row lock serializes concurrent submissions for the same request.
            $lock = $this->db->prepare(
                'SELECT request_id, request_status, created_user_id, requested_role
                 FROM staff_account_requests WHERE request_id = :request_id FOR UPDATE'
            );
            $lock->execute(['request_id' => $requestId]);
            $request = $lock->fetch(PDO::FETCH_ASSOC);
            if ($request === false) {
                throw new DomainException('Staff request not found.');
            }
            if ($request['request_status'] !== 'PENDING' || $request['created_user_id'] !== null) {
                throw new DomainException('This staff request is already reviewed or has an account. Refresh the page.');
            }

            $status = $decision === 'APPROVE' ? 'APPROVED' : 'REJECTED';
            $update = $this->db->prepare(
                "UPDATE staff_account_requests
                 SET request_status = :status, reviewed_by_admin_user_id = :admin_id,
                     reviewed_at = CURRENT_TIMESTAMP, review_note = :note
                 WHERE request_id = :request_id AND request_status = 'PENDING'
                       AND created_user_id IS NULL"
            );
            $update->execute([
                'status' => $status,
                'admin_id' => $adminId,
                'note' => $note,
                'request_id' => $requestId,
            ]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('Request was changed by another reviewer. Refresh the page.');
            }

            $details = json_encode([
                'old_status' => 'PENDING',
                'new_status' => $status,
                'official_appointment_verified' => $decision === 'APPROVE',
                'review_note' => $note,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $audit = $this->db->prepare(
                'INSERT INTO audit_logs (actor_user_id, action_type, entity_type, entity_id, details)
                 VALUES (:admin_id, :action_type, :entity_type, :request_id, :details)'
            );
            $audit->execute([
                'admin_id' => $adminId,
                'action_type' => $decision === 'APPROVE' ? 'STAFF_REQUEST_APPROVED' : 'STAFF_REQUEST_REJECTED',
                'entity_type' => 'STAFF_ACCOUNT_REQUEST',
                'request_id' => $requestId,
                'details' => $details,
            ]);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }
}
