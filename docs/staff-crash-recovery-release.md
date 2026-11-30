# Staff SMS recovery and reconciliation

## Current operator decision sequence

Use the separate CLI worker only after operational approval. The default invocation does not open the database. Explicit `--send-one` can send real SMS. Leave live flags off during validation. Keep send flags out of the web process, use an approved Notify.lk sender and a protected 32-byte outbox key, and retain the key while outstanding encrypted jobs exist.

Inspect the exact dispatch. Quiesce and verify all worker processes before approved crash maintenance for an eligible SENDING job. CLAIMED remains blocked. The maintenance command below parks an eligible job as UNKNOWN; it does not retry or infer rejection. For UNKNOWN, resolve only the latest finished, single-attempt dispatch bound to the current pending account and token, using independently matched provider evidence. An active Admin attests the exact case in Activation Management under the distinct reconciliation gate. ACCEPTED means provider acceptance. Timeouts and nonreceipt are insufficient for REJECTED. Keep ambiguous cases blocked. Stage a replacement only after independently verifying staff identity and registered mobile, under the distinct recovery gate, with the confirmed latest dispatch, existing cooldown and lifetime cap. Never edit delivery or token state directly.

Do not enable live flags yet. `SENDING` is a durable claim, not evidence of provider acceptance/rejection. Stop all worker processes on every host, stop schedulers, disable send flags in every process environment and independently verify no old worker can resume or submit. Record incident evidence securely. The advisory lock only serializes cooperating DB sessions: a lost connection can release it while a process is still alive. It is not proof of process death. If uncertain, leave SENDING untouched. The CLI action records an operator attestation, not automatic proof. Never use direct SQL, reset to PENDING, or infer rejection from timeout.

Maintenance command (only after independent approval, never during tests): `php scripts/staff_sms_crash_recovery.php --park-unknown-confirm-all-workers-stopped REQUEST_ID DISPATCH_ID ADMIN_ID INCIDENT-CASE123456`. Use a restricted OS operator account; supplied administrator ID is an attribution to the verified active administrator authorizing maintenance, not authentication of the CLI user. Exact DB binding, live maintenance flag and release/migration/dispatch/recovery reviews required. Send/test flags must remain OFF. The service uses the same named lock as the worker; live direct dispatcher callers must now own it. Only current eligible SENDING rows with one durable attempt are accepted; changes to UNKNOWN and QUEUED and audit commit together. No provider call, token rotation or retry. CLAIMED remains blocked (current dispatcher never produces it); unexpected states require incident investigation.

After parking, independently correlate provider evidence to the exact dispatch via the approved operations channel. Only then use existing Admin reconciliation UI to record acceptance or rejection. No delivery claim. If no authoritative evidence is available, leave UNKNOWN blocked and escalate. A new code can only be staged under existing recovery rules.

Run updated isolated concurrency test and consolidated validation. Production maintenance not executed; positive live path requires deployment review.

## Historical phase contracts and reproducible checks

The sections below preserve the original constraints, fixture commands and operational rationale. Statements about what was unimplemented or pending describe the phase at the time. Use the current sections above and linked guides for release decisions. Historical installer or live-operation examples confer no authorization.

### Phase 4N1 — isolated activation recovery candidate

Former source: `docs/staff-activation-reissue-phase4n1.md`.

NOT a production release. No route, worker, migrations, or live flags are changed.

Reissue rotates the existing pending invitation in one transaction, stages a fresh AES-256-GCM encrypted outbox entry and writes an audit event. Old outbox records are retained; their hash snapshots no longer match the current token. The old code is not resent. The service requires an active administrator, matching approved request, pending user and mobile, approval and provisioning audits, exact disposable DB binding, and an explicit process-local test flag. It denies live SMS and live activation switches.

Proposed operational limits (not yet approved for production): 15 minutes after the latest terminal job, at most two reissues per initial invitation. LOST_CODE requires ACCEPTED (provider acceptance, not delivery); EXPIRED requires expired token; LOCKED requires five failed attempts; DELIVERY_FAILED requires REJECTED or CANCELLED. All historical jobs must be terminal and consistent. PENDING, CLAIMED, SENDING and UNKNOWN block recovery. This is intentionally conservative: expired unsent jobs must first be cancelled by the dispatcher, and uncertain jobs need a separately implemented and reviewed reconciliation process. No automatic retry. The same configured encryption key must be available to staging and dispatch; key rotation is not implemented. Never publish a code or key.

