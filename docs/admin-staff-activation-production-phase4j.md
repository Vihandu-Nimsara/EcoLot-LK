# Staff activation and security

## Current security contract

Use the integrated source and the [installation guide](staff-release-migrations-phase4n5.md). Historical phase ZIP installers are superseded. Live activation remains gated and requires a matching provider-accepted outbox record and possession of the code. HTTPS, CSRF, per-IP/per-mobile throttling, the token attempt limit, transactional consumption and audit, and normal login after redemption all apply. Staff with unfinished setup cannot log in. The shared session check and auth-version migration now revoke stale sessions. Keep provisioning, dispatch, activation, recovery and reconciliation gates independent. For current worker and failure procedures, use the [SMS guide](staff-crash-recovery-release.md). T11 live Notify.lk acceptance remains open.

**Status: production-candidate only. NOT APPROVED FOR LIVE ROLLOUT.**

Phase 4J introduces explicit provider-accepted SMS proof before a PENDING staff
account may be activated through the live code path. This does not mean the
provider confirmed handset delivery; code possession is proved during redemption.

- Existing Phase 4B `activate()` now refuses non-disposable databases.
- New `activateWithAcceptedSms()` only accepts an unconsumed code when a matching
  `staff_activation_sms_outbox` record with the same activation ID, user ID,
  code-hash snapshot and `ACCEPTED` state exists in the same transaction.
- HTTP POST remains disabled by default. The live path requires `ECOLOT_STAFF_ACTIVATION_LIVE=1`,
  `ECOLOT_STAFF_ACTIVATION_REVIEWED=1`, `ECOLOT_STAFF_ONBOARDING_DB` matching
  `DB_DATABASE` and the actual PDO database, plus HTTPS.
- Disposable test mode remains separate and requires
  `ECOLOT_TEST_STAFF_ACTIVATION=1` and `DB_DATABASE=ecolot_test_*`.
- Existing CSRF, per-IP/per-mobile limiter, 5-try token lockout, password setup,
  and transactional audit are preserved. Prefer Argon2id; bcrypt fallback has an
  explicit 72-byte password limit instead of silent truncation.
- SMS is never sent from the activation endpoint. No routes have changed.

## Tests

```bash
/opt/lampp/bin/php tests/staff-activation-production-guard-phase4j.php
/opt/lampp/bin/php tests/staff-accepted-sms-activation-phase4j.php
/opt/lampp/bin/php tests/staff-account-requests-activation.php
/opt/lampp/bin/php tests/staff-activation-route-contract.php
/opt/lampp/bin/php tests/staff-secure-dispatch-phase4i.php
/opt/lampp/bin/php tests/staff-production-staging-phase4h.php
git diff --check
```

The integration test creates and drops **only** a unique disposable
`ecolot_test_staff_activate_j_*` DB. It uses fake provider callbacks. It needs a
MariaDB-capable local PHP and test database permissions. It will never send real SMS.

## Release approval

Keep all live actions disabled until the target schema, approved sender, key custody, provider evidence procedures and recovery have been accepted. Fictional requests such as `TEST-EMP-001` must never become live accounts.

## Historical phase contracts and reproducible checks

The sections below preserve the original constraints, fixture commands and operational rationale. Statements about what was unimplemented or pending describe the phase at the time. Use the current sections above and linked guides for release decisions. Historical installer or live-operation examples confer no authorization.

### EcoLot LK — Phase 4B: Staff first-login activation (backend only)

Former source: `docs/admin-staff-activation-phase4b.md`.

#### Scope

This phase provides `StaffFirstLoginActivationService` and its disposable-database integration tests. It does **not** add a public activation page, route, controller, SMS integration, migration or production database writes. Municipal Officer pages and controllers are untouched.

#### Prerequisites

Phase 3 Admin request review and Phase 4A provisioning must be installed. The integration test creates an isolated MariaDB `ecolot_test_staff_activate_<random>` database, loads the baseline schema and both staff migrations, creates fictional approved requests/users, then drops the isolated database.

#### Contract

`(new StaffFirstLoginActivationService($pdo))->activate($mobile, $activationCode, $newPassword)`:

