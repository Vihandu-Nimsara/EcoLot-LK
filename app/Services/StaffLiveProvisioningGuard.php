<?php
declare(strict_types=1);

/** Default-OFF live staging. Review flags are operator attestations, not evidence. */
final class StaffLiveProvisioningGuard
{
    public const REQUIRED = [
        'ECOLOT_STAFF_ADMIN_PROVISION_LIVE', 'ECOLOT_STAFF_ONBOARDING_STAGE',
        'ECOLOT_STAFF_RELEASE_REVIEWED', 'ECOLOT_STAFF_MIGRATIONS_REVIEWED',
        'ECOLOT_STAFF_DISPATCH_REVIEWED', 'ECOLOT_STAFF_ACTIVATION_LIVE',
        'ECOLOT_STAFF_ACTIVATION_REVIEWED', 'ECOLOT_STAFF_RECOVERY_REVIEWED',
    ];
    public const FORBIDDEN = [
        'ECOLOT_STAFF_ADMIN_PROVISION_TEST', 'ECOLOT_STAFF_REISSUE_TEST',
        'ECOLOT_STAFF_RECONCILE_TEST', 'ECOLOT_STAFF_RECONCILIATION_TEST',
        'ECOLOT_STAFF_ATOMIC_TEST', 'ECOLOT_STAFF_OUTBOX_TEST',
        'ECOLOT_TEST_STAFF_ACTIVATION', 'ECOLOT_STAFF_DISPATCH_FAKE_TEST',
        // The web process stages only. Actual dispatch flags belong to the CLI worker.
        'ECOLOT_STAFF_SMS_SEND', 'ECOLOT_STAFF_DISPATCH_SEND',
    ];

    public static function requireEnvironment(): string
    {
        if (getenv('DB_DATABASE') !== 'ecolot_lk'
            || getenv('ECOLOT_STAFF_ONBOARDING_DB') !== 'ecolot_lk'
            || !in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true)) {
            throw new DomainException('Live staging requires the approved database and HTTPS.');
        }
        foreach (self::REQUIRED as $flag) {
            if (getenv($flag) !== '1') throw new DomainException('Live staging release gates are closed.');
        }
        foreach (self::FORBIDDEN as $flag) {
            if (getenv($flag) === '1') throw new DomainException('Mixed staging modes are forbidden.');
        }
        $key = getenv('ECOLOT_STAFF_SMS_OUTBOX_KEY_B64');
        $raw = is_string($key) ? base64_decode($key, true) : false;
        if (!is_string($raw) || strlen($raw) !== 32 || !function_exists('openssl_encrypt')) {
            throw new DomainException('Live staging key unavailable.');
        }
        return $key;
    }

    public static function requireDatabase(PDO $db): void
    {
        StaffActivationLiveDispatchGuard::requireDatabase($db);
        $tables = $db->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('municipal_officers','collectors')")
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach (['municipal_officers','collectors'] as $table) {
            if (strcasecmp((string) ($tables[$table] ?? ''), 'InnoDB') !== 0) {
                throw new DomainException('Required staff profile schema is unavailable.');
            }
        }
    }
}
