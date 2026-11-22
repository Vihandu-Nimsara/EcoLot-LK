# EcoLot LK — Phase 4G: Staff Onboarding Production Preflight

This is a **read-only readiness check**, not a production release. It adds only a CLI inventory, an offline contract test and this guide. It does not change Controllers, routes, database schema or Municipal Officer features.

Run `php scripts/staff_onboarding_readiness.php` to inspect the selected configured DB via SELECT statements only. To avoid any DB connection, run with `--offline`; add `--json` for machine-readable output.

## What was verified in prior phases

- CSV parsing/import, Admin review/audit, PENDING staff creation and one-time activation passed disposable-MariaDB tests.
- Encrypted SMS outbox and the atomic account+outbox transaction passed **fake-transport** disposable tests.
- No live SMS gateway integration or activation POST has been promoted to production.

## Blocking release work

1. Refactor test-only `AtomicApprovedStaffProvisioningTest` / `StaffActivationSmsOutboxTest` into reviewable production services without copying or bypassing test DB guards. Preserve transactional account+encrypted outbox enqueue; never deliver SMS within the DB transaction.
2. Prepare and verify migrations/backups for `staff_activation_tokens` and `staff_activation_sms_outbox` on an approved staging database before any real deployment. **Do not apply them to `ecolot_lk` merely because this preflight detects they are missing.**
3. Provide provider configuration, approved sender ID, encryption key management, credential rotation, a single-worker dispatcher and manual reconciliation for unknown SMS outcomes. Provider acceptance is **not** handset delivery.
4. Secure the Admin provisioning POST with role authorization, CSRF validation, idempotency, rate limiting, proper audit logging, and positive verification of the specific request. Retain `PENDING` until activation.
5. Release the staff activation POST only after end-to-end delivery is exercised on staging and its own security/rate-limit tests pass. Use disposable/fictional applicants for testing.
6. Decide whether Google Sheets automation will be API sync, webhook or scheduled import; current flow is manual CSV with intentionally restricted writes.
7. Reconcile Git branch (`origin/dev` is 7 commits ahead in the latest user output) only after checkpointing work; never `git restore .` or blindly pull over mixed staged/unstaged changes.

## Safety limits

- Never enable `ECOLOT_STAFF_SMS_SEND=1` or the test-only flags on the live database.
- Avoid approving `TEST-EMP-*` test applicants or creating live accounts for fictional users.
- Do not commit secrets, CSVs containing applicant contact details or SQL backups to Git.
- The preflight inventory's flag checks describe the **CLI process environment**, not Apache's configuration.