- Expects the **registered** normalized Sri Lankan mobile number, the 32-character hex invitation code returned *once* by Phase 4A, and a unique, strong password of 12–128 characters.
- Activation code is checked against its SHA-256 digest using constant-time comparison; plaintext is never written to the database or audit log.
- Uses a DB transaction and `FOR UPDATE` to prevent concurrent consumption. Code must be unconsumed, unexpired and have **fewer than five** failed guesses. Expiry is checked using DB-local `CURRENT_TIMESTAMP` (DB timezone configured to Asia/Colombo offset).
- Wrong code increments `attempt_count` **and commits** that increment, with the user remaining `PENDING`.
- Correct code atomically changes the staff user to `ACTIVE`, updates `password_hash`, sets `must_change_password=0`, marks token `consumed_at`, and writes `STAFF_ACCOUNT_ACTIVATED` to `audit_logs`. If audit insertion fails, all activation changes roll back.
- Returns only `user_id` and `role`; caller must not automatically authenticate the applicant. Direct them through the ordinary login route after successful activation.
- No automatic reset / resend exists yet. After expiry or lockout, an Admin-verified re-issue process must be designed; never bypass expiry or reset attempt counters manually on production.

#### Crucial security requirements before integrating with HTTP or deploying

1. **Real SMS delivery and recipient validation** must be implemented first. A code presented by an Admin, stored in a JS page, or logged is not proof of phone possession. Do not expose the provisioning `activation_code` through an Admin page or public API.
2. An HTTPS **unauthenticated activation form** will need route/controller, explicit per-IP and per-mobile rate limiting *in addition* to the five-failure DB lockout, CSRF protection, HTTPS-only session/cookie policies, generic errors and suitable password policies. Not included in Phase 4B.
3. No real `staff_activation_tokens` migration on `ecolot_lk` has been approved here. Do not run it yet; verify a restorable backup and the rollout plan first.
4. The older `AdminStaffService::createStaff()` still creates ACTIVE users with `must_change_password=1`, while the existing `AuthController` does not enforce that flag. **Never connect that older service to real Admin buttons**. Phase 4A provisions PENDING accounts, which cannot log in until Phase 4B activation.
5. Activation must never occur from `TEST-EMP-*` fictional requests. Test only in disposable databases.
6. `SHA-256(code)` is appropriate here because each one-time code has 128 bits of CSPRNG entropy; this is not a human password. User passwords use `password_hash()`.
7. Activation succeeds without setting `mobile_verified_at`. Set it only after a verified production SMS possession flow is proven, in a separately reviewed change.

#### Commands

```bash
php -l app/Services/StaffFirstLoginActivationService.php
php -l tests/staff-account-requests-activation.php
php tests/staff-account-requests-activation.php
```

Test execution is optional on a machine without disposable DB creation privileges; never work around that by pointing the test at the real `ecolot_lk` database.

### Phase 4C — Staff activation web UI, staging-only endpoint

Former source: `docs/admin-staff-activation-phase4c.md`.

#### Scope

- `GET /staff/activate`: public-facing form with CSRF token, mobile, one-time secret and password confirmation.
- `POST /staff/activate`: deliberately **disabled by default** and **blocked against `ecolot_lk` and every non-test database**.
- Uses Phase 4B `StaffFirstLoginActivationService` (expiry, 5-attempt lockout, atomic password setup and audit event) and existing IP/mobile `LoginRateLimiter`.
- Never transmits, persists, logs, or prepopulates an activation secret from Admin HTML.
- After successful disposable-test activation, redirects to regular `/login`, without automatic login.
- Guards old staff accounts with `must_change_password=1` against normal login until a separately authorized recovery/activation process exists.

#### Safety gate

A POST can be enabled **only** in an intentionally isolated environment where both:

1. `ECOLOT_TEST_STAFF_ACTIVATION=1`, and
2. `DB_DATABASE=ecolot_test_...` and the actual MariaDB `SELECT DATABASE()` equals that name.

Do not set either option for the real EcoLot LK database. The starter code is *not* an SMS provider, is not a complete end-to-end production integration, and does not create/reissue credentials.

#### Validation

```bash
/opt/lampp/bin/php -l app/Controllers/StaffActivationController.php
/opt/lampp/bin/php -l app/Views/auth/staff-activation.php
/opt/lampp/bin/php tests/staff-activation-route-contract.php
/opt/lampp/bin/php tests/staff-account-requests-activation.php
git diff --check
```

View the UI at `/staff/activate`. POST will display an unavailable message on the actual local `ecolot_lk` database; this is intentional.

#### Still required before production use

