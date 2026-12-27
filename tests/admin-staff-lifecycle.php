<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('ECOLOT_STAFF_LIFECYCLE_TEST') !== '1'
    || !preg_match('/^ecolot_test_[a-z0-9_]+$/D', (string) getenv('DB_DATABASE'))) {
    exit(2);
}
require __DIR__ . '/support/bootstrap.php';
$db = Database::connection();
verify($db->query('SELECT DATABASE()')->fetchColumn() === getenv('DB_DATABASE'), 'Wrong database');
$baseline = ($argv[1] ?? '') === '--baseline';
$execute = static function (string $sql, array $values = []) use ($db): PDOStatement {
    $statement = $db->prepare($sql);
    $statement->execute($values);
    return $statement;
};
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    verify($ok, $label);
    $checks++;
};
$reject = static function (callable $action, string $label) use ($check): void {
    try {
        $action();
    } catch (DomainException | OutOfBoundsException) {
        $check(true, $label);
        return;
    }
    $check(false, $label);
};

$password = bin2hex(random_bytes(12));
$hash = password_hash($password, PASSWORD_DEFAULT);
$roles = ['ADMIN', 'COLLECTOR', 'MUNICIPAL_OFFICER', 'PUBLIC_USER', 'RECYCLER', 'COLLECTOR'];
foreach ($roles as $offset => $role) {
    $id = $offset + 1;
    $execute("INSERT INTO users (user_id, full_name, email, mobile_number, password_hash, role, account_status, mobile_verified_at, must_change_password)
        VALUES (?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP, ?)",
        [$id, 'Fictional User ' . $id, "user$id@example.test", '9477000000' . $id, $hash, $role, $id === 6 ? 'PENDING' : 'ACTIVE', (int) ($id === 6)]);
}
$db->exec('INSERT INTO administrators VALUES (1)');
$db->exec('INSERT INTO collectors VALUES (2), (6)');
$db->exec('INSERT INTO municipal_officers VALUES (3)');
$db->exec("INSERT INTO authorized_recyclers (user_id, company_name, business_address, district,
    verification_status, reviewed_by_admin_user_id, reviewed_at)
    VALUES (5, 'Fictional Recycler', 'Test address', 'Colombo', 'VERIFIED', 1, CURRENT_TIMESTAMP)");
if (!$baseline && getenv('ECOLOT_STAFF_LIFECYCLE_UPGRADE') === '1') {
    TestDatabase::applyMigration($db, APP_ROOT . '/database/migrations/20261130_user_session_revocation.sql');
    $check((int) $db->query('SELECT COUNT(*) FROM users WHERE auth_version = 0')->fetchColumn() === count($roles),
        'Upgrade initializes existing rows without changing account state');
}

$socket = stream_socket_server('tcp://127.0.0.1:0');
verify(is_resource($socket), 'Cannot reserve loopback address');
$address = stream_socket_get_name($socket, false);
fclose($socket);
$sessionDir = sys_get_temp_dir() . '/ecolot-staff-sessions-' . bin2hex(random_bytes(8));
mkdir($sessionDir, 0700);
$env = array_replace(getenv(), ['APP_BASE_PATH' => '', 'APP_DEBUG' => 'false']);
$server = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $sessionDir, '-S', $address, '-t', APP_ROOT . '/public', APP_ROOT . '/public/index.php'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$sessionDir/server.log", 'a'], 2 => ['file', "$sessionDir/server.log", 'a']], $pipes, APP_ROOT, $env);
verify(is_resource($server), 'Cannot start test HTTP server');

