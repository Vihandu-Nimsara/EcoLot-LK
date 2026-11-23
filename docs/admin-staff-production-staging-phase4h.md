# EcoLot LK — Phase 4H production-candidate atomic staging (DISABLED)

This patch addresses a specific transaction gap without promoting test-only
classes or enabling account creation in the Admin controller.

## What is included

- `AdminApprovedStaffProvisioningService::stageApprovedWithEncryptedSms()`:
  atomically inserts PENDING account, role profile, activation-token hash, request link,
  audit events, and authenticated-encrypted SMS outbox job.
- `StaffActivationSmsOutboxWriter`: validates the approved pending account,
  verified audit, matching code hash, Admin, duplicate jobs and performs AES-256-GCM
  outbox staging using AAD compatible with the existing Phase 4E-C test contract.
- Disposable MariaDB integration test covering flags, DB binding, approval,
  duplicate calls, decryption, and a deliberately failed outbox insert rollback.

## Security boundary

The new entry point is OFF by default. It requires BOTH:
`ECOLOT_STAFF_ONBOARDING_STAGE=1` and
`ECOLOT_STAFF_ONBOARDING_DB=<exact database selected on PDO>`.
It additionally requires a 32-byte base64 encryption key, passed as an argument.
For testing, the test generates an ephemeral key and temporarily sets the flags
for a uniquely created `ecolot_test_*` DB. Do not set these flags on the live
application or use them against `ecolot_lk` yet.

Nothing here creates an HTTP route, sends SMS, enables an Admin button,
activates staff accounts, or applies migrations. Existing `provision()` and
`provisionWithinAtomicTestTransaction()` remain unchanged for regression tests.

**Not production-ready:** the legacy `provision()` still permits a separately
committed account without an outbox when explicitly called. No reviewed production
SMS dispatcher, provider reconciliation, delivery-rate controls, encrypted key
rotation, expiry/reissue controls, ops runbook, or controlled migration rollout.
The 4E-C outbox SQL still has TEST-ONLY warning. An honest readiness report remains NOT READY.

## Validate

```bash
php -l app/Services/AdminApprovedStaffProvisioningService.php
php -l app/Services/StaffActivationSmsOutboxWriter.php
php -l tests/staff-production-staging-phase4h.php
php tests/staff-production-staging-phase4h.php
php tests/staff-atomic-provisioning.php
php tests/staff-account-requests-provisioning.php
git diff --check
```

Do not send real SMS or stage the approved test request #1 from the local database.
The tests run in disposable DBs and clean up themselves.
