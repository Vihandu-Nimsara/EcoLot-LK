<?php
declare(strict_types=1);

/** Read-only Admin directory for staff account requests. */
final class AdminStaffRequestDirectory extends Model
{
    protected string $table = 'staff_account_requests';
    protected string $primaryKey = 'request_id';

    /** Counts are unfiltered, so the summary remains stable while searching. */
    public function summary(): array
    {
        $row = $this->query(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(request_status = 'PENDING'), 0) AS pending,
                    COALESCE(SUM(request_status = 'APPROVED'), 0) AS approved,
                    COALESCE(SUM(request_status = 'REJECTED'), 0) AS rejected
             FROM staff_account_requests"
        )->fetch(PDO::FETCH_ASSOC);

        return [
            'total' => (int) ($row['total'] ?? 0),
            'pending' => (int) ($row['pending'] ?? 0),
            'approved' => (int) ($row['approved'] ?? 0),
            'rejected' => (int) ($row['rejected'] ?? 0),
        ];
    }

    /**
     * Server-side filtering and pagination, with prepared-value parameters.
     * No account creation, approval, SMS or other state changes occur here.
     */
    public function search(array $filters = [], int $page = 1, int $pageSize = 20): array
    {
        $search = is_string($filters['q'] ?? null) ? trim($filters['q']) : '';
        $search = function_exists('mb_substr')
            ? mb_substr($search, 0, 120, 'UTF-8') : substr($search, 0, 120);
        $role = is_string($filters['role'] ?? null) ? $filters['role'] : '';
        $status = is_string($filters['status'] ?? null) ? $filters['status'] : '';
        if (!in_array($role, ['', 'MUNICIPAL_OFFICER', 'COLLECTOR'], true)) {
            $role = '';
        }
        if (!in_array($status, ['', 'PENDING', 'APPROVED', 'REJECTED'], true)) {
            $status = '';
        }

        $conditions = [];
        $parameters = [];
        if ($role !== '') {
            $conditions[] = 'requested_role = :role';
            $parameters['role'] = $role;
        }
        if ($status !== '') {
            $conditions[] = 'request_status = :status';
            $parameters['status'] = $status;
        }
        if ($search !== '') {
            $conditions[] = '(full_name LIKE :q_name OR email LIKE :q_email
                OR mobile_number LIKE :q_mobile OR organization_name LIKE :q_org
                OR employee_reference LIKE :q_reference)';
            $pattern = '%' . $search . '%';
            foreach (['q_name', 'q_email', 'q_mobile', 'q_org', 'q_reference'] as $key) {
                $parameters[$key] = $pattern;
            }
        }
        $where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
        $total = (int) $this->query(
            'SELECT COUNT(*) FROM staff_account_requests' . $where,
            $parameters
        )->fetchColumn();

        $pageSize = max(1, min($pageSize, 100));
        $pages = max(1, (int) ceil($total / $pageSize));
        $page = min(max(1, $page), $pages);
        $offset = ($page - 1) * $pageSize;
        // Limit/offset are bounded integers, never interpolated user strings.
        $rows = $this->query(
            'SELECT request_id, source_system, submitted_at, full_name, email, mobile_number,
                    requested_role, organization_name, employee_reference,
                    request_status, reviewed_at, review_note, created_user_id,
                    sms_delivery_status
             FROM staff_account_requests'
            . $where
            . " ORDER BY submitted_at DESC, request_id DESC LIMIT {$pageSize} OFFSET {$offset}",
            $parameters
        )->fetchAll(PDO::FETCH_ASSOC);

        return [
            'rows' => $rows,
            'filtered_total' => $total,
            'page' => $page,
            'pages' => $pages,
            'filters' => ['q' => $search, 'role' => $role, 'status' => $status],
        ];
    }
}
