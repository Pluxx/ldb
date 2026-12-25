# Testing LDB

LDB is tested in layers, from fast pure-logic tests to browser tests against real databases. Every layer runs in CI
(`.github/workflows/ci.yml`). This guide explains how to run each layer locally and what a new feature has to add.

| Layer | Where | Runs with | CI job |
|---|---|---|---|
| PHP lint (`php -l`, PHP 7.4 to 8.5) | `src/ public/ config/ tests/` | `ddev ldb-test lint`, `bin/test lint` | `lint-unit` |
| Coding style (PER-CS 2.0) | PHP files | `ddev ldb-test cs`, `composer cs` | `lint-unit` (PHP 8.4) |
| PHP unit tests (PHPUnit 9) | `tests/Unit/` | `ddev ldb-test unit`, `bin/test unit` | `lint-unit` (PHP 7.4 to 8.5) |
| PHP integration tests, per engine | `tests/Integration/` | `ddev ldb-test integration`, `bin/test integration` | `integration`, `integration-sqlsrv` |
| JS unit tests (`node:test`) | `resources/js/**/*.test.mjs` | `npm test`, `ddev ldb-test js` | `frontend` |
| i18n completeness | `resources/js/i18n/locales/` | `python3 bin/check-i18n.py --strict resources/js/i18n/locales` | `i18n` |
| Browser tests (Playwright, E2E) | `tests/e2e/*.spec.mjs` | `npm run test:e2e` | `e2e` |
| Accessibility smoke (axe-core) | `tests/e2e/a11y.spec.mjs` | part of the browser tests | `e2e` |

## Running the tests

### With DDEV (recommended)

```sh
ddev start                        # https://ldb.ddev.site with MariaDB, MySQL, PostgreSQL and the SQLite demo
ddev ldb-test all                 # lint, PER-CS, unit, integration, node:test + i18n inside the web container
ddev ldb-test unit --filter Csrf  # one suite, with PHPUnit arguments
ddev ldb-test integration --filter TableStats
npm ci && npx playwright install chromium   # once, on the host
npm run test:e2e                  # browser tests on the host against https://ldb.ddev.site
```

DDEV runs PHP 8.4. For another PHP version: `ddev config --php-version=7.4 && ddev restart`.

### With docker compose and `bin/test` (PHP version matrix)

`bin/test` builds a PHP CLI image and runs the PHP layers in it; the integration tests use the compose databases.

```sh
bin/test all                      # lint + unit + integration on PHP 7.4 (the oldest supported version)
PHP_VERSION=8.5 bin/test unit     # any other version
npm test                          # JS unit tests (or bin/build-assets for a Node-less build)
```

Browser tests against the compose stack (`config/config.docker.php`, app on port 8080):

```sh
docker compose up -d --build --wait
docker compose exec -T app sh -c 'php -r "(new PDO(\"sqlite:/var/www/data/demo.sqlite\"))->exec(file_get_contents(\"/var/www/html/docker/seed/sqlite.sql\"));" && chown www-data /var/www/data/demo.sqlite /var/www/data'
LDB_E2E_BASE_URL=http://localhost:8080 LDB_E2E_SQLITE_DIR=/var/www/data npm run test:e2e -- --project=desktop
```

### SQL Server

The SQL Server integration test (`SqlSrvDriverTest`) is skipped unless `LDB_TEST_SQLSRV_DSN`, `LDB_TEST_SQLSRV_USER` and
`LDB_TEST_SQLSRV_PASS` are set and `pdo_sqlsrv` (or `pdo_dblib` for a `dblib:` DSN) is loaded. With docker compose:

```sh
WITH_SQLSRV=1 bin/test integration   # builds the image with pdo_sqlsrv, starts the "mssql" profile, runs the test
```

CI runs it against SQL Server 2019 and 2022 in the `integration-sqlsrv` job. The browser tests do not cover SQL Server.

### Integration test databases

The integration tests connect with `LDB_TEST_<ENGINE>_DSN/_USER/_PASS` (`MARIADB`, `MYSQL`, `PGSQL`, `SQLSRV`; DDEV and
`bin/test` set them) and skip an engine whose variables are missing. Each test creates and drops its own throw-away
database or schema; SQLite tests use temporary files.

## Browser tests (Playwright)

`playwright.config.mjs` defines the projects:

