<?php
declare(strict_types=1);

final class Auth
{
    private const USER_KEY = 'auth_user';

    /** Run before HTTP routing. Direct CLI fixtures can still exercise controllers independently. */
    public static function revalidateSession(?PDO $db = null): void
    {
        $session = self::user();
        if ($session === null) {
            return;
        }
        $version = $session['auth_version'] ?? null;
        $id = filter_var($session['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_string($version) || $id === false) {
            self::logout();
            return;
        }

        try {
            $db ??= Database::connection();
            $query = $db->prepare("SELECT u.role, u.account_status, u.auth_version, u.full_name,
                u.must_change_password, u.mobile_verified_at, r.verification_status
                FROM users u LEFT JOIN authorized_recyclers r ON r.user_id = u.user_id
                WHERE u.user_id = ?");
            $query->execute([$id]);
            $current = $query->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $error) {
            error_log('Session account validation failed: ' . $error::class);
            self::logout();
            return;
        }

        if (!$current || $current['account_status'] !== 'ACTIVE'
            || $current['role'] !== ($session['role'] ?? null)
            || (string) $current['auth_version'] !== $version
            || (in_array($current['role'], ['MUNICIPAL_OFFICER', 'COLLECTOR'], true) && (int) $current['must_change_password'] === 1)
            || (in_array($current['role'], ['PUBLIC_USER', 'RECYCLER'], true) && $current['mobile_verified_at'] === null)
            || ($current['role'] === 'RECYCLER' && in_array($current['verification_status'] ?? 'PENDING', ['PENDING', 'REJECTED'], true))) {
            self::logout();
            return;
        }

        if (($session['name'] ?? null) !== $current['full_name']) {
            Session::put(self::USER_KEY, array_replace($session, ['name' => $current['full_name']]));
        }
    }

    public static function login(array $user): void
    {
        Session::regenerate();
        Session::put(self::USER_KEY, $user);
    }

    public static function logout(): void
    {
        Session::destroy();
    }

    public static function check(): bool
    {
        return Session::has(self::USER_KEY);
    }

    public static function guest(): bool
    {
        return !self::check();
    }

    public static function user(): ?array
    {
        $user = Session::get(self::USER_KEY);

        return is_array($user) ? $user : null;
    }

    public static function id(): int|string|null
    {
        return self::user()['id'] ?? null;
    }

    public static function role(): ?string
    {
        $role = self::user()['role'] ?? null;

        return is_string($role) ? $role : null;
    }

    public static function hasRole(string|array $roles): bool
    {
        return in_array(self::role(), (array) $roles, true);
    }

    public static function dashboardPath(?string $role = null): ?string
    {
        $config = require APP_ROOT . '/config/app.php';
        $prefix = $config['roles'][strtolower($role ?? self::role() ?? '')]['route_prefix'] ?? null;
        return is_string($prefix) ? rtrim($prefix, '/') . '/dashboard' : null;
    }

    public static function requireRole(string $role): void
    {
        if (!self::check()) {
            $config = require APP_ROOT . '/config/app.php';
            header('Location: ' . rtrim($config['base_path'], '/') . '/login');
            exit;
        }

        if (self::role() !== $role) {
            http_response_code(403);
            echo '403 Forbidden';
            exit;
        }
    }
}
