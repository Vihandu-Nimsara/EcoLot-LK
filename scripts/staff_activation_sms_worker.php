<?php
declare(strict_types=1);

/** Manual one-job runner. No cron, retries, fake mode, or HTTP entry point. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if ($argc !== 2 || $argv[1] !== '--send-one') {
    fwrite(STDERR, "No SMS attempted. Explicit --send-one and reviewed live environment required.\n");
    exit(2);
}
require_once dirname(__DIR__) . '/app/autoload.php';
try {
    StaffActivationLiveDispatchGuard::requireEnvironment();
    $key = getenv('ECOLOT_STAFF_SMS_OUTBOX_KEY_B64');
    $raw = is_string($key) ? base64_decode($key, true) : false;
    if (!is_string($raw) || strlen($raw) !== 32) throw new DomainException('Outbox key unavailable.');
    unset($raw);
    $dbConfig = require APP_ROOT . '/config/database.php';
    if (($dbConfig['database'] ?? null) !== 'ecolot_lk') throw new DomainException('Configured database is not the approved target.');
    StaffActivationLiveDispatchGuard::requireProvider(require APP_ROOT . '/config/sms.php');
    $db = Database::connection();
    StaffActivationLiveDispatchGuard::requireDatabase($db);
    // Named lock is held across provider I/O; another worker exits without dispatching.
    // Row claim/receipt remains the authoritative per-job protection inside dispatcher.
    if ((int)$db->query("SELECT GET_LOCK('ecolot_lk_staff_sms_worker_v1', 0)")->fetchColumn() !== 1) {
        fwrite(STDERR, "Worker busy; no SMS attempted by this process.\n");
        exit(3);
    }
    $exitCode = 0;
    try {
        $result = (new StaffActivationSmsDispatcher($db, $key))->dispatchNext();
        if ($result === null) {
            echo "No pending job selected.\n";
        } else {
            echo json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
            if ($result['state'] === 'UNKNOWN') {
                fwrite(STDERR, "Uncertain provider outcome: reconcile before replacement. No automatic retry.\n");
                $exitCode = 4;
            }
        }
    } finally {
        $db->query("SELECT RELEASE_LOCK('ecolot_lk_staff_sms_worker_v1')");
    }
    exit($exitCode);
} catch (Throwable $error) {
    // Do not expose provider messages, exception payloads, credentials or applicant data.
    fwrite(STDERR, "Staff SMS worker stopped safely; inspect current outbox status before another attempt.\n");
    exit(1);
}
