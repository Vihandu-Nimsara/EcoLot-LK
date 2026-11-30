# EcoLot LK — Phase 4E-C: Encrypted SMS Outbox (test-only)

## Purpose

Validate a persistent, crash-aware SMS dispatch state machine before enabling real SMS or creating staff accounts from the Admin UI. **Nothing in this package sends SMS, adds routes, runs a background worker, changes existing files, or migrates the real `ecolot_lk` database.**

The Phase 4E-B simulation sent immediately after Phase 4A account provisioning. That workflow has a crash gap because Phase 4A manages and commits its *own* transaction. A production implementation must refactor approved-account provisioning, hashed token creation and encrypted outbox insertion into **one database transaction**. Phase 4E-C does **not** claim to fix that integration gap: it provides a test-only outbox contract that can later be used inside that single transaction.

## Outbox schema and encryption

- `staff_activation_sms_outbox` references the request, PENDING account, activation token and authorized CEA Admin.
- The code is authenticated-encrypted using AES-256-GCM with a random 96-bit nonce, 128-bit tag and AAD bound to request/user/token identifiers. Only ciphertext, nonce, tag and a SHA-256 code fingerprint are stored. No plaintext activation code or SMS text goes into the database or audit logs.
- The **encryption key must never be stored in the database, repository, logs or HTML**. Tests generate a random 32-byte key in process memory. Losing the key means the staged message cannot be decrypted; key rotation needs a separate, reviewed plan.
- Row-level locks, a code fingerprint uniqueness constraint and a one-time claim receipt prevent accidental duplicate dispatch.

## Dispatch states

- `PENDING`: staged, but no provider call made.
- `CLAIMED`: a single worker has claimed the job. Crash or lost claim is **not automatically retried**.
- `SENDING`: an attempt has been durably marked started **before** calling a fake transport. Crash/timeout at this point leaves an unresolved job.
- `ACCEPTED`: the fake provider accepted the submission. **Not handset delivery.** Legacy `sms_delivery_status` is `QUEUED`.
- `REJECTED`: a definite fake-provider rejection. Legacy status is `FAILED`.
- `UNKNOWN`: ambiguous or manually reconciled outcome; no automatic resend.
- `CANCELLED`: reserved for future explicit cancellation; not part of current UI.

This is an **at-most-once automatic attempt**, not a guaranteed-delivery mechanism. Distinguish definite gateway rejection from timeouts, ambiguous HTTP results and failures after submission. Never report delivery from provider acceptance alone. Manual staff-facing messaging and token reissue require separate policies.

## Operational boundaries

- `StaffActivationSmsOutboxTest` requires **both** environment variable `ECOLOT_STAFF_OUTBOX_TEST=1` and a selected database with name matching `ecolot_test_*` for every method that changes state.
- The service **has no real Notify.lk call**. Its `simulateClaimed()` method takes an injected fake callback. Do not wire it to a real transport, HTTP controller, Admin button, cron job, or real activation page.
- It is a separate experimental path and does not supersede the Phase 4E-B simulation.
- The latest user application bearing `TEST-EMP-001` is **fictional**; do not approve it or create real staff credentials.
- No production schema migration or deletion of an actual database is part of this package.

## Tests

```bash
cd /opt/lampp/htdocs/EcoLot-LK
/opt/lampp/bin/php -l tests/support/StaffActivationSmsOutboxTest.php
/opt/lampp/bin/php -l tests/staff-activation-outbox.php
/opt/lampp/bin/php tests/staff-activation-outbox.php
git diff --check
```

The integration test creates a random isolated MariaDB database (`ecolot_test_staff_outbox_*`), imports fictional requests and performs transactions and simulated provider acceptance/rejection. In a finally block it deletes **only that random test database**. If the database cannot be created, do not alter `ecolot_lk` or relax guards.

## Before a production rollout

1. Refactor Phase 4A account creation and outbox stage to one transaction. The plaintext activation code must be encrypted and staged before transaction commit; never return it to a browser/Admin UI.
2. Use secret-management infrastructure for the AES key; define rotation, retention, access controls, data minimization and key-loss recovery.
3. Build a secure dispatcher with a constrained service identity, known provider endpoint, claim receipts, timeout handling, audit and explicit operator reconciliation. The current test-only service is **not** that production dispatcher.
4. Build status callbacks/reconciliation if the provider supports trusted delivery receipts. Provider-accepted is not delivered.
5. Design safe reissues: fresh code/hash/outbox row, old token invalidated, reviewed cooldown and limits, unknown outcomes reviewed first; avoid first-login code expiry from being silently renewed by delivery attempts.
6. Verify migration/backups, CSRF, Admin privileges, first-login rules, web session behavior, tests and non-Admin module regression checks before enabling creation.
7. Resolve branch drift (`feature/admin-user-management` is 7 commits behind `origin/dev`) carefully after the worktree is committed/backed up.
