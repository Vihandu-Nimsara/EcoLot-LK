# Phase 4C — Staff activation web UI, staging-only endpoint

## Scope

- `GET /staff/activate`: public-facing form with CSRF token, mobile, one-time secret and password confirmation.
- `POST /staff/activate`: deliberately **disabled by default** and **blocked against `ecolot_lk` and every non-test database**.
- Uses Phase 4B `StaffFirstLoginActivationService` (expiry, 5-attempt lockout, atomic password setup and audit event) and existing IP/mobile `LoginRateLimiter`.
- Never transmits, persists, logs, or prepopulates an activation secret from Admin HTML.
- After successful disposable-test activation, redirects to regular `/login`, without automatic login.
- Guards old staff accounts with `must_change_password=1` against normal login until a separately authorized recovery/activation process exists.

## Safety gate

A POST can be enabled **only** in an intentionally isolated environment where both:

1. `ECOLOT_TEST_STAFF_ACTIVATION=1`, and
2. `DB_DATABASE=ecolot_test_...` and the actual MariaDB `SELECT DATABASE()` equals that name.

Do not set either option for the real EcoLot LK database. The starter code is *not* an SMS provider, is not a complete end-to-end production integration, and does not create/reissue credentials.

## Validation

```bash
/opt/lampp/bin/php -l app/Controllers/StaffActivationController.php
/opt/lampp/bin/php -l app/Views/auth/staff-activation.php
/opt/lampp/bin/php tests/staff-activation-route-contract.php
/opt/lampp/bin/php tests/staff-account-requests-activation.php
git diff --check
```

View the UI at `/staff/activate`. POST will display an unavailable message on the actual local `ecolot_lk` database; this is intentional.

## Still required before production use

1. A verified SMS outbox/provider or equivalent approved secret-delivery mechanism, not admin HTML or console logs.
2. Safe lifecycle for delivery failures, expiry, retries and code reissue.
3. Admin-only CSRF-protected `Create Account` action linking an approved request to a PENDING user and outbox transaction.
4. Additional browser-driven integration/security tests on a disposable DB, including reverse proxy and HTTP rate limiting.
5. Operations guidance: a verified admin-assisted recovery process and DB backup/restore rehearsal.

The current `AdminStaffService::createStaff()` creates ACTIVE accounts with temporary passwords. **Do not connect or call that legacy method** in this workflow.