1. A verified SMS outbox/provider or equivalent approved secret-delivery mechanism, not admin HTML or console logs.
2. Safe lifecycle for delivery failures, expiry, retries and code reissue.
3. Admin-only CSRF-protected `Create Account` action linking an approved request to a PENDING user and outbox transaction.
4. Additional browser-driven integration/security tests on a disposable DB, including reverse proxy and HTTP rate limiting.
5. Operations guidance: a verified admin-assisted recovery process and DB backup/restore rehearsal.

The current `AdminStaffService::createStaff()` creates ACTIVE accounts with temporary passwords. **Do not connect or call that legacy method** in this workflow.

### EcoLot LK — Phase 4E-A: Staff activation SMS gateway contract

Former source: `docs/admin-staff-activation-sms-phase4e.md`.

#### Scope

This package adds an **isolated Notify.lk activation message adapter** and offline contract tests. It does **NOT** connect a real provisioning button, send a real SMS, change an Admin page, apply a migration, or modify `SmsGatewayService::sendRegistrationOtp()` (used by public-user/recycler registration). It reads the same `config/sms.php` settings and uses the existing `MobileNumber` and `SmsGatewayException` classes.

The delivery adapter deliberately refuses to send unless `ECOLOT_STAFF_SMS_SEND=1`, valid Notify.lk credentials and a non-demo Sender ID are configured. **Do not set the flag yet**. No production route/controller invokes the adapter. The test injects a fake transport, never uses the internet, and temporarily enables its flag only inside the test process.

#### Tests

```bash
/opt/lampp/bin/php -l app/Services/StaffActivationSmsGateway.php
/opt/lampp/bin/php -l tests/staff-activation-sms-gateway.php
/opt/lampp/bin/php tests/staff-activation-sms-gateway.php
git diff --check
```

#### Prerequisites for real delivery (not implemented)

1. Obtain and securely configure an **approved** Notify.lk Sender ID. Notify.lk forbids OTP messages using `NotifyDEMO`. Never post credentials to chat or commit them to Git.
2. Review and implement an atomic provisioning-to-send orchestration with recoverable delivery failures. Phase 4A currently returns the activation code only once after commit and stores its SHA-256 digest, so a lost/failed delivery cannot be resent without **rotating** the token and implementing a controlled reissue process.
3. Distinguish **provider accepted** from **delivered to handset**. The current request table has a `sms_delivery_status` enum, but it is NOT updated by this adapter. Do not claim delivery based only on the HTTP 200/`status:success` response.
4. Implement Admin-authorized retries/reissue with a bounded rate, token expiry, duplicate-send suppression, concurrent-send safety and auditable state changes. Avoid logging/revealing activation codes.
5. Connect account provisioning only when delivery and activation are verified together in disposable tests, apply the token migration with a verified backup, and review the currently test-only `/staff/activate` POST safety gate.

The 32-character hex token was designed as a **one-time secret**, not a six-digit OTP. Keep its format aligned with Phase 4B until provisioning, activation and SMS are migrated together; silently switching the SMS to a six-digit OTP would break activation and weaken entropy.

Notify.lk API docs: https://developer.notify.lk/api-endpoints/

### EcoLot LK — Phase 4E-C: Encrypted SMS Outbox (test-only)

Former source: `docs/admin-staff-sms-phase4ec.md`.

#### Purpose

Validate a persistent, crash-aware SMS dispatch state machine before enabling real SMS or creating staff accounts from the Admin UI. **Nothing in this package sends SMS, adds routes, runs a background worker, changes existing files, or migrates the real `ecolot_lk` database.**

The Phase 4E-B simulation sent immediately after Phase 4A account provisioning. That workflow has a crash gap because Phase 4A manages and commits its *own* transaction. A production implementation must refactor approved-account provisioning, hashed token creation and encrypted outbox insertion into **one database transaction**. Phase 4E-C does **not** claim to fix that integration gap: it provides a test-only outbox contract that can later be used inside that single transaction.

#### Outbox schema and encryption

- `staff_activation_sms_outbox` references the request, PENDING account, activation token and authorized CEA Admin.
- The code is authenticated-encrypted using AES-256-GCM with a random 96-bit nonce, 128-bit tag and AAD bound to request/user/token identifiers. Only ciphertext, nonce, tag and a SHA-256 code fingerprint are stored. No plaintext activation code or SMS text goes into the database or audit logs.
- The **encryption key must never be stored in the database, repository, logs or HTML**. Tests generate a random 32-byte key in process memory. Losing the key means the staged message cannot be decrypted; key rotation needs a separate, reviewed plan.
- Row-level locks, a code fingerprint uniqueness constraint and a one-time claim receipt prevent accidental duplicate dispatch.

