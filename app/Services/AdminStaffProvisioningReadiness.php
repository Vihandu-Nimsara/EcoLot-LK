<?php
declare(strict_types=1);

/**
 * Read-only CEA Admin preflight. Never creates accounts, tokens, passwords, or SMS.
 * The delivery stage is ALWAYS blocked until a separate, reviewed SMS integration.
 */
final class AdminStaffProvisioningReadiness
{
    public function __construct(private ?PDO $db = null)
    {
        $this->db ??= Database::connection();
    }

    /** @return array<string, mixed> */
    public function check(int $requestId, int $adminId): array
    {
        if ($requestId <= 0 || $adminId <= 0) {
            throw new InvalidArgumentException('Invalid staff request or administrator.');
        }
        $admin = $this->db->prepare(
            "SELECT u.user_id FROM users u
             INNER JOIN administrators a ON a.user_id = u.user_id
             WHERE u.user_id = :admin_id AND u.role = 'ADMIN'
               AND u.account_status = 'ACTIVE' LIMIT 1"
        );
        $admin->execute(['admin_id' => $adminId]);
        if ($admin->fetchColumn() === false) {
            throw new DomainException('Only an active CEA administrator may check staff provisioning.');
        }

        $find = $this->db->prepare(
            'SELECT request_id, full_name, email, mobile_number, requested_role,
                    request_status, reviewed_by_admin_user_id, reviewed_at,
                    review_note, created_user_id
             FROM staff_account_requests WHERE request_id = :request_id LIMIT 1'
        );
        $find->execute(['request_id' => $requestId]);
        $request = $find->fetch(PDO::FETCH_ASSOC);
        if (!is_array($request)) {
            throw new DomainException('Staff request not found.');
        }

        $approved = $request['request_status'] === 'APPROVED'
            && $request['reviewed_by_admin_user_id'] !== null
            && $request['reviewed_at'] !== null
            && trim((string) $request['review_note']) !== '';
        $unlinked = $request['created_user_id'] === null;
        $role = (string) $request['requested_role'];
        $name = trim((string) $request['full_name']);
        $email = strtolower(trim((string) $request['email']));
        $mobile = MobileNumber::normalize((string) $request['mobile_number']);
        $nameLength = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
        $contactValid = in_array($role, ['MUNICIPAL_OFFICER', 'COLLECTOR'], true)
            && $name !== '' && $nameLength <= 120
            && preg_match('//u', $name) === 1
            && preg_match('/[\x00-\x1F\x7F]/', $name) !== 1
            && strlen($email) <= 255 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            && $mobile !== null;

        $auditFound = false;
        if ($approved) {
            $audit = $this->db->prepare(
                "SELECT 1 FROM audit_logs
                 WHERE entity_type = 'STAFF_ACCOUNT_REQUEST'
                   AND entity_id = :request_id
                   AND action_type = 'STAFF_REQUEST_APPROVED'
                   AND actor_user_id = :review_admin_id LIMIT 1"
            );
            $audit->execute([
                'request_id' => $requestId,
                'review_admin_id' => (int) $request['reviewed_by_admin_user_id'],
            ]);
            $auditFound = $audit->fetchColumn() !== false;
        }

        $noContactConflict = false;
        if ($contactValid && $unlinked) {
            $dupe = $this->db->prepare(
                'SELECT 1 FROM users WHERE mobile_number = :mobile OR email = :email LIMIT 1'
            );
            $dupe->execute(['mobile' => $mobile, 'email' => $email]);
            $noContactConflict = $dupe->fetchColumn() === false;
        }

        // This check uses information_schema, so the real database can be preflighted
        // even when the Phase 4A migration has deliberately not been installed.
        $table = $this->db->prepare(
            'SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = :name'
        );
        $table->execute(['name' => 'staff_activation_tokens']);
        $tokenTableExists = (int) $table->fetchColumn() === 1;

        $checks = [
            ['key' => 'approval', 'label' => 'Official Admin approval recorded', 'ok' => $approved],
            ['key' => 'approval_audit', 'label' => 'Matching approval audit event exists', 'ok' => $auditFound],
            ['key' => 'not_provisioned', 'label' => 'No staff account linked yet', 'ok' => $unlinked],
            ['key' => 'applicant_data', 'label' => 'Applicant role and contact data valid', 'ok' => $contactValid],
            ['key' => 'no_duplicate', 'label' => 'Mobile and email not used by an existing account', 'ok' => $noContactConflict],
            ['key' => 'activation_table', 'label' => 'Activation token table installed', 'ok' => $tokenTableExists],
            // Hard fail: no production SMS delivery integration exists yet.
            ['key' => 'secure_delivery', 'label' => 'Verified activation-code delivery available', 'ok' => false],
        ];
        $technicalReady = !in_array(false, array_column(array_slice($checks, 0, 6), 'ok'), true);
        return [
            'request_id' => $requestId,
            'technical_ready' => $technicalReady,
            'can_create_account' => false,
            'checks' => $checks,
            'message' => $technicalReady
                ? 'Request prerequisites passed. Account creation remains disabled until secure SMS delivery and activation are integrated.'
                : 'Account creation prerequisites are incomplete. Resolve the failed checks before provisioning.',
        ];
    }
}
