# Staff onboarding and administration

## Current administration workflow

Import validated responses, review each request, and verify the official appointment, role and registered mobile before provisioning. An authorized Admin stages an approved request for a PENDING account with an encrypted outbox job. The provisioning transaction revalidates the request and Admin independently of the informational readiness endpoint. Keep SMS send flags out of the web process. Use Activation Management for authorized recovery and evidence reconciliation. Use the Staff directory to review deactivation impact; preserve history and existing assignment safeguards. No supported reactivation or automatic reassignment is available. See the activation, deployment and recovery guides below.

## Scope and safety

Open Admin → User Management → Account Requests to review persisted requests. The supported workflow is independent appointment verification, an audited approval or rejection, guarded atomic provisioning of a pending account and an encrypted outbox job, provider dispatch, and one-time password setup. Staff Management handles active staff contact edits and controlled deactivation separately. The login form exposes the application link when configured.

- [Staff first-login security](admin-staff-activation-production-phase4j.md)
- [Database installation and migration review](staff-release-migrations-phase4n5.md)
- [Worker configuration, crash recovery, reissue and reconciliation](staff-crash-recovery-release.md)
- [Disposable release validation and remaining live acceptance](staff-final-technical-validation-phase4n9.md)

Use the canonical schema for a new environment. For an existing deployment, rehearse the reviewed Staff migrations and the session-revocation migration before deploying the matching application code. Leave all live flags off until the release owner has verified the environment and provider. Earlier phase documents record the implementation history.

The importer defaults to **dry-run** and does not connect to a database. Database writes require BOTH `--write` and an explicit DB name beginning `ecolot_test_`. Production import remains disabled pending a verified end-to-end approval workflow.

## Google Form question labels

Create a form with these questions (including capitalization as shown):

| Question label | Format | Required |
| --- | --- | --- |
| Full Name | Short answer | Yes |
| Email Address | Email | Yes |
| Mobile Number | Short answer — Sri Lankan mobile | Yes |
| Requested Role | Multiple-choice: `Municipal Officer`, `Collector` | Yes |
| Local Authority / Organization | Short answer | Yes |
| Employee / Appointment Reference | Short answer | Yes |

`Timestamp` comes from the Google Sheets response export. Optional `Response ID` column may be provided by an approved integration; it is **not** a standard Google Forms CSV column. Do not ask applicants to provide a password, NIC scan, or sensitive credentials in this form. Applicant-provided job claims are **not proof of appointment**. The Admin must verify them independently before approval.

### CSV export

Use the linked response Google Sheet, ensure its Timestamp column is formatted **`YYYY-MM-DD HH:MM:SS` in Asia/Colombo local time**, then export **File → Download → Comma Separated Values (.csv)**. Form/spreadsheet locale-dependent date formats (e.g. `11/22/2026`) are deliberately rejected to prevent date ambiguity. You may need to prepare a separate export sheet with a normalized timestamp column before downloading, without changing submitted response data.

The importer expects the exact header labels listed in the sample CSV. Arbitrary extra columns are allowed; missing required columns are rejected. Email and phone are validated, roles whitelisted, and duplicate submissions prevented using `Response ID` when supplied or a best-effort timestamp+contact fallback. Corrections to prior responses must be handled explicitly rather than silently updating approved requests.

## Local validation (safe; no DB access)

```bash
cd /opt/lampp/htdocs/EcoLot-LK
/opt/lampp/bin/php tests/staff-account-requests-csv.php
/opt/lampp/bin/php scripts/import_staff_account_requests.php docs/samples/staff-account-requests-sample.csv
```

Expected: test PASS; `Valid unique rows: 2`, `Invalid rows: 0`, and `DRY RUN PASS: No database accessed or changed`.

## Migration review and disposable database test

The SQL in `database/migrations/20261122_staff_account_requests.sql` defines a new isolated requests table referencing existing `administrators`/`users` records. **Do not execute it against `ecolot_lk` until an approved rollout and backup.** For integration testing, prepare a disposable `ecolot_test_*` database containing the baseline `users` and `administrators` tables, then apply this SQL to that test database and run:

