# Staff regression validation

## Current regression commands

Use a verified isolated MariaDB server and the fictional single-row CSV accepted by the runner. Set the test server connection explicitly. Keep live notification credentials and switches out of the test environment.

```bash
/opt/lampp/bin/php tests/staff-concurrency-phase4n9.php
bash tests/run-staff-release-validation.sh /path/to/fictional.csv
/opt/lampp/bin/php tests/admin-staff-lifecycle.php
```

The crash maintenance service now provides a guarded SENDING-to-UNKNOWN transition; see the [current recovery procedure](staff-crash-recovery-release.md). Test results do not close T10 deployed compatibility or T11 live Notify.lk acceptance.

## Scope and current verdict
The latest 4N8 terminal report shows that offline live guards and isolated reconciliation passed. The release migration rehearsal and fake dispatch tests passed previously. These are not positive live-path acceptance. This candidate adds tests and a runbook only. It does not modify application services, enable flags, run real SMS, commit, or deploy.

## Run
Use PHP CLI 8.2 with PDO MySQL, OpenSSL, proc_open, and local test-database creation permissions. Use only the fictional CSV already validated. Run the new race test first, then the consolidated runner. The runner clears onboarding environment flags only in its own process. The tests use disposable databases and fake transports; existing tests require the repository's sample CSV and fixture files.

The concurrency harness starts independent PHP processes and PDO sessions behind a start barrier. It races provisioning, dispatch, reissue and activation, verifies durable row/audit counts, simulates an exit inside fake transport after the SENDING commit, and checks named-lock contention. A race is a bounded test, not a proof of every possible interleaving. The worker lock uses a disposable lock name. Fixture code/key values travel through private process pipes and are not printed. The child is terminated on timeout; cleanup drops only the exact newly created disposable schema. No actual provider calls. If any test fails, stop, retain the terminal output, and do not advance release flags.

## Crash containment is not crash recovery
The dispatcher commits SENDING before provider I/O; a process exit or outcome-write failure can leave that row SENDING. A subsequent dispatcher does not reclaim it. This prevents automatic duplicate sends but can strand the invitation. Existing reconciliation accepts only completed UNKNOWN rows with finished_at, and cannot resolve SENDING. The test intentionally expects this fail-closed behavior. A timeout or free advisory lock does not prove the previous process stopped: the connection can disappear while a provider request continues.

Production response: stop new worker invocations, verify the original process and all other worker processes are stopped independently of database locks, preserve the dispatch record, obtain a provider case that identifies the specific submission, verify the current token and account, and escalate to the release operator. Do not infer rejection from absence of delivery or elapsed time; do not reset to PENDING, manually change status, delete the job, or reissue while uncertain. The guarded maintenance transition handles eligible SENDING rows only; CLAIMED remains blocked. If the evidence remains inconclusive, keep the invitation blocked and handle the case offline.

## Remaining release acceptance (one consolidated checklist)
- Run the new concurrency test and consolidated regression on the exact checked-out source. Review actual MariaDB results, not merely syntax.
- Audit and close the stranded-worker recovery gap and review lock scope, mixed-mode guards, failure handling, and production route exposure. Evidence and identity references are operator attestations, not automatic provider/identity verification. Define an explicit escalation policy for exhausted replacements, wrong registered mobile, lost encryption key and unresolvable provider outcomes.
- Inspect production schema metadata read-only, review backup/restore, and obtain authorization before applying the two reviewed additive DDL statements. Check partial-DDL recovery and exact constraints. Do not equate clean test schema with production schema compatibility.
- Confirm HTTPS, role authorization, outbox encryption key storage and recovery, provider account/sender approval, and separate web vs CLI flags. Keep all live actions disabled until authorized. Do not paste credentials, applicant data or SMS codes into chat or git.
- Execute controlled positive live-path acceptance with a consenting test recipient, separately approved DB writes and SMS; verify actual handset receipt and password activation/login. Verify recovery and provider evidence operationally. No live acceptance is implied by this test package.
- Check git diff and changed paths, explicitly exclude scripts/import_staff_account_requests_local.php and all CSVs/credentials, review teammate boundaries, and obtain approval before commit/PR.

