# EcoLot LK — Phase 4J: Guarded First-Login Activation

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

## Installation

At repository root, using the ZIP extracted into `/tmp`:

```bash
python3 /tmp/EcoLot_Staff_Activation_Safety_Phase4J/apply.py --dry-run
python3 /tmp/EcoLot_Staff_Activation_Safety_Phase4J/apply.py
```

The installer checks SHA-256 of all three existing source files *before* any
changes, refuses overwriting new tests/docs, and backs up before updating.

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

## Outstanding release blockers (do not enable live flags yet)

1. Real database lacks activation and outbox tables; the current outbox migration
   is marked **TEST-ONLY; DO NOT APPLY** to `ecolot_lk`.
2. Notify.lk real sender ID, secure key custody and rotation, reconciliation,
   delivery failure handling, and operational approvals are still pending.
3. Admin account-create UI remains disabled; onboarding/import is not automated.
4. The current session authorization trusts session role; centralized staff
   session revocation/status revalidation needs assessment before rollout.
5. Imported testing request `TEST-EMP-001` is not proof of real employment.

Do not run production migration, provision a real account, enable SMS switches,
or enable `ECOLOT_STAFF_ACTIVATION_LIVE` during development.
