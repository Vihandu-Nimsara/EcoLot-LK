# Phase 4N5 — additive release DDL review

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
