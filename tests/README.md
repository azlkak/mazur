# PHPUnit tests: importers and integration monitor

Development-only suite for `server/mls/private`. Nothing in `tests/` is deployed:
`scripts/build-hostinger-site.py` copies an explicit allowlist and the PHP backend is
uploaded by hand.

What is covered:

- `Unit/ImporterPackageTest.php`: package parsing and validation in `bin/import.php`
  (MLS and EstiCRM): fields, galleries, region filter, skipped records, unsafe ZIP/XML,
  size limits, batch timestamps, error messages without credentials.
- `Unit/ImportQueueTest.php`: the package queue: order, min-age guard, retry and quarantine,
  failure/recovery emails sent once, stale packages, an empty queue, run status files.
- `Unit/IntegrationMonitorTest.php`: feed states, recipients, alert texts and deduplication.
- `Database/ImportPackageTest.php`: real imports into MySQL (publishing rules, full
  snapshots, deletes, out-of-order updates, images, duplicates, rollback).
- `Database/IntegrationStatusTest.php`: the snapshot read by the panel and the monitor.
- `Database/CronRunTest.php`: runs `bin/import.php` and `bin/check-integrations.php` as the
  cron does, in a temporary copy of `mls/`, with emails captured by a fake sendmail.
  Includes the case where no packages arrive.

Run from the repository root:

```sh
cd tests && composer install && cd ..
tests/vendor/bin/phpunit -c tests/phpunit.xml --testsuite unit

# Database tests need a disposable MySQL 8 database on 127.0.0.1 whose name ends in _test:
docker run -d --name mazur-test-mysql -e MYSQL_ROOT_PASSWORD=fixture-only-password \
  -e MYSQL_DATABASE=mazur_unit_test -p 3306:3306 mysql:8.0
MAZUR_TEST_DSN='mysql:host=127.0.0.1;port=3306;dbname=mazur_unit_test;charset=utf8mb4' \
MAZUR_TEST_DB_USER=root MAZUR_TEST_DB_PASSWORD=fixture-only-password \
  tests/vendor/bin/phpunit -c tests/phpunit.xml
```

Without `MAZUR_TEST_DSN` the database tests are skipped; CI runs them with `--fail-on-skipped`.