```bash
/opt/lampp/bin/php scripts/import_staff_account_requests.php \
  docs/samples/staff-account-requests-sample.csv \
  --write --db=ecolot_test_staff_requests_1
```

This command **cannot** write to `ecolot_lk` and refuses non-test names. Test with duplicate imports and invalid data before deployment. This package does not automatically create/drop test databases.

## Disposable end-to-end acceptance

Use a verified disposable MariaDB instance and exactly one fictional Google Forms CSV row. Run `bash tests/run-staff-release-validation.sh /path/to/fictional.csv` for the guarded release suite and `tests/admin-staff-lifecycle.php` for HTTP account management and session checks. Positive live delivery requires separate approval and operational acceptance.

Personal data: keep actual Google Sheets CSV exports **outside the repository**, do not upload them to public GitHub, and restrict access to Admin-authorized personnel. Imported fields must be HTML-escaped when rendered.

## Historical phase contracts and reproducible checks

The sections below preserve the original constraints, fixture commands and operational rationale. Statements about what was unimplemented or pending describe the phase at the time. Use the current sections above and linked guides for release decisions. Historical installer or live-operation examples confer no authorization.

### EcoLot LK — Staff account provisioning (Phase 4A, backend only)

Former source: `docs/admin-staff-provisioning-phase4a.md`.

#### Scope

This phase installs **a service, a token-table migration and a disposable-DB test**. It does not change Admin routes/views, Municipal Officer code, the original `AdminStaffService`, existing authentication code, or any records in `ecolot_lk`. The new service is **not wired to a button or route**. Do not invoke it against real account requests before delivery and activation are implemented.

#### Why a new service?

`AdminStaffService::createStaff()` currently inserts an **ACTIVE** account with a temporary password. The current `AuthController::submitLogin()` does not check `must_change_password`, so connecting that service directly could allow access to the dashboard without setting a new password. This phase avoids that gap by creating **PENDING** accounts with a random, discarded password hash. They cannot log in using the normal login screen.

#### Provisioning contract

`AdminApprovedStaffProvisioningService::provision($requestId, $adminId)`:

- Requires an active CEA Admin, an **APPROVED** request, reviewer metadata, an existing matching `STAFF_REQUEST_APPROVED` audit event, and no previously created user.
- Locks the Admin and request, then inserts `users` (`account_status = PENDING`, `must_change_password = 1`), the whitelisted staff role profile (`municipal_officers` or `collectors`), a `staff_activation_tokens` row containing **only a SHA-256 hash** of a cryptographically random 128-bit code, a `created_user_id` link, and an audit event.
- Leaves `sms_delivery_status = NOT_QUEUED`; sends nothing.
- Returns `activation_code` **once in memory**, only to a future *secure delivery adapter*. Do not log, flash, cache, copy to Admin page, or publish the code. Expiration is **24 hours**. A later activation flow must consume this code atomically and expire/reissue codes safely.
- All database writes are in a single transaction; any failure rolls back.
- Email/mobile collisions are rejected for manual reconciliation; never take over existing accounts.

#### Security work still required BEFORE production provisioning

1. Add a rate-limited, CSRF-protected staff activation endpoint that verifies the activation code, binds it to the registered mobile, checks expiry/attempts, and atomically sets a new password, `account_status=ACTIVE`, `must_change_password=0`, `mobile_verified_at` (only after proven SMS possession), and `consumed_at`.
2. Implement authorized SMS delivery and failure/retry/reissue workflows. Avoid exposing activation codes in URLs/logs or storing plaintext codes; design delivery to avoid losing a code between transaction commit and sending.
3. Add an Admin-only POST `Create Account` action *after* testing activation + delivery, with double-submit protection and clear feedback. For now there is **no live button**.
4. Ensure login middleware and staff password-change behavior align with security policy; do not treat `must_change_password` as enforced until it actually is.
5. Test with real SMS gateway sandbox and a disposable MariaDB database before allowing any actual accounts.

