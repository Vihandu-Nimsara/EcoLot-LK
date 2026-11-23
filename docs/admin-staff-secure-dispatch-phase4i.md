# EcoLot LK — Phase 4I secure dispatch candidate (NOT LIVE)

This phase adds **one new, unconnected backend class**: `StaffActivationSmsDispatcher`.
It consumes Phase 4H encrypted outbox jobs in a *single-attempt* state machine. No controller,
HTTP route, cron, service worker, or live sender is enabled or installed by this patch.

## Dispatch behavior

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

## Guardrails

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

## Still blocked before any real rollout

- `20261122_staff_activation_sms_outbox.sql` explicitly says TEST-ONLY: **do not migrate `ecolot_lk`.**
- Phase 4H stage service is guarded and the legacy `provision()` still self-commits.
- No worker/cron isolation, rate limiting, active monitoring, manual provider lookup / reconciliation,
  sender-ID approval, controlled outbox migration, key lifecycle, expiry/reissue UX, or safe activation POST.
- Admin Create Staff Account remains disabled. The real DB's fictional approved test request must never be provisioned.
- This phase **does not** change Recycler, Municipal Officer, or dashboard code.

## Validation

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