#### Dispatch states

- `PENDING`: staged, but no provider call made.
- `CLAIMED`: a single worker has claimed the job. Crash or lost claim is **not automatically retried**.
- `SENDING`: an attempt has been durably marked started **before** calling a fake transport. Crash/timeout at this point leaves an unresolved job.
- `ACCEPTED`: the fake provider accepted the submission. **Not handset delivery.** Legacy `sms_delivery_status` is `QUEUED`.
- `REJECTED`: a definite fake-provider rejection. Legacy status is `FAILED`.
- `UNKNOWN`: ambiguous or manually reconciled outcome; no automatic resend.
- `CANCELLED`: reserved for future explicit cancellation; not part of current UI.

This is an **at-most-once automatic attempt**, not a guaranteed-delivery mechanism. Distinguish definite gateway rejection from timeouts, ambiguous HTTP results and failures after submission. Never report delivery from provider acceptance alone. Manual staff-facing messaging and token reissue require separate policies.

#### Operational boundaries

- `StaffActivationSmsOutboxTest` requires **both** environment variable `ECOLOT_STAFF_OUTBOX_TEST=1` and a selected database with name matching `ecolot_test_*` for every method that changes state.
- The service **has no real Notify.lk call**. Its `simulateClaimed()` method takes an injected fake callback. Do not wire it to a real transport, HTTP controller, Admin button, cron job, or real activation page.
- It is a separate experimental path and does not supersede the Phase 4E-B simulation.
- The latest user application bearing `TEST-EMP-001` is **fictional**; do not approve it or create real staff credentials.
- No production schema migration or deletion of an actual database is part of this package.

#### Tests

```bash
cd /opt/lampp/htdocs/EcoLot-LK
/opt/lampp/bin/php -l tests/support/StaffActivationSmsOutboxTest.php
/opt/lampp/bin/php -l tests/staff-activation-outbox.php
/opt/lampp/bin/php tests/staff-activation-outbox.php
git diff --check
```

The integration test creates a random isolated MariaDB database (`ecolot_test_staff_outbox_*`), imports fictional requests and performs transactions and simulated provider acceptance/rejection. In a finally block it deletes **only that random test database**. If the database cannot be created, do not alter `ecolot_lk` or relax guards.

#### Before a production rollout

1. Refactor Phase 4A account creation and outbox stage to one transaction. The plaintext activation code must be encrypted and staged before transaction commit; never return it to a browser/Admin UI.
2. Use secret-management infrastructure for the AES key; define rotation, retention, access controls, data minimization and key-loss recovery.
3. Build a secure dispatcher with a constrained service identity, known provider endpoint, claim receipts, timeout handling, audit and explicit operator reconciliation. The current test-only service is **not** that production dispatcher.
4. Build status callbacks/reconciliation if the provider supports trusted delivery receipts. Provider-accepted is not delivered.
5. Design safe reissues: fresh code/hash/outbox row, old token invalidated, reviewed cooldown and limits, unknown outcomes reviewed first; avoid first-login code expiry from being silently renewed by delivery attempts.
6. Verify migration/backups, CSRF, Admin privileges, first-login rules, web session behavior, tests and non-Admin module regression checks before enabling creation.
7. Resolve branch drift (`feature/admin-user-management` is 7 commits behind `origin/dev`) carefully after the worktree is committed/backed up.

### EcoLot LK — Phase 4H production-candidate atomic staging (DISABLED)

Former source: `docs/admin-staff-production-staging-phase4h.md`.

This patch addresses a specific transaction gap without promoting test-only
classes or enabling account creation in the Admin controller.

#### What is included

- `AdminApprovedStaffProvisioningService::stageApprovedWithEncryptedSms()`:
  atomically inserts PENDING account, role profile, activation-token hash, request link,
  audit events, and authenticated-encrypted SMS outbox job.
- `StaffActivationSmsOutboxWriter`: validates the approved pending account,
  verified audit, matching code hash, Admin, duplicate jobs and performs AES-256-GCM
  outbox staging using AAD compatible with the existing Phase 4E-C test contract.
- Disposable MariaDB integration test covering flags, DB binding, approval,
  duplicate calls, decryption, and a deliberately failed outbox insert rollback.

#### Security boundary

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

#### Validate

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

