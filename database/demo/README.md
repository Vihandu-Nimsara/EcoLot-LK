# Recycler bid development fixture

Use only a separate local database named `ecolot_demo_<name>`. Never import this into production. No existing seed or schema is changed by the fixture.

1. Create the development database. Import a **copy** of `database/schema.sql` with its `CREATE DATABASE` and `USE` database names changed to that development name; retain every table, constraint and trigger.
2. Set `DB_DATABASE` to that database, your normal `DB_HOST`/`DB_PORT`/`DB_USERNAME`/`DB_PASSWORD`, `ECOLOT_DEMO_FIXTURE=1`, and `ECOLOT_DEMO_PASSWORD` to a local demo password.
3. Run `php database/demo/recycler-bids-fixture.php`. The output gives the new recycler login mobile number and numeric E-Lot ID. Set the same DB configuration for the web application, then log in with that mobile and password.

The fixture creates isolated, uniquely named accounts, reviewed current licences, matching verified scope and approved recycling activity and capability, a HIGH-risk lot and a request → assigned collection → officer-verified collected item provenance chain. A second recycler submits Rs. 1,000. The primary recycler has no bid, allowing create → revise below Rs. 1,000 → withdraw demonstrations. Dates are relative to the database clock. Each invocation creates new database records in one transaction and writes a uniquely named synthetic PDF to `storage/uploads/recycler-licenses/`. Use disposable writable storage for regression runs because database rollback does not remove the PDF. Demo scheduling is synthetic.

`php tests/recycler-bids.php` runs security/validation checks plus the existing regression runner, whose Recycler dashboard now requires a database with the current schema. Use the isolated test database for this runner and `tests/otp-locking.php` too. Use a PHP runtime with `mbstring` and `pdo_mysql` (the local XAMPP runtime is `/opt/lampp/bin/php`). The integration suite uses an explicitly supplied isolated database named `ecolot_test_*` and the same schema import procedure:

```
ECOLOT_BID_TEST=1 DB_DATABASE=ecolot_test_bids php tests/recycler-bids-integration.php
```

Integration tests commit fixture rows because the service owns transactions. Use a disposable database; the script does not delete it or run against the application database. Tests freeze the database session clock for exact deadline boundaries.

The bid form suggests the highest SUBMITTED amount plus Rs. 100, but any amount of at least Rs. 100 is allowed. Revisions may increase or decrease; unchanged amounts are rejected.

To exercise lot locking with independent PHP processes against an existing isolated database:

```
ECOLOT_BID_TEST=1 DB_DATABASE=ecolot_test_bids /opt/lampp/bin/php tests/recycler-bids-concurrency.php
```

This test commits uniquely named fixture rows and requires `proc_open` and permission to observe its connections with `SHOW PROCESSLIST`. It verifies that a revision waits for a locked lot and re-reads a withdrawal committed while waiting. It does not create, drop, or rebuild databases.

## Collection review with five requests

Run `php tests/collection-reviews.php --fixture` with your local MySQL settings and a user that can create databases. It creates a disposable database and prints its name as JSON. Start the app with `DB_DATABASE` set to that name, then sign in as the Municipal Officer with mobile `0771234567` and password `BrowserTest123!`. Open **Collection Reviews** and search for **SCH-26**. The pending submission has five pickup requests.
