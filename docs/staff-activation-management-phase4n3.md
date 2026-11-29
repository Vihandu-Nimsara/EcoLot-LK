# Phase 4N3 — activation management candidate

Adds authenticated, database-bound isolated activation history and replacement controls. POST requires CSRF, explicit fictional verification, reason and expected dispatch ID, validated under existing service transaction locks. No credentials shown; no SMS sent. Refresh/replay cannot reuse a stale dispatch ID. Read status is informational; reissue service is authoritative.

The GET/POST are unavailable unless ECOLOT_STAFF_REISSUE_TEST=1, actual selected database equals a named ecolot_test_* database, outbox key is configured and live flags are OFF. No production migration, flags or worker included. Production UI can show a link to an unavailable status page. No manual state transition is exposed: UNKNOWN/SENDING/CLAIMED stay blocked until a separately reviewed worker/reconciliation protocol establishes no active sender and trustworthy provider evidence. Do not change SQL state manually.

Run tests/staff-activation-management-phase4n3.php with the existing one-row fictional CSV from repository root. It creates and drops a new local disposable DB, uses fake transport only and checks actual controller submissions, rendering, stale forms and N1 regressions. Does not prove actual browser/HTTP routing, real concurrency, production operation or delivery.
