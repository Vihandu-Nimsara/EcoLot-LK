# Phase 4N4 — isolated SMS reconciliation

This service is not connected to a production route, CLI or worker. It defaults to OFF. It requires `ECOLOT_STAFF_RECONCILIATION_TEST=1`, exact `ECOLOT_STAFF_ONBOARDING_DB` binding to a disposable `ecolot_test_*` database, and no enabled live activation/send flags. The caller supplies a synthetic `TEST-` evidence reference and a confirmed simulated outcome. The API cannot independently authenticate provider evidence; production evidence verification and operational authorization are release blockers.

Only the latest completed UNKNOWN attempt with matching current pending invitation/token can transition to ACCEPTED or REJECTED. The state change, legacy request status and audit record are atomic. ACCEPTED denotes provider acceptance, never handset delivery. REJECTED denotes confirmed rejection, never a timeout. The API never dispatches messages, resets a job to PENDING, changes the code, or activates accounts. A later explicitly authorized replacement follows the existing reissue cooldown and limits. The completion timestamp is reset to reconciliation time, so cooldown starts conservatively from that time.

SENDING and CLAIMED are intentionally not resolved by this API. A timeout, lack of a provider record, or absence of a receipt is not sufficient evidence of non-acceptance. Production recovery requires documented worker quiescence, independently correlated provider evidence, and a separately reviewed audited procedure. The current gateway returns no provider message identifier; do not assume a provider-side query or delivery receipt integration exists. Keep uncertain cases blocked when evidence cannot be established.

## Test
Run from repository root using one fictional Google Forms CSV, as for Phase 4L:

    /opt/lampp/bin/php tests/staff-sms-reconciliation-phase4n4.php /path/to/fictional.csv

The test creates and drops a randomly named local disposable DB, invokes fake transport only, checks both simulated outcomes, audit rollback, authorization, stale IDs, SENDING denial, no automatic resend, and activation after controlled replacement. No external calls. PHP 8.4 syntax verified during packaging; PHP 8.2/MariaDB execution remains pending.
