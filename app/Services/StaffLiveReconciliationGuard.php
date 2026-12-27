<?php
declare(strict_types=1);

/** Operator-attested provider evidence, not automatic verification. */
final class StaffLiveReconciliationGuard
{
    public const FLAG = 'ECOLOT_STAFF_RECONCILIATION_LIVE';

    public static function requireEnvironment(): void
    {
        if (getenv(self::FLAG) !== '1') {
            throw new DomainException('Live reconciliation disabled.');
        }
        StaffLiveRecoveryGuard::requireEnvironment();
    }

    public static function requireEvidence(string $ref): void
    {
        if (preg_match('/^PROVIDER-[A-Z0-9-]{8,40}$/D', $ref) !== 1
            || preg_match('/(?:^|-)(?:TEST|DEMO|FAKE|SYNTHETIC)(?:-|$)/', $ref) === 1) {
            throw new DomainException('Restricted provider evidence case reference required.');
        }
    }
}
