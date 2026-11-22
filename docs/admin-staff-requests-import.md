# EcoLot LK — Staff Account Requests: Backend Phase 1

## Scope and safety

This package adds **request intake only**: database migration, CSV parser/importer and tests. It does **not** modify `users`, create staff accounts, send real SMS, connect to Google APIs, or change Municipal Officer routes/views.

The importer defaults to **dry-run** and does not connect to a database. Database writes require BOTH `--write` and an explicit DB name beginning `ecolot_test_`. Production import remains disabled pending a verified end-to-end approval workflow.

## Google Form question labels

Create a form with these questions (including capitalization as shown):

| Question label | Format | Required |
| --- | --- | --- |
| Full Name | Short answer | Yes |
| Email Address | Email | Yes |
| Mobile Number | Short answer — Sri Lankan mobile | Yes |
| Requested Role | Multiple-choice: `Municipal Officer`, `Collector` | Yes |
| Local Authority / Organization | Short answer | Yes |
| Employee / Appointment Reference | Short answer | Yes |

`Timestamp` comes from the Google Sheets response export. Optional `Response ID` column may be provided by an approved integration; it is **not** a standard Google Forms CSV column. Do not ask applicants to provide a password, NIC scan, or sensitive credentials in this form. Applicant-provided job claims are **not proof of appointment**. The Admin must verify them independently before approval.

### CSV export

Use the linked response Google Sheet, ensure its Timestamp column is formatted **`YYYY-MM-DD HH:MM:SS` in Asia/Colombo local time**, then export **File → Download → Comma Separated Values (.csv)**. Form/spreadsheet locale-dependent date formats (e.g. `11/22/2026`) are deliberately rejected to prevent date ambiguity. You may need to prepare a separate export sheet with a normalized timestamp column before downloading, without changing submitted response data.

The importer expects the exact header labels listed in the sample CSV. Arbitrary extra columns are allowed; missing required columns are rejected. Email and phone are validated, roles whitelisted, and duplicate submissions prevented using `Response ID` when supplied or a best-effort timestamp+contact fallback. Corrections to prior responses must be handled explicitly rather than silently updating approved requests.

## Local validation (safe; no DB access)

```bash
cd /opt/lampp/htdocs/EcoLot-LK
/opt/lampp/bin/php tests/staff-account-requests-csv.php
/opt/lampp/bin/php scripts/import_staff_account_requests.php docs/samples/staff-account-requests-sample.csv
```

Expected: test PASS; `Valid unique rows: 2`, `Invalid rows: 0`, and `DRY RUN PASS: No database accessed or changed`.

## Migration review and disposable database test

The SQL in `database/migrations/20261122_staff_account_requests.sql` defines a new isolated requests table referencing existing `administrators`/`users` records. **Do not execute it against `ecolot_lk` until an approved rollout and backup.** For integration testing, prepare a disposable `ecolot_test_*` database containing the baseline `users` and `administrators` tables, then apply this SQL to that test database and run:

```bash
/opt/lampp/bin/php scripts/import_staff_account_requests.php \
  docs/samples/staff-account-requests-sample.csv \
  --write --db=ecolot_test_staff_requests_1
```

This command **cannot** write to `ecolot_lk` and refuses non-test names. Test with duplicate imports and invalid data before deployment. This package does not automatically create/drop test databases.

## Next implementation stage (not included)

1. Render real pending requests alongside the existing demo in Admin `/admin/users`, clearly separated until switching off demo mode.
2. Add CSRF-protected Admin-only approve/reject endpoints with official appointment verification, audit trail and concurrency protection.
3. Transactionally provision approved staff accounts; queue an expiring one-time activation code, rather than sending a reusable password through SMS.
4. Use a secure SMS gateway/provider for outbox delivery; verify account ownership and enforce first-login password setup.
5. Integrate Google Sheets via an authorized importer/API sync once production deployment and credentials are defined.

Personal data: keep actual Google Sheets CSV exports **outside the repository**, do not upload them to public GitHub, and restrict access to Admin-authorized personnel. Imported fields must be HTML-escaped when rendered.
