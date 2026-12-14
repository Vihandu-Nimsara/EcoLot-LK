<?php
declare(strict_types=1);
$root = dirname(__DIR__);
$cli = PHP_BINARY;
$script = $root . '/scripts/staff_onboarding_readiness.php';
if (!is_file($script)) throw new RuntimeException('Install read-only staff preflight first.');
$cmd = escapeshellarg($cli) . ' ' . escapeshellarg($script) . ' --offline --json';
$output = shell_exec($cmd);
if (!is_string($output)) throw new RuntimeException('Offline preflight did not run.');
$data = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $message);
    echo 'PASS: ' . $message . PHP_EOL;
};
$assert($data['mode'] === 'offline', 'Offline mode does not connect to MariaDB');
$assert($data['database'] === null, 'No DB name accessed in offline mode');
$assert($data['database_modified'] === false, 'Script reports no database modifications');
$assert($data['sms_sent'] === false, 'Script reports no SMS sent');
$assert($data['ready_for_live_onboarding'] === false, 'Production readiness cannot be asserted by test-only implementation');
$assert(count($data['release_blockers']) >= 5, 'Essential rollout blockers disclosed');
$assert(count($data['checks']) >= 10, 'Existing code and guard inventory returned');
echo 'ALL STAFF READINESS OFFLINE CONTRACT TESTS PASSED.' . PHP_EOL;
