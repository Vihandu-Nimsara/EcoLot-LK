<?php
declare(strict_types=1);

/** Independent, default-off recovery gate. Does not authorize provider reconciliation. */
final class StaffLiveRecoveryGuard
{
    public const REQUIRED = [
        'ECOLOT_STAFF_RECOVERY_LIVE',
        'ECOLOT_STAFF_RELEASE_REVIEWED', 'ECOLOT_STAFF_MIGRATIONS_REVIEWED',
        'ECOLOT_STAFF_DISPATCH_REVIEWED', 'ECOLOT_STAFF_ACTIVATION_LIVE',
        'ECOLOT_STAFF_ACTIVATION_REVIEWED', 'ECOLOT_STAFF_RECOVERY_REVIEWED',
    ];

    public static function requireEnvironment(): string
    {
        if (getenv('DB_DATABASE') !== 'ecolot_lk'
            || getenv('ECOLOT_STAFF_ONBOARDING_DB') !== 'ecolot_lk'
            || !in_array(strtolower((string)($_SERVER['HTTPS'] ?? '')), ['on','1'], true)) {
            throw new DomainException('Live recovery requires the approved database and HTTPS.');
        }
        foreach (self::REQUIRED as $flag) {
            if (getenv($flag) !== '1') throw new DomainException('Live recovery release gates are closed.');
        }
        foreach (StaffLiveProvisioningGuard::FORBIDDEN as $flag) {
            if (getenv($flag) === '1') throw new DomainException('Mixed recovery modes are forbidden.');
        }
        $key = getenv('ECOLOT_STAFF_SMS_OUTBOX_KEY_B64');
        $raw = is_string($key) ? base64_decode($key, true) : false;
        if (!is_string($raw) || strlen($raw) !== 32 || !function_exists('openssl_encrypt')) {
            throw new DomainException('Live recovery key unavailable.');
        }
        return $key;
    }

    public static function requireDatabase(PDO $db): void
    {
        StaffLiveProvisioningGuard::requireDatabase($db);
    }

    /** Opaque case ID only; format validation is not evidence authenticity verification. */
    public static function requireVerification(?string $ref): void
    {
        if ($ref === null || preg_match('/^VERIFY-[A-Z0-9-]{8,40}$/D', $ref) !== 1
            || str_starts_with($ref, 'VERIFY-TEST-')) {
            throw new DomainException('Independent identity verification case reference required.');
        }
    }
}