The CLI regression test uses one fictional Google Forms CSV, the existing Phase 4L setup and fake callbacks, and creates/drops a new disposable database. It checks lost-code rotation, cooldown, denial, injected failure rollback, history, duplicate protection, reissue cap, old code rejection and new activation. PHP syntax was checked offline; MariaDB assertions and concurrency remain unexecuted at packaging time. Positive expired/locked/rejected/cancelled cases, concurrent reissue/dispatch/activation, audit failure, and real HTTP authorization must be added/verified before exposure. No test data should be committed.

Next release slices: audit and close legacy direct-create call sites; add controlled reconciliation and key lifecycle; integrate recovery in Admin with CSRF and re-verification of identity/appointment; add production schema review and rehearsal, default-OFF production guards, single-attempt CLI worker, production acceptance. Never enable production provisioning or SMS solely on this test's result.

### Phase 4N4 — isolated SMS reconciliation

Former source: `docs/staff-sms-reconciliation-phase4n4.md`.

This service is not connected to a production route, CLI or worker. It defaults to OFF. It requires `ECOLOT_STAFF_RECONCILIATION_TEST=1`, exact `ECOLOT_STAFF_ONBOARDING_DB` binding to a disposable `ecolot_test_*` database, and no enabled live activation/send flags. The caller supplies a synthetic `TEST-` evidence reference and a confirmed simulated outcome. The API cannot independently authenticate provider evidence; production evidence verification and operational authorization are release blockers.

Only the latest completed UNKNOWN attempt with matching current pending invitation/token can transition to ACCEPTED or REJECTED. The state change, legacy request status and audit record are atomic. ACCEPTED denotes provider acceptance, never handset delivery. REJECTED denotes confirmed rejection, never a timeout. The API never dispatches messages, resets a job to PENDING, changes the code, or activates accounts. A later explicitly authorized replacement follows the existing reissue cooldown and limits. The completion timestamp is reset to reconciliation time, so cooldown starts conservatively from that time.

SENDING and CLAIMED are intentionally not resolved by this API. A timeout, lack of a provider record, or absence of a receipt is not sufficient evidence of non-acceptance. Production recovery requires documented worker quiescence, independently correlated provider evidence, and a separately reviewed audited procedure. The current gateway returns no provider message identifier; do not assume a provider-side query or delivery receipt integration exists. Keep uncertain cases blocked when evidence cannot be established.

#### Test
Run from repository root using one fictional Google Forms CSV, as for Phase 4L:

    /opt/lampp/bin/php tests/staff-sms-reconciliation-phase4n4.php /path/to/fictional.csv

The test creates and drops a randomly named local disposable DB, invokes fake transport only, checks both simulated outcomes, audit rollback, authorization, stale IDs, SENDING denial, no automatic resend, and activation after controlled replacement. No external calls. PHP 8.4 syntax verified during packaging; PHP 8.2/MariaDB execution remains pending.

### Phase 4N6 — guarded single-job SMS worker (review candidate)

Former source: `docs/staff-live-worker-phase4n6.md`.

Do not set live flags or run the live worker yet. No cron or scheduler is installed. The default invocation exits without opening the database. `--send-one` is reserved for separately approved operations; it may send a real SMS. It is not a dry-run.

The production gate requires the exact `ecolot_lk` binding and CLI, explicit release/migration/dispatch/activation approvals, send flags, and no mixed test flags. The worker checks provider configuration, configured and selected database, transactional tables, and a 32-byte outbox key before dispatch. The actual migration/schema comparison and approval evidence are operational prerequisites, not established by these flags or table checks. Provider approval must be verified independently. Store key and credentials outside Git and web root in protected process configuration; never in commands, logs, screenshots, or shell history. Do not rotate the key with outstanding encrypted jobs. Existing single-attempt dispatcher retains durable claim and receipt ownership. Worker serializes cooperating runners using a DB advisory lock. Direct service callers still have row-level claim guards; do not run alternate workers. No automatic retries; on UNKNOWN, SENDING, errors, or process loss inspect the dispatch and provider evidence; do not requeue or infer rejection. Stop future invocations and disable send flags as emergency stop; an already in-flight call cannot be recalled. SMS text no longer promises 24 hours after dispatch (expiry starts at staging).

