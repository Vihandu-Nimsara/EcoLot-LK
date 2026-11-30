# Phase 4F — Test-only atomic staff account + encrypted SMS outbox

**Scope:** Existing `AdminApprovedStaffProvisioningService::provision()` standalone behavior is preserved. A guarded `provisionWithinAtomicTestTransaction()` seam can be called only inside a caller-owned transaction, with `ECOLOT_STAFF_ATOMIC_TEST=1` and a `ecolot_test_*` MariaDB database. `AtomicApprovedStaffProvisioningTest` orchestrates that seam and the existing `StaffActivationSmsOutboxTest::stageWithinTransaction()` using the *same* PDO connection and a single transaction.

**Atomicity boundary:** PENDING user, staff profile, hashed activation token, request linkage, provisioning audit event, encrypted outbox job, staging audit event. Any SQL failure causes rollback. The caller gets only IDs and role, never the plaintext activation code. All contacts/test fixtures are fictional.

**Security boundaries:** Existing SMS outbox itself remains disposable-test-only and cannot send real SMS. This phase does not implement a production dispatcher, scheduling, automatic resends, key rotation, secure server key storage, real SMS or production account creation. No production UI/routes are connected. Do not execute the activation/outbox migrations against `ecolot_lk` for this test.

**Run:**

```bash
/opt/lampp/bin/php -l app/Services/AdminApprovedStaffProvisioningService.php
/opt/lampp/bin/php -l tests/support/AtomicApprovedStaffProvisioningTest.php
/opt/lampp/bin/php -l tests/staff-atomic-provisioning.php
/opt/lampp/bin/php tests/staff-atomic-provisioning.php
/opt/lampp/bin/php tests/staff-account-requests-provisioning.php
git diff --check
```

The test script alone creates a randomized `ecolot_test_staff_atomic_*` database, applies the base schema and three test migrations, imports fictitious requests, and deletes the disposable database in `finally`. It tests the default-off guard, authorization, approval checks, atomic success, duplicate prevention, outbox failure rollback, officer and collector profiles, no plaintext returned, fake-provider dispatch only, and absence of real SMS.

**Before production rollout**: do not simply remove guards. Design authenticated Admin POST and CSRF, authorization and verification policy, outbox crypto key management, sensitive logs suppression, secure worker dispatch/reconciliation, provider configuration and delivery receipts, expired token recovery, account lifecycle policy, integration/race tests, operational backup/restore and staging review. Current 4A standalone service remains capable of committing PENDING accounts and must not be directly wired to the Admin button.
