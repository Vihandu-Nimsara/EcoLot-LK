<?php
declare(strict_types=1);

/** Live-only release checks. Environment flags attest operator approval, not evidence. */
final class StaffActivationLiveDispatchGuard
{
    public static function requireEnvironment(): void
    {
        if (PHP_SAPI !== 'cli' || getenv('ECOLOT_STAFF_ONBOARDING_DB') !== 'ecolot_lk') {
            throw new DomainException('Live staff SMS requires CLI and the exact approved database.');
        }
        foreach (['ECOLOT_STAFF_RELEASE_REVIEWED', 'ECOLOT_STAFF_MIGRATIONS_REVIEWED',
            'ECOLOT_STAFF_DISPATCH_REVIEWED', 'ECOLOT_STAFF_DISPATCH_SEND', 'ECOLOT_STAFF_SMS_SEND',
            'ECOLOT_STAFF_ACTIVATION_LIVE', 'ECOLOT_STAFF_ACTIVATION_REVIEWED'] as $flag) {
            if (getenv($flag) !== '1') throw new DomainException('Live staff SMS release gates are closed.');
        }
        foreach (['ECOLOT_STAFF_DISPATCH_FAKE_TEST', 'ECOLOT_TEST_STAFF_ACTIVATION',
            'ECOLOT_STAFF_ADMIN_PROVISION_TEST', 'ECOLOT_STAFF_REISSUE_TEST',
            'ECOLOT_STAFF_ATOMIC_TEST', 'ECOLOT_STAFF_OUTBOX_TEST'] as $flag) {
            if (getenv($flag) === '1') throw new DomainException('Test and live modes must not be mixed.');
        }
    }

    public static function requireProvider(array $config): void
    {
        foreach (['endpoint', 'user_id', 'api_key', 'sender_id'] as $field) {
            if (!isset($config[$field]) || !is_scalar($config[$field]) || trim((string)$config[$field]) === '') {
                throw new DomainException('Staff SMS provider configuration is incomplete.');
            }
        }
        if ($config['endpoint'] !== 'https://app.notify.lk/api/v1/send'
            || strcasecmp(trim((string)$config['sender_id']), 'NotifyDEMO') === 0) {
            throw new DomainException('Staff SMS provider configuration is not approved.');
        }
        if (!function_exists('curl_init') || !function_exists('openssl_decrypt')) {
            throw new DomainException('Required SMS transport extensions are unavailable.');
        }
    }

    public static function requireDatabase(PDO $db): void
    {
        if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'ecolot_lk') {
            throw new DomainException('Live staff SMS database mismatch.');
        }
        $tables = $db->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('users','administrators','audit_logs',
            'staff_account_requests','staff_activation_tokens','staff_activation_sms_outbox')")
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach (['users','administrators','audit_logs','staff_account_requests',
            'staff_activation_tokens','staff_activation_sms_outbox'] as $table) {
            if (strcasecmp((string)($tables[$table] ?? ''), 'InnoDB') !== 0) {
                throw new DomainException('Required transactional staff schema is unavailable.');
            }
        }
    }
}