Production provisioning, recovery/reconciliation authorization, provider evidence verification, HTTPS and operational sign-off are separate release blockers. No live usage until those are complete. Existing test-only provisioning and UI are intentionally unchanged. Tests: run offline worker guard test and existing phase4i fake transport and gateway regressions in approved disposable environments. Advisory-lock and concurrency behavior require real MariaDB rehearsal; live provider acceptance/delivery requires separate approval.

### Phase 4N7 — guarded production replacement staging candidate

Former source: `docs/staff-live-recovery-phase4n7.md`.

Do not enable release flags or run migrations on the basis of this patch.
This introduces a distinct default-OFF web recovery switch
`ECOLOT_STAFF_RECOVERY_LIVE`, in addition to the release/migration/dispatch/
activation/recovery review gates. Real DB binding and HTTPS are required;
web-process dispatch flags and test flags are forbidden. Disabling new
account provisioning does not prevent independently authorized recovery.

The existing Admin session, active administrator DB check, CSRF, explicit
confirmation, latest dispatch ID and transactional token rotation remain
required. An opaque VERIFY- case reference must correspond to a restricted
institutional verification record. Format validation does not authenticate
evidence. Before enabling, define who may verify an official appointment,
identity and registered mobile via independently obtained official contacts,
where records are retained, who audits them, and how access is restricted.
Never record credentials, SMS bodies, or personal identifiers in the case ID.

No automatic resend. Existing cooldown and lifetime cap remain. Any
UNKNOWN/SENDING/CLAIMED or other unresolved dispatch blocks replacement.
Production reconciliation is NOT implemented: synthetic test references
are not sufficient. Do not override DB rows or set recovery/release approval
flags until a verified provider-evidence and crash-recovery process has been
accepted, tested and documented.

Tests: offline guard/UI contracts, followed locally by existing disposable
Phase 4N3/4N4 suites. Positive live writes, real HTTP end-to-end, concurrent
requests and provider delivery are not established by these tests.

### Phase 4N8 — Operator-attested live reconciliation (candidate)

Former source: `docs/staff-live-reconciliation-phase4n8.md`.

Default OFF. Only the latest finished UNKNOWN dispatch, exactly one attempt, linked to the current PENDING account and token, can be resolved. Existing row locks and atomic audit/status changes are reused. No transport calls, no retry, no delivery claim. A fresh code requires the separate recovery workflow and its limits. All existing live recovery prerequisites apply, plus `ECOLOT_STAFF_RECONCILIATION_LIVE=1` in the web process only. Never set send flags in the web process. Do not enable any release flags yet.

#### Evidence procedure (requires operational approval)

1. Independently match the provider's definitive submission outcome to the exact dispatch. Use restricted provider records or authenticated support confirmation. Match destination, sender, timing and unique provider correlation if available. Where correlation is ambiguous, leave UNKNOWN unchanged. No provider API or evidence store is integrated by this patch; an opaque case reference is not proof of authenticity.
2. Record the original evidence, dispatch ID, reviewer identity, outcome and justification in the institution's restricted case system. Do not copy codes, credentials, SMS contents or personal details into the app or shared logs. Use `PROVIDER-` followed by an opaque uppercase case ID of 8–40 letters/digits/hyphens. Synthetic references are not permitted in live mode.
3. A verified active Admin opens Activation Management, selects the definitive outcome, provides the evidence case ID and explicitly attests the match. ACCEPTED is not handset delivery. REJECTED requires positive evidence of rejection/no acceptance; absence of a log, timeouts or nonreceipt do not prove rejection. Check the resulting state and audit entry. Do not use this operation to force a resend.
4. If appropriate, independently verify staff identity and stage a replacement via the existing recovery action after the cooldown. No automatic dispatch.

#### Unresolved crash states and operational prerequisites

SENDING and CLAIMED remain fail-closed. A worker crash may strand a job; this patch does not authorize editing those states. Define and test a separate crash-recovery protocol (worker quiescence, exact job evidence and locking); do not use direct SQL to bypass safeguards. No automatic recovery or actual provider evidence verification is claimed. Before production authorization, establish an approved evidence process and test real provider correlation, concurrency, crash handling, HTTPS and schema compatibility. Production writes and live SMS require separate approval. Run existing Phase 4N4 isolated transaction regression and Phase 4N7 offline guard tests in addition to the new offline test. No positive live DB mutation was tested in preparation of this candidate.