## Historical phase contracts and reproducible checks

The sections below preserve the original constraints, fixture commands and operational rationale. Statements about what was unimplemented or pending describe the phase at the time. Use the current sections above and linked guides for release decisions. Historical installer or live-operation examples confer no authorization.

### Phase 4F — Test-only atomic staff account + encrypted SMS outbox

Former source: `docs/admin-staff-atomic-phase4f.md`.

**Scope:** Existing `AdminApprovedStaffProvisioningService::provision()` standalone behavior is preserved. A guarded `provisionWithinAtomicTestTransaction()` seam can be called only inside a caller-owned transaction, with `ECOLOT_STAFF_ATOMIC_TEST=1` and a `ecolot_test_*` MariaDB database. `AtomicApprovedStaffProvisioningTest` orchestrates that seam and the existing `StaffActivationSmsOutboxTest::stageWithinTransaction()` using the *same* PDO connection and a single transaction.

**Atomicity boundary:** PENDING user, staff profile, hashed activation token, request linkage, provisioning audit event, encrypted outbox job, staging audit event. Any SQL failure causes rollback. The caller gets only IDs and role, never the plaintext activation code. All contacts/test fixtures are fictional.

**Security boundaries:** Existing SMS outbox itself remains disposable-test-only and cannot send real SMS. This phase does not implement a production dispatcher, scheduling, automatic resends, key rotation, secure server key storage, real SMS or production account creation. No production UI/routes are connected. Do not execute the activation/outbox migrations against `ecolot_lk` for this test.

**Run:**

```bash
/opt/lampp/bin/php -l app/Services/AdminApprovedStaffProvisioningService.php
/opt/lampp/bin/php -l tests/support/AtomicApprovedStaffProvisioningTest.php
/opt/lampp/bin/php -l tests/staff-atomic-provisioning.php
/opt/lampp/bin/php tests/staff-atomic-provisioning.php
/opt/lampp/bin/php tests/staff-account-requests-provisioning.php
git diff --check
```

The test script alone creates a randomized `ecolot_test_staff_atomic_*` database, applies the base schema and three test migrations, imports fictitious requests, and deletes the disposable database in `finally`. It tests the default-off guard, authorization, approval checks, atomic success, duplicate prevention, outbox failure rollback, officer and collector profiles, no plaintext returned, fake-provider dispatch only, and absence of real SMS.

**Before production rollout**: do not simply remove guards. Design authenticated Admin POST and CSRF, authorization and verification policy, outbox crypto key management, sensitive logs suppression, secure worker dispatch/reconciliation, provider configuration and delivery receipts, expired token recovery, account lifecycle policy, integration/race tests, operational backup/restore and staging review. Current 4A standalone service remains capable of committing PENDING accounts and must not be directly wired to the Admin button.

### Phase 4E-B — Delivery simulation (not production)

Former source: `docs/admin-staff-sms-phase4eb.md`.

This integration exercise validates the transition from an approved, audited staff request to a PENDING account, transient activation code, simulated submission outcome, and a manual rejection-only token reissue. Tests use injected fake transport and disposable databases. There are no HTTP routes or real SMS sends.

##### Hard stop before production

A provider-accepted response does not prove handset delivery. A timeout is ambiguous and must not be treated as a definite rejection. To prevent account lockout or duplicate SMS and permit safe recovery after a crash, production needs a persisted dispatch/outbox state machine before enabling any Admin provisioning button. Reusing the raw `AdminStaffService::createStaff` is prohibited because it immediately activates users.

The current `staff_account_requests.sms_delivery_status` is suitable for a simple display, not a complete multi-attempt delivery ledger. Do not claim this simulation is the finished delivery integration.
