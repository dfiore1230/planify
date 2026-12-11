# Database test engines

The regular feature suite uses in-memory SQLite for fast, isolated coverage. SQLite is not a substitute for MySQL validation: its locking and concurrent-write behavior differs from MySQL, so it cannot establish that two simultaneous ticket scans contend correctly on the production database engine.

GitHub Actions therefore runs a separate MySQL 8 admission job against a disposable service database. The suite asserts the resolved PDO driver and database name, and includes a two-worker web/API admission test. `RefreshDatabase` may erase the test schema; never point this suite at a database containing data to retain.

## Local MySQL run

Create a fresh local MySQL database named `planify_test_<16 lowercase hex digits>` and run with these environment settings:

```sh
PLANIFY_TEST_MYSQL=1 \
DB_CONNECTION=mysql \
DB_HOST=127.0.0.1 \
DB_PORT=3306 \
DB_DATABASE=planify_test_0123456789abcdef \
DB_USERNAME=root \
DB_PASSWORD=your-local-test-password \
php artisan test tests/Feature/ScanTicketApiTest.php tests/Integration/MySqlTicketScanConcurrencyTest.php
```

MySQL mode is intentionally opt-in. It requires `DB_CONNECTION=mysql`, loopback host `127.0.0.1`, the disposable database-name pattern above, and no `DB_URL`; the bootstrapped Laravel connection is checked before migrations run. Keep the default SQLite suite for routine tests, and run the MySQL suite when validating database-specific locking or admission changes.
