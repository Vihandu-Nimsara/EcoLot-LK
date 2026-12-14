# Staff installation and deployment

## Integrated release installation

For fresh installation use `database/schema.sql` and the selected baseline seed. Docker's initializer mounts only `database/schema.sql` and `database/seed.sql`. Staff tables require the separately reviewed Staff SQL sequence: requests, activation tokens, then SMS outbox. The migration files are `20261122_staff_account_requests.sql`, `20261122_staff_activation_tokens.sql`, and `20261122_staff_activation_sms_outbox.sql` under `database/migrations/`. On upgrades apply `database/migrations/20261130_user_session_revocation.sql` before serving the version-dependent application. The fresh canonical schema already includes the version column and trigger. The strict release SQL below is retained for the reviewed deployment procedure and fixtures; do not apply both forms blindly. Confirm actual target metadata and approved ordering. T10 deployed legacy and deployed-engine acceptance remain open.

### Deployment file selection

| Class | Tracked paths |
| --- | --- |
| Runtime | `app/`, `config/`, `public/`, `routes/`, root `.htaccess`, and writable `storage/logs/` and `storage/uploads/` (keep the directory markers where useful). Serve from `public/`. |
| Installation and migrations | `database/schema.sql`, `database/seed.sql`, `database/migrations/`, both strict Staff release SQL files in this guide, and `Dockerfile`, `.dockerignore`, `docker-compose.yml`, `docker/apache.conf` for Docker deployments. |
| Operations | `bin/close-expired-campaigns.php`, `scripts/import_staff_account_requests.php`, `scripts/staff_activation_sms_worker.php`, `scripts/staff_sms_crash_recovery.php`, the root README and the onboarding, activation, installation and recovery guides. Preserve CLI and live-operation guards. |
| Development documentation | Validation guide, other design and project references in `docs/`, `deliverables/`, `tools/`, and local launchers. Retain them in source. |
| Tests and support | `tests/`, including `tests/support/` and the release runner. Retain in source, outside the operational package. |
| Demonstration fixtures | `database/demo/` and `docs/samples/`. Keep fictional data outside production. |

Run `scripts/staff_onboarding_readiness.php` from a matching source checkout with `tests/support/AtomicApprovedStaffProvisioningTest.php` and `tests/support/StaffActivationSmsOutboxTest.php` present. The diagnostic checks both files. The development checkout may include tests alongside the application; the Compose bind mount mounts that checkout. Keep private importers, applicant data, credentials and local configuration outside the deployment selection.

**Not authorized for production execution.** SQL is deliberately under `docs/`, outside the migration directory. Existing historical test fixtures remain unchanged. There is no deploy script or flag change in this package.

## Candidate SQL
1. `staff-release-activation-tokens-phase4n5.sql`
2. `staff-release-sms-outbox-phase4n5.sql`

The table definitions are copied from the tested historical SQL, except `CREATE TABLE IF NOT EXISTS` becomes `CREATE TABLE`. This avoids silently accepting an incompatible pre-existing table. Prerequisites: compatible InnoDB `users`, `administrators`, `staff_account_requests`, `audit_logs`, and existing baseline profile/auth schema. Neither candidate modifies existing rows or creates accounts. These are review candidates, not new automatic migrations.

## Rehearsal
From the repository root, run `/opt/lampp/bin/php tests/staff-release-migrations-phase4n5.php`. It creates a fresh local disposable schema, loads the pinned baseline and request fixture, creates a fictional administrator/request, applies the reviewed DDL in sequence, checks constraints/engines/duplicate DDL failure and existing data preservation, then attempts cleanup. It never uses the configured live database name. No real data, SMS, or provider credentials are used. If cleanup fails, inspect only the exact reported test DB name.

