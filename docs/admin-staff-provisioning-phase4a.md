# EcoLot LK — Staff account provisioning (Phase 4A, backend only)

## Scope

This phase installs **a service, a token-table migration and a disposable-DB test**. It does not change Admin routes/views, Municipal Officer code, the original `AdminStaffService`, existing authentication code, or any records in `ecolot_lk`. The new service is **not wired to a button or route**. Do not invoke it against real account requests before delivery and activation are implemented.

## Why a new service?

`AdminStaffService::createStaff()` currently inserts an **ACTIVE** account with a temporary password. The current `AuthController::submitLogin()` does not check `must_change_password`, so connecting that service directly could allow access to the dashboard without setting a new password. This phase avoids that gap by creating **PENDING** accounts with a random, discarded password hash. They cannot log in using the normal login screen.

## Provisioning contract

`AdminApprovedStaffProvisioningService::provision($requestId, $adminId)`:

- Requires an active CEA Admin, an **APPROVED** request, reviewer metadata, an existing matching `STAFF_REQUEST_APPROVED` audit event, and no previously created user.
- Locks the Admin and request, then inserts `users` (`account_status = PENDING`, `must_change_password = 1`), the whitelisted staff role profile (`municipal_officers` or `collectors`), a `staff_activation_tokens` row containing **only a SHA-256 hash** of a cryptographically random 128-bit code, a `created_user_id` link, and an audit event.
- Leaves `sms_delivery_status = NOT_QUEUED`; sends nothing.
- Returns `activation_code` **once in memory**, only to a future *secure delivery adapter*. Do not log, flash, cache, copy to Admin page, or publish the code. Expiration is **24 hours**. A later activation flow must consume this code atomically and expire/reissue codes safely.
- All database writes are in a single transaction; any failure rolls back.
- Email/mobile collisions are rejected for manual reconciliation; never take over existing accounts.

## Security work still required BEFORE production provisioning

1. Add a rate-limited, CSRF-protected staff activation endpoint that verifies the activation code, binds it to the registered mobile, checks expiry/attempts, and atomically sets a new password, `account_status=ACTIVE`, `must_change_password=0`, `mobile_verified_at` (only after proven SMS possession), and `consumed_at`.
2. Implement authorized SMS delivery and failure/retry/reissue workflows. Avoid exposing activation codes in URLs/logs or storing plaintext codes; design delivery to avoid losing a code between transaction commit and sending.
3. Add an Admin-only POST `Create Account` action *after* testing activation + delivery, with double-submit protection and clear feedback. For now there is **no live button**.
4. Ensure login middleware and staff password-change behavior align with security policy; do not treat `must_change_password` as enforced until it actually is.
5. Test with real SMS gateway sandbox and a disposable MariaDB database before allowing any actual accounts.

The earlier demo request `TEST-EMP-001` is **fictional** and must not be treated as independently verified. This code does not approve it.

## Installation / validation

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
