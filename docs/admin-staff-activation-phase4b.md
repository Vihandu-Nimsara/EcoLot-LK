# EcoLot LK — Phase 4B: Staff first-login activation (backend only)

## Scope

This phase provides `StaffFirstLoginActivationService` and its disposable-database integration tests. It does **not** add a public activation page, route, controller, SMS integration, migration or production database writes. Municipal Officer pages and controllers are untouched.

## Prerequisites

Phase 3 Admin request review and Phase 4A provisioning must be installed. The integration test creates an isolated MariaDB `ecolot_test_staff_activate_<random>` database, loads the baseline schema and both staff migrations, creates fictional approved requests/users, then drops the isolated database.

## Contract

`(new StaffFirstLoginActivationService($pdo))->activate($mobile, $activationCode, $newPassword)`:

- Expects the **registered** normalized Sri Lankan mobile number, the 32-character hex invitation code returned *once* by Phase 4A, and a unique, strong password of 12–128 characters.
- Activation code is checked against its SHA-256 digest using constant-time comparison; plaintext is never written to the database or audit log.
- Uses a DB transaction and `FOR UPDATE` to prevent concurrent consumption. Code must be unconsumed, unexpired and have **fewer than five** failed guesses. Expiry is checked using DB-local `CURRENT_TIMESTAMP` (DB timezone configured to Asia/Colombo offset).
- Wrong code increments `attempt_count` **and commits** that increment, with the user remaining `PENDING`.
- Correct code atomically changes the staff user to `ACTIVE`, updates `password_hash`, sets `must_change_password=0`, marks token `consumed_at`, and writes `STAFF_ACCOUNT_ACTIVATED` to `audit_logs`. If audit insertion fails, all activation changes roll back.
- Returns only `user_id` and `role`; caller must not automatically authenticate the applicant. Direct them through the ordinary login route after successful activation.
- No automatic reset / resend exists yet. After expiry or lockout, an Admin-verified re-issue process must be designed; never bypass expiry or reset attempt counters manually on production.

## Crucial security requirements before integrating with HTTP or deploying

1. **Real SMS delivery and recipient validation** must be implemented first. A code presented by an Admin, stored in a JS page, or logged is not proof of phone possession. Do not expose the provisioning `activation_code` through an Admin page or public API.
2. An HTTPS **unauthenticated activation form** will need route/controller, explicit per-IP and per-mobile rate limiting *in addition* to the five-failure DB lockout, CSRF protection, HTTPS-only session/cookie policies, generic errors and suitable password policies. Not included in Phase 4B.
3. No real `staff_activation_tokens` migration on `ecolot_lk` has been approved here. Do not run it yet; verify a restorable backup and the rollout plan first.
4. The older `AdminStaffService::createStaff()` still creates ACTIVE users with `must_change_password=1`, while the existing `AuthController` does not enforce that flag. **Never connect that older service to real Admin buttons**. Phase 4A provisions PENDING accounts, which cannot log in until Phase 4B activation.
5. Activation must never occur from `TEST-EMP-*` fictional requests. Test only in disposable databases.
6. `SHA-256(code)` is appropriate here because each one-time code has 128 bits of CSPRNG entropy; this is not a human password. User passwords use `password_hash()`.
7. Activation succeeds without setting `mobile_verified_at`. Set it only after a verified production SMS possession flow is proven, in a separately reviewed change.

## Commands

```bash
php -l app/Services/StaffFirstLoginActivationService.php
php -l tests/staff-account-requests-activation.php
php tests/staff-account-requests-activation.php
```

Test execution is optional on a machine without disposable DB creation privileges; never work around that by pointing the test at the real `ecolot_lk` database.