### EcoLot LK — Phase 4I secure dispatch candidate (NOT LIVE)

Former source: `docs/admin-staff-secure-dispatch-phase4i.md`.

This phase adds **one new, unconnected backend class**: `StaffActivationSmsDispatcher`.
It consumes Phase 4H encrypted outbox jobs in a *single-attempt* state machine. No controller,
HTTP route, cron, service worker, or live sender is enabled or installed by this patch.

#### Dispatch behavior

1. Check that configured database name exactly matches the connection and an explicit feature mode is enabled.
2. Select the **oldest `PENDING`** outbox job with `FOR UPDATE`.
3. Check approved request, matching account, unchanged mobile number, PENDING staff role,
   active queued-by CEA Admin, current unconsumed activation token, and ciphertext integrity.
4. **Commit `SENDING` and `attempt_count=1` before any provider I/O.** This protects against
   duplicate sends when a worker crashes after transmission.
5. Use the existing `StaffActivationSmsGateway` (if reviewed real mode is deliberately enabled),
   or an explicitly injected **fake** transport on disposable `ecolot_test_*` databases.
6. Persist `ACCEPTED`, `REJECTED`, or `UNKNOWN` with audit. Network exceptions/timeouts map
   to `UNKNOWN` because the provider may already have accepted the message.
7. Expired/invalid requests become `CANCELLED` **before** a transport call.

`ACCEPTED` **only means provider accepted the API request**, not handset delivery. The old
`staff_account_requests.sms_delivery_status` field cannot represent `UNKNOWN`; the outbox
state is the source of truth. For `UNKNOWN` the legacy field remains `QUEUED`, not `SENT`.

No **automatic retry, automated resend, or automatic recovery** is implemented. A process
crash after setting `SENDING`, a lost provider response, or a DB failure after API submission
requires *manual reconciliation*. Reissue must rotate the activation token and enforce
cooldown/limits in a separately reviewed flow. Do not reset these rows to `PENDING`.

#### Guardrails

The class is OFF by default. Fake-transport integration tests require:

- `ECOLOT_STAFF_ONBOARDING_DB=<exact disposable test database>`
- `ECOLOT_STAFF_DISPATCH_FAKE_TEST=1`
- A database name beginning `ecolot_test_` and **no** `ECOLOT_STAFF_DISPATCH_SEND=1`.

The test script creates a random disposable DB, configures the flags only for its own PHP
process, uses fake callbacks, and removes the DB in `finally`. It never touches `ecolot_lk`
or calls Notify.lk.

A real transport branch exists as an unconnected **candidate**, deliberately protected by
multiple explicit runtime flags (`ECOLOT_STAFF_DISPATCH_SEND`, `ECOLOT_STAFF_SMS_SEND`,
`ECOLOT_STAFF_DISPATCH_REVIEWED`) and an exact DB binding. **Do not set any of these flags**;
this branch has *not* been acceptance-tested against a real Notify.lk account.

The outbox key must be supplied from a secret manager outside Git/DB. There is no deployed
key storage, rotation, key-version field, operational recovery, or disaster-recovery process.
Do not print the key. Do not log the plaintext message, destination number, or provider body.

#### Still blocked before any real rollout

- `20261122_staff_activation_sms_outbox.sql` explicitly says TEST-ONLY: **do not migrate `ecolot_lk`.**
- Phase 4H stage service is guarded and the legacy `provision()` still self-commits.
- No worker/cron isolation, rate limiting, active monitoring, manual provider lookup / reconciliation,
  sender-ID approval, controlled outbox migration, key lifecycle, expiry/reissue UX, or safe activation POST.
- Admin Create Staff Account remains disabled. The real DB's fictional approved test request must never be provisioned.
- This phase **does not** change Recycler, Municipal Officer, or dashboard code.

#### Validation

```bash
/opt/lampp/bin/php -l app/Services/StaffActivationSmsDispatcher.php
/opt/lampp/bin/php -l tests/staff-secure-dispatch-phase4i.php
/opt/lampp/bin/php tests/staff-secure-dispatch-phase4i.php
/opt/lampp/bin/php tests/staff-production-staging-phase4h.php
/opt/lampp/bin/php tests/staff-atomic-provisioning.php
git diff --check
git status -sb
```

**NOT READY for live account creation or SMS.** No real migration, SMS, or activation is
performed by installation. Provider outcome can only be confirmed by controlled tests on
an approved sender account and documented reconciliation process.
