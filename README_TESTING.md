# Testing

The tests use PHPUnit, Orchestra Testbench and an SQLite database in memory. You need PHP 8.1 or newer
with the `pdo_sqlite` extension, but no database server.

**The tests never call a real service.** Replies are faked, and the connection tests only use local
addresses.

## Run the tests

```bash
composer install
vendor/bin/phpunit --no-progress
```

PHPUnit may show deprecation notices, mostly for the older `@test` comments. They do not mean that a
test failed.

To run only some tests:

```bash
vendor/bin/phpunit tests/Unit
vendor/bin/phpunit tests/Feature/ExtractorTest.php
vendor/bin/phpunit --filter=it_logs_a_refused_connection
```

## Check the code style

```bash
vendor/bin/pint --test   # check it
vendor/bin/pint          # fix it
```

## What each file checks

| File in `tests/Feature` | What it checks |
| --- | --- |
| `ConnectionTest.php` | Refused connections, timeouts, retries and error replies |
| `DashboardTest.php` | The dashboard's pages, filters, sorting and chart script |
| `DomainLoggingTest.php` | Choosing which domains to log |
| `ExtractorTest.php` | Extractors, including XML sent as text inside SOAP |
| `GuzzleLoggingTest.php` | Which Guzzle clients are logged |
| `HttpLoggingTest.php` | Requests made with Laravel's HTTP client |
| `SafetyTest.php` | That logging does not break the app's requests or save secrets |

| File in `tests/Unit` | What it checks |
| --- | --- |
| `CleanCommandTest.php` | The `httplens:clean` command |
| `DomainTest.php` | Matching domains and subdomains |
| `HttpLensTest.php` | Reading bodies, and the rules for hiding secrets |
| `HttpLogConnectionTest.php` | The database connection setting |
| `HttpLogModelTest.php` | The log row and its table |
| `MaskerTest.php` | Hiding secrets while keeping everything else readable |

## Add a test

- Use fake replies or local addresses, and never a real service.
- Use made-up logins and data.
- Do not depend on one version's error classes or messages. They differ between Guzzle 7 and 8.

## Docker

`./run-tests.sh` is meant to run the tests in Docker. It comes from the original package, and we have
not tested it with this version.
