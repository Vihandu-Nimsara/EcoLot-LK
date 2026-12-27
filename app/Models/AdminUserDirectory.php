<?php
declare(strict_types=1);

final class AdminUserDirectory extends Model
{
    protected string $table = 'users';
    protected string $primaryKey = 'user_id';

    public const ROLES = [
        'ADMIN' => 'Administrator', 'MUNICIPAL_OFFICER' => 'Municipal Officer',
        'COLLECTOR' => 'Collector', 'RECYCLER' => 'Recycler', 'PUBLIC_USER' => 'Public User',
    ];
    public const STATUSES = ['PENDING', 'ACTIVE', 'SUSPENDED', 'DISABLED'];

    /** Display only. Keep the raw account status for filtering. */
    public static function awaitingActivation(array $account): bool
    {
        return in_array($account['role'], ['MUNICIPAL_OFFICER', 'COLLECTOR'], true)
            && $account['account_status'] === 'PENDING'
            && (int) ($account['must_change_password'] ?? 0) === 1
            && !empty($account['created_by_admin_user_id']);
    }

    public function staffSummary(): array
    {
        return $this->query("SELECT COUNT(*) AS total,
            COUNT(CASE WHEN role = 'MUNICIPAL_OFFICER' THEN 1 END) AS officers,
            COUNT(CASE WHEN role = 'COLLECTOR' THEN 1 END) AS collectors,
            COUNT(CASE WHEN account_status = 'ACTIVE' THEN 1 END) AS active
            FROM users WHERE role IN ('MUNICIPAL_OFFICER','COLLECTOR')")->fetch();
    }

    public function search(bool $staffOnly, array $input): array
    {
        $roles = $staffOnly ? array_intersect_key(self::ROLES, array_flip(['MUNICIPAL_OFFICER', 'COLLECTOR'])) : self::ROLES;
        $role = is_string($input['role'] ?? null) && isset($roles[$input['role']]) ? $input['role'] : '';
        $status = in_array($input['status'] ?? null, self::STATUSES, true) ? $input['status'] : '';
        $q = AdminDirectoryPage::searchTerm($input['q'] ?? null);
        $from = ' FROM users u LEFT JOIN authorized_recyclers ar ON ar.user_id = u.user_id';
        $conditions = $staffOnly ? ["u.role IN ('MUNICIPAL_OFFICER','COLLECTOR')"] : [];
        $params = [];
        if ($role !== '') {
            $conditions[] = 'u.role = ?';
            $params[] = $role;
        }
        if ($status !== '') {
            $conditions[] = 'u.account_status = ?';
            $params[] = $status;
        }
        if ($q !== '') {
            $conditions[] = "(u.full_name LIKE ? ESCAPE '!' OR ar.company_name LIKE ? ESCAPE '!'
                OR u.email LIKE ? ESCAPE '!' OR u.mobile_number LIKE ? ESCAPE '!'
                OR CONCAT('User #', u.user_id) LIKE ? ESCAPE '!' OR (CAST(u.user_id AS CHAR) = ?))";
            $params = array_merge($params, array_fill(0, 5, AdminDirectoryPage::pattern($q)), [$q]);
        }
        $where = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
        $total = (int) $this->query('SELECT COUNT(*)' . $from . $where, $params)->fetchColumn();
        $page = AdminDirectoryPage::window($total, $input['page'] ?? 1);
        $limit = AdminDirectoryPage::SIZE;
        $offset = ($page['page'] - 1) * $limit;
        $rows = $this->query('SELECT u.user_id, u.full_name, u.email, u.mobile_number, u.role, u.account_status,
            u.must_change_password, u.created_by_admin_user_id,
            ar.user_id AS recycler_user_id, ar.company_name' . $from . $where
            . " ORDER BY u.created_at DESC, u.user_id DESC LIMIT $limit OFFSET $offset", $params)->fetchAll(PDO::FETCH_ASSOC);

        $users = [];

        foreach ($rows as $row) {
            $rowRole = (string) $row['role'];
            $id = (int) $row['user_id'];

            $roleLabel = self::ROLES[$rowRole] ?? $rowRole;

            $kind = match ($rowRole) {
                'ADMIN' => 'administrator',
                'MUNICIPAL_OFFICER', 'COLLECTOR' => 'staff',
                'RECYCLER' => 'recycler',
                default => 'public',
            };

            $name = (string) $row['full_name'];

            if (
                $rowRole === 'RECYCLER'
                && !empty($row['company_name'])
            ) {
                $name = (string) $row['company_name'];
            }

            $users[] = [
                'id' => $id,
                'name' => $name,
                'email' => (string) ($row['email'] ?? ''),
                'phone' => (string) $row['mobile_number'],
                'role' => $rowRole,
                'role_label' => $roleLabel,
                'identifier' => 'User #' . $id,
                'status' => (string) $row['account_status'],
                'awaiting_activation' => self::awaitingActivation($row),
                'kind' => $kind,
                'protected' => $rowRole === 'ADMIN',
                'recycler_id' => $row['recycler_user_id'] !== null
                    ? (int) $row['recycler_user_id']
                    : null,
            ];
        }

        return $page + ['rows' => $users, 'filters' => compact('q', 'role', 'status'), 'roles' => $roles];
    }
}
