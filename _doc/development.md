# Development

Install development dependencies with Composer:

```bash
composer install
```

Start a fully isolated SQLite development copy (dependencies, initial database, and web server) with:

```bash
./bin/dev
```

It uses `APP_ENV=local`, stores mutable data in `.local/`, listens on `127.0.0.1:8080` by default,
and starts only the web server. Search-index, thumbnail, backup, and other queued jobs advance from
Register's shutdown phase after ordinary HTTP responses. Use `S2_DEV_PORT=9000 ./bin/dev` to select
another port.

Production installations do not need cron. Successful HTTP requests detach their response where the
SAPI permits it and advance a bounded slice of durable background work from a shutdown callback.
That work publishes scheduled content, drains asynchronous jobs, performs anti-spam maintenance,
and creates the daily private backup when it is due. With no traffic, work waits until the next
request. This shutdown callback is the only queue executor: Register does not start a daemon and
does not expose a command-line queue drain. The control-panel search rebuild only enqueues durable
repair work, which subsequent shutdown phases resume automatically. See [Backups](backups.md) for
storage and restore details.

Run unit and integration tests with Codeception:

```bash
composer test:unit
composer test:integration
```

Run the complete quality gate:

```bash
composer check
```

The gate runs PHP parallel lint, PHPCS with Slevomat, ShellCheck, actionlint, PHPStan at its
maximum level, Psalm at level 1, strict Phan, PHPMD, PHP 8.3–8.5 compatibility checks,
dependency analysis, Rector in dry-run mode, and the unit and integration suites. ShellCheck
and actionlint must be available on `PATH`; the quality CI workflow installs pinned versions.
Analyzer configuration and static-analysis stubs live together in `tools/quality/`; Codeception's
suite configuration lives with the tests in `_tests/codeception.yml`.

Search-ranking changes can be compared against a judged synthetic corpus with
`php tools/evaluate-search.php`. See [Search relevance](search-relevance.md) for the metrics,
experimental BM25F scorer and the format for evaluating a separate installation's corpus.

## CI and release checks

The database jobs run integration tests against an empty `register_test` database before
acceptance tests reset it. Use a disposable server. The backup test also creates and drops
a separate, randomly named restore database. Install the matching dump and restore clients
(`mysqldump` and `mysql`, or `pg_dump` and `psql`) and grant the test account permission
to create and drop databases. The test verifies the encrypted archive, media bytes, database
checksum and restored application data. PHP tests require the ZIP and SQLite extensions.

Quality measures unit and integration coverage on SQLite with PHP 8.5 and PCOV.
The report covers `_include/src`, `_include/admin-yard/src` and `_extensions`. Coverage
must stay at or above 80% and may drop by at most 0.1 percentage points relative to
the pull request base or previous push. Both revisions use the same runner and filters.
The Clover XML is uploaded as `php-coverage`. To compare with the previous commit locally, run

```bash
bash tools/quality/coverage.sh "$(git rev-parse HEAD^)"
```

The browser job runs guest comments on production assets both with and without the early
page cache. At 02:17 UTC the separate nightly workflow runs both editor fuzzers in Chromium,
Firefox and WebKit. A rerun uses the same range of seeds. For a manual run, enter the first
seed in the workflow or replay an individual failure from its JSON artifact at the recorded
commit. With Playwright and its browsers installed, use the matching command below.

```bash
EDITOR_TEST_BROWSER=chromium EDITOR_FUZZ_SEED=20000100 npm --prefix _tests/browser/editor run test:fuzz
EDITOR_TEST_BROWSER=webkit EDITOR_FUZZ_REPLAY=/absolute/path/to/webkit-20000119.json npm --prefix _tests/browser/editor run test:fuzz-media
```

Before publishing an edge, candidate or stable release, CI runs `bash tools/quality/test-release.sh`
after `composer build:release -- dist/release`. This requires one ZIP in the output directory.
It restores an encrypted SQLite backup, checks that a failed backup leaves the site intact,
recovers an interrupted file switch and retries a failed migration using the built ZIP.

## Code navigation

The repository includes a CodeGraph MCP configuration in `.codex/config.toml` and indexing
rules in `.codegraphignore`. Start a new Codex task after cloning the repository so the MCP
server is loaded; it then keeps the first-party graph current while excluding dependencies,
generated caches, local data, and bundled third-party frontend libraries. Its graph database is
kept in the ignored `.local/codegraph-runtime/` directory so CodeGraph instances for other
repositories cannot contend for or contaminate the Register index. Do not configure a
workspace-specific CodeGraph server in the user-level `~/.codex/config.toml`: each repository
must own exactly one `[mcp_servers.codegraph]` entry in its trusted project configuration.

Acceptance tests require the built-in PHP server and test databases.
Use the repository helper script to prepare caches, start the server on `localhost:8881`,
run the acceptance suite, and stop the server:

```bash
./bin/test-acceptance
```