| Project | What |
|---|---|
| `desktop` | Chromium, 1280 × 800 |
| `mobile` | Chromium with a phone viewport (390 × 844, touch); skips tests tagged `@desktop-only` |
| `rtl` | Chromium with an Arabic browser locale; runs only tests tagged `@rtl` |
| `firefox` | optional, only with `LDB_E2E_FIREFOX=1` (`npx playwright install firefox` first) |
| `webkit` | optional, only with `LDB_E2E_WEBKIT=1` (Safari's engine; needs its system libraries or the Playwright Docker image) |

```sh
npm run test:e2e                              # all projects (about a minute)
npm run test:e2e -- --project=desktop         # one project
npm run test:e2e -- tests/e2e/browse.spec.mjs # one file;  -g "record view" for one test
npm run test:e2e -- --grep-invert @slow       # skip the slow tests
npm run test:e2e:ui                           # interactive UI mode (watch, pick, time-travel)
npx playwright show-report                    # HTML report of the last run
```

Environment variables (defaults = DDEV):

| Variable | Default | Meaning |
|---|---|---|
| `LDB_E2E_BASE_URL` | `https://ldb.ddev.site` | app URL (compose: `http://localhost:8080`) |
| `LDB_E2E_SQLITE_DIR` | `/var/www/html/var/sqlite` | directory of `demo.sqlite` as the server sees it (compose: `/var/www/data`) |
| `LDB_E2E_MYSQL_USER` / `_PASSWORD` | `root` / `root` | MariaDB / MySQL login of the presets |
| `LDB_E2E_PGSQL_USER` / `_PASSWORD` | `postgres` / `postgres` | PostgreSQL login |
| `LDB_E2E_SQLITE_PASSWORD` | `sqlite` | SQLite login password |
| `LDB_E2E_WORKERS` | 4 (CI: 2) | parallel workers |
| `LDB_E2E_FIREFOX` | unset | adds the `firefox` project |
| `LDB_E2E_WEBKIT` | unset | adds the `webkit` project |

The tests expect the presets `mariadb`, `mysql`, `pgsql` and `mariadb-ro` (read-only, `env => 'production'`), which
`config/config.ddev.php` and `config/config.docker.php` both define, the demo database `ldb_demo` and direct login
(`signon.php`) switched off.

### Layout of `tests/e2e/`

| File | Covers |
|---|---|
| `fixtures.mjs` | `test` with the `conn` (logged-in connection) and `errors` fixtures, `testDatabase()`, `LdbApi`, login, navigation, grid and toast helpers |
| `global-setup.mjs` | reachability check, removes `ldb_e2e_*` databases older than an hour (aborted runs) |
| `auth.spec.mjs` | login per engine, wrong password, logout, second connection + switch, read-only/production preset, server refusal, disabled direct login |
| `browse.spec.mjs` | paging, estimated totals, filter by cell value, sort, filter, search, columns (persisted), record view, selection statistics, copy as IN list, auto-refresh, Stop, batch edit/insert/delete |
| `sql-editor.spec.mjs` | run, several result sets with export menus, history with timings, errors, risky-SQL confirmation, tabs in two windows and per server, Run button |
| `leaving.spec.mjs` | Back / Forward, questions about unsaved input, expired session with and without unsaved input |
| `structure.spec.mjs` | create table, add a column, drop table |
| `stats.spec.mjs` | health panel, column profile, top values; PostgreSQL and SQLite render |
| `insights.spec.mjs` | size bars, duplicate/redundant indexes, table without primary key |
| `workflow.spec.mjs` | rows that refer to a row, one value for several rows, saved filters, copy as UPDATE / WHERE, variables, join conditions, tab title, F1 |
| `navigation.spec.mjs` | command palette, pin/unpin, pinned sidebar section, sidebar tree, closed sidebar, animations switch, breadcrumbs |
| `import-export.spec.mjs` | CSV export (download), CSV import |
| `compare.spec.mjs` | schema compare: script and selection, slow answers, leaving, address; views in bulk actions, functions that share a name |
| `interactions.spec.mjs` | actions stay on their connection, Shift ranges, rejected edits, focus, history panel, CSV column mapping, interrupted compare / ER drag, driver cards by keyboard |
| `i18n.spec.mjs` | key screens without horizontal overflow (also in Arabic), language switch to RTL, German labels |
| `a11y.spec.mjs` | every screen, dialogs, menus and grid states in light and dark: no axe-core WCAG 2.2 A/AA violation of any impact, only corners of the design scale, no sideways scrolling (also at 320 px); click alternatives to dragging |

### Conventions

- **Isolation.** Never change the demo database. A spec that writes calls `testDatabase(test, { setupSql })`: it
  creates `ldb_e2e_<time>_<random>` through the app's API before the file's tests and drops it afterwards. Read-only
  tests may use `ldb_demo`. Browser state (localStorage: pins, hidden columns, history) is fresh in every test.
- **Order.** Tests of one file run in order in one worker (`fullyParallel: false`); files run in parallel. When a test
  needs the previous one (create → alter → drop), use `test.describe.configure({ mode: 'serial' })`. Otherwise keep
  tests independent: after a failure Playwright restarts the worker, and `testDatabase()` creates a fresh database.
- **Selectors.** Prefer roles and accessible names (`getByRole('button', { name: 'Review & apply' })`), which also
  checks that controls are labelled. Use a `data-testid` only where no stable role/name exists; existing hooks:
  `datagrid` (grid wrapper with `aria-busy`), `toast` (+ `data-type`), and `data-col="<column>"` on grid cells and
  headers. Add new hooks sparingly, in the component, with a `// test hook (E2E)` comment.
- **Waiting.** No `waitForTimeout`. Wait for what the user waits for: `waitForApi(page, 'table.browse')` registered
  before the action, `waitForGrid()` (`aria-busy="false"`), `expect(...).toBeVisible()` / `toHaveText()` (auto-retry),
  `expect.poll()` for the clipboard.
- **Viewports.** The `mobile` project runs every test unless it is tagged `@desktop-only`. Use `isMobile(page)` and
  `toolbarAction()` (button on wide screens, "More actions" menu on phones) instead of separate tests.
- **Console errors.** The automatic `errors` fixture fails a test that logs a console error or throws an uncaught
  exception. If a test provokes one on purpose, add `test.info().annotations.push({ type: 'allow-console-errors' })`.
- **Tags.** `@slow` (several seconds of real waiting, e.g. auto-refresh), `@desktop-only`, `@rtl` (also runs in the
  Arabic `rtl` project; such tests must not depend on English text).
- **Speed.** Use `loginApi()` (the `conn` fixture) instead of the login form except in tests of the form itself; set up
  data with `LdbApi` / `setupSql`, not through the UI.

### Debugging

```sh
npm run test:e2e -- --project=desktop -g "record view" --headed     # watch it
npm run test:e2e -- --debug -g "record view"                        # Playwright inspector, step by step
npx playwright show-trace test-results/e2e/<test>/trace.zip         # trace of a failed test (DOM, network, console)
```

A failed test keeps a trace, a screenshot and `error-context.md` (the page's accessibility tree) in `test-results/e2e/`;
in CI they are uploaded as the `playwright-report` artifact. `npx playwright codegen https://ldb.ddev.site --ignore-https-errors`
records selectors for a new test.

## Checklist for new features

A pull request adds the tests that match what it changes:

- **Pure logic** (parsers, SQL builders, formatting, math): unit tests. JavaScript: `resources/js/**/<name>.test.mjs`
  with `node:test` (keep the logic in a DOM-free module). PHP: `tests/Unit/` (builders can use
  `tests/Unit/Support/FakeSqliteDriver.php`).
- **SQL against a database** (driver methods, statistics, catalog queries): integration tests for **every engine** that
  supports the feature (`tests/Integration/`, MariaDB, MySQL, PostgreSQL, SQLite, and SQL Server when the feature exists
  there). Engines without support: assert the capability is off, and test the "not available" degradation.
- **New API action**: unit test of the controller rules (parameter validation, read-only refusal for `WRITE` routes,
  CSRF), plus a row in the HTTP API table of [ARCHITECTURE.md](ARCHITECTURE.md).
- **UI flow**: a browser test in `tests/e2e/` (extend the matching spec or add `<area>.spec.mjs`), working on the
  `desktop` and `mobile` projects; new screens also go into `i18n.spec.mjs` (overflow) and `a11y.spec.mjs` (axe).
- **User-visible strings**: keys in `en.js` and all other locales; `python3 bin/check-i18n.py --strict` passes.
- **Security-relevant changes** (auth, read-only, SQL guards, direct login/SSO, file paths): tests that show the
  **refusal paths**, not only the happy path (wrong credentials, read-only connection, missing CSRF token, disallowed
  path), at the unit level and, where the UI is involved, in the browser (see `auth.spec.mjs`).
- **Bug fixes**: a test that fails without the fix.

Before you open a pull request: `ddev ldb-test all` (or `bin/test all` and `npm test`), `npm run test:e2e`, and
`npm run build` when the frontend changed.