The earlier demo request `TEST-EMP-001` is **fictional** and must not be treated as independently verified. This code does not approve it.

#### Installation / validation

```bash
cd /opt/lampp/htdocs/EcoLot-LK || exit 1
python3 /tmp/EcoLot_Staff_Provisioning_Phase4A/apply.py --dry-run
# Only on DRY RUN PASS:
python3 /tmp/EcoLot_Staff_Provisioning_Phase4A/apply.py
/opt/lampp/bin/php -l app/Services/AdminApprovedStaffProvisioningService.php
/opt/lampp/bin/php -l tests/staff-account-requests-provisioning.php
/opt/lampp/bin/php tests/staff-account-requests-provisioning.php
git diff --check
```

The integration test alone creates a random `ecolot_test_staff_provision_*` database, loads baseline and both request/activation migrations, seeds fictional Admins, uses the existing Phase 3 review service, validates staff creation and rollback, and drops only the database it created. **Do not manually run the new migration against `ecolot_lk` yet.**

> Note: The one-time token in Phase 4A is a long code designed for future secure delivery, not a simple 6-digit OTP. The SMS recipient and activation UX will be finalized in Phase 4B.

### Phase 4N3 — activation management candidate

Former source: `docs/staff-activation-management-phase4n3.md`.

Adds authenticated, database-bound isolated activation history and replacement controls. POST requires CSRF, explicit fictional verification, reason and expected dispatch ID, validated under existing service transaction locks. No credentials shown; no SMS sent. Refresh/replay cannot reuse a stale dispatch ID. Read status is informational; reissue service is authoritative.

The GET/POST are unavailable unless ECOLOT_STAFF_REISSUE_TEST=1, actual selected database equals a named ecolot_test_* database, outbox key is configured and live flags are OFF. No production migration, flags or worker included. Production UI can show a link to an unavailable status page. No manual state transition is exposed: UNKNOWN/SENDING/CLAIMED stay blocked until a separately reviewed worker/reconciliation protocol establishes no active sender and trustworthy provider evidence. Do not change SQL state manually.

Run tests/staff-activation-management-phase4n3.php with the existing one-row fictional CSV from repository root. It creates and drops a new local disposable DB, uses fake transport only and checks actual controller submissions, rendering, stale forms and N1 regressions. Does not prove actual browser/HTTP routing, real concurrency, production operation or delivery.

### Phase 4N6-B: live provisioning candidate (not enabled)

Former source: `docs/staff-live-provisioning-phase4n6b.md`.

Live staging uses separate explicit confirmation, HTTPS, exact configured and connected `ecolot_lk`, transactional-table presence, a valid server-side encryption key and independent environment review gates. The existing test path and legacy guards remain. No sending is performed by the web action. Review flags attest decisions, not actual evidence. No flags are to be set during this patch or its offline tests.

Before enabling: production schema and backups reviewed and migrated; real browser/HTTP and simultaneous submission acceptance; approved Notify.lk sender and controlled dispatch; production recovery and reconciliation available and operationally reviewed; HTTPS and configuration verified; key storage and retention procedures approved. Never set `ECOLOT_STAFF_RECOVERY_REVIEWED` until the recovery/reconciliation controls have actually been implemented and verified. The web process must not have SMS send flags. Keep the worker separate. The historical readiness API remains informational and denies creation; the write service independently revalidates approval and admin in its transaction. No production operation has been tested by the supplied offline test. Runtime engine checks are not a substitute for migration/schema comparison.

Emergency stop: disable live provisioning in web configuration and reload the web service; stop worker and disable its send gates separately. Do not drop populated token/outbox tables or requeue uncertain jobs. Preserve the encryption key and audit records. Existing PENDING accounts require a controlled recovery procedure.