## Production procedure — pending separate approval
* Review the actual target metadata (column types, indexes, FKs, engines, schema dependencies and existing activation/outbox table status) read-only. If either target table exists, stop and review; do not drop it or assume compatibility. Do not infer production compatibility from a clean-schema rehearsal.
* Obtain authorized, encrypted/restricted DB backup and rehearse restore on separate infrastructure. Approve a maintenance window and separate least-privilege migration identity. Verify exact DB and server before any DDL, all onboarding/activation/dispatch flags OFF, workers stopped, and no pending application transactions.
* Apply reviewed SQL in order only after explicit approval. DDL may implicitly commit in MariaDB/MySQL; if the second statement fails, the first may remain. Stop, inspect metadata and preserve evidence. Do not automatically retry, drop tables or restore over new production data. Before traffic, approved rollback may remove only confirmed-empty newly created tables in reverse order; after data exists, prefer an reviewed forward fix or explicitly approved restore plan.
* Verify schema and existing application regression tests; leave live account staging, activation and dispatch OFF until production authorization, operational worker, real evidence reconciliation and end-to-end acceptance are separately approved.

No proof of live SMS acceptance/delivery is provided by this package. No production DDL executed. No production-ready verdict claimed.

## Historical phase contracts and reproducible checks

The sections below preserve the original constraints, fixture commands and operational rationale. Statements about what was unimplemented or pending describe the phase at the time. Use the current sections above and linked guides for release decisions. Historical installer or live-operation examples confer no authorization.

### EcoLot LK — Phase 4G: Staff Onboarding Production Preflight

Former source: `docs/staff-production-readiness-phase4g.md`.

This is a **read-only readiness check**, not a production release. It adds only a CLI inventory, an offline contract test and this guide. It does not change Controllers, routes, database schema or Municipal Officer features.

Run `php scripts/staff_onboarding_readiness.php` to inspect the selected configured DB via SELECT statements only. To avoid any DB connection, run with `--offline`; add `--json` for machine-readable output.

#### What was verified in prior phases

- CSV parsing/import, Admin review/audit, PENDING staff creation and one-time activation passed disposable-MariaDB tests.
- Encrypted SMS outbox and the atomic account+outbox transaction passed **fake-transport** disposable tests.
- No live SMS gateway integration or activation POST has been promoted to production.

#### Blocking release work

1. Refactor test-only `AtomicApprovedStaffProvisioningTest` / `StaffActivationSmsOutboxTest` into reviewable production services without copying or bypassing test DB guards. Preserve transactional account+encrypted outbox enqueue; never deliver SMS within the DB transaction.
2. Prepare and verify migrations/backups for `staff_activation_tokens` and `staff_activation_sms_outbox` on an approved staging database before any real deployment. **Do not apply them to `ecolot_lk` merely because this preflight detects they are missing.**
3. Provide provider configuration, approved sender ID, encryption key management, credential rotation, a single-worker dispatcher and manual reconciliation for unknown SMS outcomes. Provider acceptance is **not** handset delivery.
4. Secure the Admin provisioning POST with role authorization, CSRF validation, idempotency, rate limiting, proper audit logging, and positive verification of the specific request. Retain `PENDING` until activation.
5. Release the staff activation POST only after end-to-end delivery is exercised on staging and its own security/rate-limit tests pass. Use disposable/fictional applicants for testing.
6. Decide whether Google Sheets automation will be API sync, webhook or scheduled import; current flow is manual CSV with intentionally restricted writes.
7. Reconcile Git branch (`origin/dev` is 7 commits ahead in the latest user output) only after checkpointing work; never `git restore .` or blindly pull over mixed staged/unstaged changes.

#### Safety limits

- Never enable `ECOLOT_STAFF_SMS_SEND=1` or the test-only flags on the live database.
- Avoid approving `TEST-EMP-*` test applicants or creating live accounts for fictional users.
- Do not commit secrets, CSVs containing applicant contact details or SQL backups to Git.
- The preflight inventory's flag checks describe the **CLI process environment**, not Apache's configuration.
