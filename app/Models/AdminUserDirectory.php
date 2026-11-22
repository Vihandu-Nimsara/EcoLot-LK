<?php
declare(strict_types=1);

final class AdminUserDirectory extends Model
{
    protected string $table = 'users';
    protected string $primaryKey = 'user_id';

    public function listForAdmin(): array
    {
        $rows = $this->query(
            "SELECT
                u.user_id,
                u.full_name,
                u.email,
                u.mobile_number,
                u.role,
                u.account_status,
                ar.user_id AS recycler_user_id,
                ar.company_name
             FROM users u
             LEFT JOIN authorized_recyclers ar
                ON ar.user_id = u.user_id
             ORDER BY u.created_at DESC, u.user_id DESC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $users = [];

        foreach ($rows as $row) {
            $role = (string) $row['role'];
            $id = (int) $row['user_id'];

            $roleLabel = match ($role) {
                'ADMIN' => 'Administrator',
                'MUNICIPAL_OFFICER' => 'Municipal Officer',
                'COLLECTOR' => 'Collector',
                'RECYCLER' => 'Recycler',
                'PUBLIC_USER' => 'Public User',
                default => $role,
            };

            $kind = match ($role) {
                'ADMIN' => 'administrator',
                'MUNICIPAL_OFFICER', 'COLLECTOR' => 'staff',
                'RECYCLER' => 'recycler',
                default => 'public',
            };

            $name = (string) $row['full_name'];

            if (
                $role === 'RECYCLER'
                && !empty($row['company_name'])
            ) {
                $name = (string) $row['company_name'];
            }

            $users[] = [
                'id' => $id,
                'name' => $name,
                'email' => (string) ($row['email'] ?? ''),
                'phone' => (string) $row['mobile_number'],
                'role' => $role,
                'role_label' => $roleLabel,
                'identifier' => 'User #' . $id,
                'status' => (string) $row['account_status'],
                'kind' => $kind,
                'protected' => $role === 'ADMIN',
                'recycler_id' => $row['recycler_user_id'] !== null
                    ? (int) $row['recycler_user_id']
                    : null,
            ];
        }

        return $users;
    }
}