$http = static function (string $actor, string $path, array $post = []) use ($address, $sessionDir): array {
    $args = ['curl', '-fsS', '--fail-with-body', '--max-time', '8', '-D', "$sessionDir/headers",
        '-o', "$sessionDir/body", '-w', '%{http_code}', '-b', "$sessionDir/$actor.cookies", '-c', "$sessionDir/$actor.cookies"];
    foreach ($post as $key => $value) {
        array_push($args, '--data-urlencode', "$key=$value");
    }
    $args[] = "http://$address$path";
    $request = proc_open($args, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $status = (int) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($request);
    verify($status > 0, 'HTTP request did not complete');
    return [$status, file_get_contents("$sessionDir/body"), file_get_contents("$sessionDir/headers")];
};
$token = static function (string $html): string {
    verify(preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $html, $match) === 1, 'Missing CSRF token');
    return html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
};
$login = static function (string $actor, int $id) use ($http, $token, $password): int {
    return $http($actor, '/login', ['_csrf_token' => $token($http($actor, '/login')[1]),
        'mobile_number' => '9477000000' . $id, 'password' => $password])[0];
};

try {
    for ($attempt = 0; $attempt < 40; $attempt++) {
        $probe = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
        if ($probe) {
            fclose($probe);
            break;
        }
        usleep(50000);
    }
    $check($login('collector_a', 2) === 303 && $login('collector_b', 2) === 303, 'Independent Collector logins');
    $check($http('collector_a', '/collector/dashboard')[0] === 200, 'Active Collector access');
    if ($baseline) {
        $db->exec("UPDATE users SET account_status = 'DISABLED' WHERE user_id = 2");
        $check($http('collector_a', '/collector/dashboard')[0] === 200, 'Baseline reproduced stale session');
        echo "REPRODUCED: disabled staff retained an authenticated dashboard session\n";
        return;
    }

    TestDatabase::applyMigration($db, APP_ROOT . '/database/migrations/20261130_user_session_revocation.sql');
    $check($http('collector_a', '/collector/dashboard')[0] === 200, 'Migration replay preserves active sessions');
    $check($login('collector_c', 2) === 303, 'Third session reserved for reactivation check');
    $check($login('admin', 1) === 303 && $http('admin', '/admin/users')[0] === 200, 'Active Admin access');
    foreach (['officer' => [3, '/officer/dashboard'], 'public' => [4, '/user/dashboard'], 'recycler' => [5, '/recycler/dashboard']] as $actor => [$id, $path]) {
        $check($login($actor, $id) === 303 && $http($actor, $path)[0] === 200, "Active $actor access");
    }
    $path = '/admin/staff/2';
    [$status, $form] = $http('admin', $path);
    $check($status === 200 && str_contains($form, 'Confirm deactivation'), 'Real Staff management form');
    $csrf = $token($form);
    $edit = ['operation' => 'edit', 'full_name' => 'Updated <Collector>', 'email' => 'new@example.test', 'role' => 'ADMIN'];
    $check($http('collector_a', $path, $edit + ['_csrf_token' => $csrf])[0] === 403, 'Non-admin cannot edit');
    $check($http('collector_a', $path, ['operation' => 'deactivate', '_csrf_token' => $csrf])[0] === 403, 'Non-admin cannot deactivate');
    $check($http('admin', $path, $edit)[0] === 403, 'CSRF enforced');
    $check($http('admin', '/admin/staff/4', $edit + ['_csrf_token' => $csrf])[0] === 404, 'Invalid target role denied');
    $check($http('admin', $path, $edit + ['_csrf_token' => $csrf])[0] === 303, 'Authorized edit redirects');
    $row = $execute('SELECT full_name, email, role, mobile_number FROM users WHERE user_id = 2')->fetch();
    $check($row === ['full_name' => 'Updated <Collector>', 'email' => 'new@example.test', 'role' => 'COLLECTOR', 'mobile_number' => '94770000002'],
        'Edit preserves role and login identifier');
    $check(str_contains($http('admin', $path)[1], 'Updated &lt;Collector&gt;'), 'Updated staff name escaped');
    $check((int) $db->query('SELECT auth_version FROM users WHERE user_id = 2')->fetchColumn() === 0
        && $http('collector_a', '/collector/dashboard')[0] === 200, 'Ordinary staff edit preserves session version and access');
    $service = new AdminStaffService($db);
    $reject(fn () => $service->edit(2, 2, 'Unauthorized', ''), 'Service denies non-admin actor');
    $reject(fn () => $service->edit(1, 2, '', ''), 'Blank name denied');
    $reject(fn () => $service->edit(1, 2, 'Invalid email', 'invalid'), 'Invalid contact email denied');
    $reject(fn () => $service->edit(1, 2, 'Duplicate email', 'user1@example.test'), 'Duplicate email denied');
    $reject(fn () => $service->deactivate(1, 6, 'Pending invitation', true), 'Pending invitation remains in activation workflow');
    $reject(fn () => $service->deactivate(1, 2, 'No confirmation', false), 'Explicit confirmation required');
    foreach (['20261122_staff_account_requests.sql', '20261122_staff_activation_tokens.sql'] as $migration) {
        TestDatabase::applyMigration($db, APP_ROOT . '/database/migrations/' . $migration);
    }
    $db->exec("INSERT INTO staff_account_requests (request_id, source_response_key, submitted_at, full_name, email,
        mobile_number, requested_role, organization_name, employee_reference, request_status, reviewed_by_admin_user_id,
        reviewed_at, created_user_id)
        VALUES (1, REPEAT('a',64), CURRENT_TIMESTAMP, 'Fictional Invitee', 'invitee@example.test',
        '94770000006', 'COLLECTOR', 'Test Office', 'TEST-INVITEE', 'APPROVED', 1, CURRENT_TIMESTAMP, 6)");
    $code = bin2hex(random_bytes(16));
    $execute('INSERT INTO staff_activation_tokens (request_id, user_id, code_hash, expires_at)
        VALUES (1, 6, ?, CURRENT_TIMESTAMP + INTERVAL 1 DAY)', [hash('sha256', $code)]);
    $db->exec("UPDATE users SET account_status = 'DISABLED' WHERE user_id = 6");
    $reject(fn () => (new StaffFirstLoginActivationService($db))->activate('94770000006', $code, bin2hex(random_bytes(12))),
        'An unexpired outstanding invitation cannot activate a disabled account');
    $check($db->query('SELECT consumed_at FROM staff_activation_tokens WHERE user_id = 6')->fetchColumn() === null,
        'Denied invitation does not change activation history');

    $db->exec("INSERT INTO monthly_campaigns (created_by_officer_user_id, campaign_name, campaign_month)
        VALUES (3, 'Fictional campaign', DATE_FORMAT(CURRENT_DATE, '%Y-%m-01'))");
    $db->exec("INSERT INTO postal_code_areas (postal_code, area_name) VALUES ('00000', 'Fictional area')");
    $db->exec("INSERT INTO area_collection_schedules (campaign_id, postal_area_id, created_by_officer_user_id,
        collection_date, request_cutoff_at, request_capacity, schedule_status)
        VALUES (1, 1, 3, CURRENT_DATE + INTERVAL 3 DAY, CURRENT_TIMESTAMP, 10, 'ASSIGNED')");
    $db->exec("INSERT INTO schedule_assignments (schedule_id, collector_user_id, assigned_by_officer_user_id) VALUES (1, 2, 3)");
    $reject(fn () => $service->deactivate(1, 3, 'Open campaign and schedule', true), 'Officer outstanding work protected');
    $reject(fn () => $service->deactivate(1, 2, 'Assigned collection', true), 'Collector outstanding work protected');
    $db->exec("UPDATE area_collection_schedules SET schedule_status = 'COMPLETED' WHERE schedule_id = 1");
    $db->exec("INSERT INTO waste_categories (category_name) VALUES ('Fictional category')");
    $db->exec("INSERT INTO e_lots (lot_code, created_by_collector_user_id, category_id, title)
        VALUES ('STAFF-TEST-LOT', 2, 1, 'Fictional draft')");
    $reject(fn () => $service->deactivate(1, 2, 'Outstanding draft lot', true), 'Unfinished Collector draft protected');
    $db->exec("UPDATE e_lots SET lot_status = 'CANCELLED' WHERE e_lot_id = 1");

    $db->exec("CREATE TRIGGER test_staff_audit_failure BEFORE INSERT ON audit_logs
        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Synthetic audit failure'");
    try {
        $service->deactivate(1, 2, 'Force an audit rollback', true);
        throw new RuntimeException('Audit failure should roll back deactivation');
    } catch (PDOException $error) {
        $check(str_contains($error->getMessage(), 'Synthetic audit failure'), 'Audit failure injected');
    } finally {
        $db->exec('DROP TRIGGER test_staff_audit_failure');
    }
    $check($http('collector_a', '/collector/dashboard')[0] === 200, 'Failed transaction preserved account and session');
    $check($http('admin', $path, ['_csrf_token' => $csrf, 'operation' => 'deactivate', 'reason' => 'Fictional departure', 'confirm' => 'disable'])[0] === 303,
        'Confirmed deactivation persists');
    $check($http('collector_a', '/collector/dashboard')[0] === 302, 'First existing session denied');
    $check($http('collector_b', '/collector/dashboard')[0] === 302, 'Second existing session denied');
    $check($login('disabled', 2) === 403, 'Disabled account cannot sign in');
    $reject(fn () => $service->deactivate(1, 2, 'Duplicate deactivation', true), 'Duplicate deactivation denied');
    $check((int) $db->query('SELECT COUNT(*) FROM schedule_assignments WHERE collector_user_id = 2')->fetchColumn() === 1, 'Assignment history preserved');
    $check($db->query('SELECT action_type FROM audit_logs WHERE entity_id = 2 ORDER BY audit_id')->fetchAll(PDO::FETCH_COLUMN)
        === ['STAFF_UPDATED', 'STAFF_DEACTIVATED'], 'Committed edits and deactivation audited exactly once');

    // Simulate reactivation externally; there is no admin reactivation route.
    $db->exec("UPDATE users SET account_status = 'ACTIVE' WHERE user_id = 2");
    $check($http('collector_c', '/collector/dashboard')[0] === 302, 'Unused session cannot resurrect after reactivation');
    $check($login('fresh', 2) === 303 && $http('fresh', '/collector/dashboard')[0] === 200, 'Fresh authentication after external reactivation');
    $db->exec("UPDATE users SET role = 'PUBLIC_USER' WHERE user_id = 2");
    $db->exec("UPDATE users SET role = 'COLLECTOR' WHERE user_id = 2");
    $check($http('fresh', '/collector/dashboard')[0] === 302, 'Role change and restoration revoke the previous session');
    $check($login('credential', 2) === 303, 'Current credential authenticates after role restoration');
    $version = (int) $db->query('SELECT auth_version FROM users WHERE user_id = 2')->fetchColumn();
    $execute('UPDATE users SET password_hash = ? WHERE user_id = 2', [password_hash(bin2hex(random_bytes(12)), PASSWORD_DEFAULT)]);
    $check((int) $db->query('SELECT auth_version FROM users WHERE user_id = 2')->fetchColumn() === $version + 1
        && $http('credential', '/collector/dashboard')[0] === 302, 'Credential replacement advances version and revokes session');
    Session::put('auth_user', ['id' => 1, 'role' => 'ADMIN']);
    Auth::revalidateSession($db);
    $check(!Auth::check(), 'Pre-upgrade session must authenticate again');
    Session::put('auth_user', ['id' => 999999, 'role' => 'ADMIN', 'auth_version' => '0']);
    Auth::revalidateSession($db);
    $check(!Auth::check(), 'Missing account denies access');
    Session::put('auth_user', ['id' => 1, 'role' => 'ADMIN', 'auth_version' => '0']);
    $offline = new class extends PDO {
        public function __construct() {}
        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            throw new PDOException('Synthetic lookup failure');
        }
    };
    Auth::revalidateSession($offline);
    $check(!Auth::check(), 'Lookup failure denies access');
    echo "PASS: $checks Staff lifecycle and HTTP session assertions\n";
} finally {
    proc_terminate($server);
    proc_close($server);
}
