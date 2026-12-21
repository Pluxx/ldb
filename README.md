# LDB

**A modern, web-based database administration tool and a replacement for phpMyAdmin.**

[![CI](https://github.com/Pluxx/ldb/actions/workflows/ci.yml/badge.svg)](https://github.com/Pluxx/ldb/actions/workflows/ci.yml) [![Release](https://img.shields.io/github/v/release/Pluxx/ldb?include_prereleases)](https://github.com/Pluxx/ldb/releases/latest) [![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE) [![PHP](https://img.shields.io/badge/PHP-%3E%3D%207.4-777bb4)](#requirements) [![Languages](https://img.shields.io/badge/languages-20-brightgreen)](#highlights)

LDB works with **MySQL / MariaDB / Percona**, **PostgreSQL**, **SQLite** and **Microsoft SQL Server** (phpMyAdmin supports
only MySQL and MariaDB). The backend is plain PHP without runtime Composer dependencies, and the frontend is prebuilt, so
you install it by unzipping it on any PHP server. The full user manual is available here: [docs/MANUAL.md](docs/MANUAL.md)

![LDB: browsing a table with multilingual data in the dark theme](docs/screenshots/browse-dark.png)

> **Status: beta (0.1).** LDB is still young. It is tested with unit and integration tests on
> PHP 7.4 to 8.5 against real MariaDB, MySQL, PostgreSQL, SQLite and SQL Server, and with
> [browser tests](TESTING.md#browser-tests-playwright) (Playwright, desktop and mobile, including accessibility checks). However, it has not yet
> had an external security audit, and the translations have not yet been reviewed by native speakers. Please try it on
> non-critical servers first, preferably with read-only connections, and please report any issues you find.

## Why LDB?

I was tired of phpMyAdmin's worn-out interface. It still does its job, but it looks and feels like it
did fifteen years ago: the pages are cluttered, every action reloads the page, there is no dark mode, it is
inconvenient on a phone, and it only works with MySQL. LDB is my idea of what a database tool in the browser
should look like today: clean, fast, usable with the keyboard and on mobile devices, and compatible with the
databases I actually use. At the same time, I wanted it to be as easy to install as phpMyAdmin: you unzip it
on any PHP server and start working.

## Highlights

Features that a driver cannot support are hidden automatically. See the [changelog](CHANGELOG.md) for the complete list.

**Databases**
- MySQL / MariaDB / Percona, PostgreSQL, SQLite and SQL Server in one interface, with several simultaneous connections
- Database settings: charset and collation (with optional table conversion), copy, rename, drop, and engine specific options
- Database insights: size breakdown per table (data, indexes, free space), growth over 7 and 30 days, and index health (duplicate, redundant and unused indexes, tables without primary key, foreign keys without index) with copyable DROP statements

**Editing**
- Data grid with sorting, filter builder, search, pagination, foreign-key dropdowns and links
- Inline edits, inserts and deletes are collected in a batch, reviewed as SQL and applied in one transaction
- Saved column visibility, record view, selection statistics (sum, average, min, max), copy as `IN (…)` list or multi-row `INSERT`, auto-refresh and a **Stop** button for slow loads

**SQL editor**
- Syntax highlighting, dialect-aware autocomplete and formatter, multiple statements and result sets, `EXPLAIN`
- History, saved queries, share links, a **Stop** button, *Atomic* and *Dry run* transaction modes, and confirmation for risky SQL

**Structure and schema**
- Create and alter tables with an SQL preview, table operations, DDL view, editor for routines, events and triggers
- Table statistics: health panel (sizes, reclaimable space, auto-increment headroom, maintenance status, missing keys) and a column profile with NULL share, distinct values, ranges, top values and histograms (sampled on large tables)
- Editable ER diagram, whole-database search, and a schema diff that produces reviewed migration scripts

**Import and export**
- Import: SQL and CSV (many encodings), plain or compressed (gzip, bzip2, zip), streamed
- Export: SQL, CSV, JSON, XML, Markdown and Excel XML, with gzip or zip compression, streamed

**Administration**
- Variables, status, processes, live server monitor with charts, top and slow queries and tuning hints
- Users with a privileges editor (global, database, table and column level, roles, limits)

**Security**
- Credentials encrypted in the session, CSRF protection, strict CSP, login rate limiting, server-side read-only connections
- Optional two-factor authentication (TOTP and recovery codes) and single sign-on links for control panels
- Optional direct login for control panels: the panel posts the database user and password, so its users skip the login form (origin-checked, off by default)

**Usability and languages**
- Command palette (Ctrl/Cmd+K), keyboard shortcuts, light, dark or system theme, mobile friendly layout, no CDN (works offline)
- 20 languages: English, Deutsch, Español, Français, Italiano, Português (Brasil), Polski, Türkçe, Русский, العربية, עברית, اردو, हिन्दी, বাংলা, Bahasa Indonesia, Tiếng Việt, 日本語, 한국어, 简体中文 and 繁體中文 (right-to-left layout for Arabic, Hebrew and Urdu)

## Screenshots

<table>
  <tr>
    <td width="50%"><a href="docs/screenshots/sql-light.png"><img src="docs/screenshots/sql-light.png" alt="SQL editor with results"></a><br><sub>SQL editor with formatted query and results (light theme)</sub></td>
    <td width="50%"><a href="docs/screenshots/erd-dark.png"><img src="docs/screenshots/erd-dark.png" alt="ER diagram"></a><br><sub>ER diagram with foreign-key relations (dark theme)</sub></td>
  </tr>
  <tr>
    <td width="50%"><a href="docs/screenshots/structure-light.png"><img src="docs/screenshots/structure-light.png" alt="Table structure"></a><br><sub>Table structure (light theme)</sub></td>
    <td width="50%"><a href="docs/screenshots/monitor-dark.png"><img src="docs/screenshots/monitor-dark.png" alt="Server monitor"></a><br><sub>Server monitor with live charts (dark theme)</sub></td>
  </tr>
  <tr>
    <td colspan="2" align="center"><a href="docs/screenshots/mobile-light.png"><img src="docs/screenshots/mobile-light.png" alt="Browsing a table on a phone" width="260"></a><br><sub>Browsing a table on a phone (390 px wide)</sub></td>
  </tr>
</table>

## Quick start

1. Download `ldb-<version>.zip` from the [latest release](https://github.com/Pluxx/ldb/releases/latest) and verify it against `SHA256SUMS`.
2. Unzip it into your web root (for example `https://example.com/ldb/`). Please point the virtual host's `DocumentRoot` at the `public/` directory (recommended),
   or rely on the root `.htaccess`, which serves `public/` and denies access to internal files (this needs `mod_rewrite`).
3. Optional: copy `config/config.sample.php` to `config/config.php` and adjust it (see [Configuration](#configuration)).
4. Open the URL in your browser and log in with the credentials of your database account.

The archive contains the built frontend and requires neither Composer nor Node.js.

### Try it with Docker

```sh
git clone https://github.com/Pluxx/ldb.git
cd ldb
docker compose up -d --build --wait
```

Then open <http://localhost:8080> and log in with the preset **MariaDB 11 (docker)** (`root` / `root`). The stack also contains MySQL 8.0
(`root` / `root`) and PostgreSQL 17 (`postgres` / `postgres`). Each of them has the multilingual demo database `ldb_demo`.
Run `docker compose down` to stop it. See [Docker development stack](#d-docker-development-stack) for details.

## Requirements

- PHP 7.4 to 8.5 with `pdo`, `json`, `openssl`, `mbstring`
- The PDO driver for each engine you want to use: `pdo_mysql`, `pdo_pgsql`, `pdo_sqlite`,
  `pdo_sqlsrv` or `pdo_dblib` (SQL Server)
- Optional extensions: `zlib` (gzip import/export), `zip` (zip import/export), `bz2` (bzip2 import), `iconv` (CSV import in non-UTF-8 encodings)
- A web server (Apache, nginx + PHP-FPM, and so on). **Node.js is not needed to run LDB**, because the built assets are committed in `public/assets/dist/`.

### Supported database versions

LDB supports every database version released in 2018 or later:

| Engine | Fully supported from | Released | Tested against |
|---|---|---|---|
| MySQL (and Percona Server) | 8.0.11 | April 2018 | 8.0.11 and the latest 8.0 |
| MariaDB | 10.3 | May 2018 | 10.3 and 11 |
| PostgreSQL | 11 | October 2018 | 11 and 17 |
| Microsoft SQL Server | 2019 (15.x) | November 2019 | 2019 and 2022 |
| SQLite | 3.22 | January 2018 | the library bundled with PHP; older versions are simulated in unit tests |

Features that are newer than the minimum are used only when the server has them, for example
`EXPLAIN ANALYZE` (MySQL 8.0.18), generated columns (PostgreSQL 12) or `STRICT` tables (SQLite 3.37).
Otherwise LDB hides the option or uses a fallback, such as the table rebuild on SQLite before 3.25.
Older servers can still be used, but they are not tested: LDB shows a warning banner ("This server version
is older than LDB supports. Some features may not work."), which you can dismiss per server.

## Installation

### Download a release (easiest)

Please download `ldb-<version>.zip` (or `.tar.gz`) from the [GitHub Releases](https://github.com/Pluxx/ldb/releases) page, verify it against
`SHA256SUMS`, and unzip it into your web root (for example `https://example.com/ldb/`). You can either point the virtual
host's `DocumentRoot` at the `public/` directory (recommended) or rely on the root `.htaccess`, which serves `public/`
and denies access to internal files (this needs `mod_rewrite`). The archive contains the built frontend and requires neither Composer nor Node.js.

### a) Drop-in (any PHP web host)

Copy or clone the repository into the web root, for example `https://example.com/ldb/`. The root
`.htaccess` serves `public/` and denies access to `src/`, `config/`, `vendor/` and other internal files (this needs `mod_rewrite`).

**Recommended:** Please point the virtual host's `DocumentRoot` at the `public/` directory instead. Then nothing else is reachable at all.

### b) From git

```sh
git clone https://github.com/Pluxx/ldb.git ldb
cd ldb
composer install --no-dev   # optional
```

Running `composer install` is optional. If `vendor/` is missing, `src/autoload.php` provides a PSR-4 fallback. LDB is not published as a Composer package.

### c) nginx + PHP-FPM

Please see [`docs/nginx.conf.example`](docs/nginx.conf.example). The document root is `public/`, and only `index.php`, `api.php`, `sso.php` and `signon.php` are executed.
`client_max_body_size` should match `upload_max`, buffering is switched off for streaming exports, and `HTTPS on` is passed to PHP.

### d) Docker development stack

```sh
docker compose up -d --build --wait
```

Then open <http://localhost:8080>. The stack runs the app (PHP 7.4 by default; use `PHP_VERSION=8.3 docker compose up -d --build` for another version),
MariaDB 11, MySQL 8.0 and PostgreSQL 17 with a multilingual demo database `ldb_demo`. The presets are defined in
`config/config.docker.php` (mounted as `config/config.php` in the container):

| Preset | Server | User / password |
|---|---|---|
| `mariadb` | MariaDB 11 | `root` / `root` |
| `mariadb-ro` | MariaDB 11, read-only, tagged as production | `root` / `root` |
| `mysql` | MySQL 8.0 | `root` / `root` |
| `pgsql` | PostgreSQL 17 | `postgres` / `postgres` |
| `mssql` | SQL Server 2022 (profile `mssql`, see below) | `sa` / `Ldb_Passw0rd!` |
| SQLite | files in `/var/www/data` | any file name below it; the SQLite password is `sqlite` (dev only) |

The default image has no SQL Server driver, to keep it small. Please see [SQL Server](#sql-server) for the `mssql` profile.
To change single options without editing the file, add `LDB_<OPTION>` variables to the `app` service (for example `LDB_READ_ONLY=1`); they override `config/config.php`.
`docker compose down` stops the stack. The volumes keep the data.

### e) DDEV development environment

With [DDEV](https://ddev.com) installed:

```sh
ddev start            # https://ldb.ddev.site
ddev ldb-test all     # lint, PER-CS, unit, integration and JS tests inside the web container
```

The environment runs PHP 8.4 (`ddev config --php-version=7.4 && ddev restart` for another version), MariaDB 11.8
(DDEV's `db` service), MySQL 8.0 and PostgreSQL 17, all seeded with `ldb_demo` on the first start, and a SQLite
demo database in `var/sqlite/demo.sqlite`. The presets come from `config/config.ddev.php`, which the web
container selects with `LDB_CONFIG_FILE`, so the checkout needs no `config/config.php`. Logins are the same as in
the Docker stack (`root` / `root`, `postgres` / `postgres`, SQLite password `sqlite`). See [TESTING.md](TESTING.md)
for the test suites.

SQL Server is optional, so a normal `ddev start` stays light:

```sh
ddev sqlserver on     # SQL Server 2022 (host mssql, sa / Ldb_Passw0rd!) + pdo_sqlsrv/pdo_dblib, restarts the project
ddev sqlserver off    # back to the light setup (the SQL Server volume is kept)
```

`on` copies the files from `.ddev/optional/sqlserver/` into `.ddev/` (they are gitignored). The first start builds the
web image with the Microsoft ODBC Driver 18 and pulls SQL Server, which takes a few minutes. Then the login form has
a **SQL Server 2022 (DDEV)** preset with the demo database `ldb_demo`, and `ddev ldb-test integration` also runs the
SQL Server tests. The driver build follows the PHP version, so it works with `ddev config --php-version=7.4` too
(`pdo_sqlsrv` 5.10.1 there).

### Upgrading

1. Keep `config/config.php` (and your `data_dir`, if you use two-factor authentication).
2. Unpack the new release next to the old one, or over it. If you unpack over the old installation, please delete `public/assets/dist/` first,
   because the frontend files carry content hashes in their names and old files would otherwise stay behind.
3. Compare your `config/config.php` with the new `config/config.sample.php` for new options. Missing options use their defaults.

Query history, saved queries and UI preferences are stored in the browser, so an upgrade does not affect them.
See the [manual](docs/MANUAL.md#27-upgrading) for the details.

### SQL Server

LDB supports SQL Server 2016 and newer through **`pdo_sqlsrv`** (preferred; needs the Microsoft ODBC Driver 17/18 for SQL Server)
or **`pdo_dblib`** (FreeTDS, fallback; select it with the preset/connection option `pdo_driver: dblib`).

- Debian/Ubuntu: install `msodbcsql18` from `packages.microsoft.com` (`https://packages.microsoft.com/config/<distro>/<version>/packages-microsoft-prod.deb`,
  `ACCEPT_EULA=Y apt-get install msodbcsql18 unixodbc-dev`), then `pecl install sqlsrv pdo_sqlsrv` and enable both extensions
  (`pdo_sqlsrv` 5.10.x for PHP 7.4/8.0, 5.12+/5.13 for PHP 8.1+). With ODBC Driver 18, encryption is on by default. LDB sets
  `TrustServerCertificate=1` unless the connection option `trust_server_certificate` is false.
- Windows: use the DLLs of the Microsoft Drivers for PHP for SQL Server.
- Docker dev stack: the SQL Server instance and a one-shot seed job are part of the `mssql` profile, and the app image needs the drivers
  (build argument `WITH_SQLSRV=1`: ODBC Driver 18, pdo_sqlsrv and pdo_dblib; PHP 7.4 and 8.x on Debian bullseye, bookworm and trixie):

  ```sh
  WITH_SQLSRV=1 docker compose --profile mssql up -d --build --wait
  ```

  Please select the preset **SQL Server 2022 (docker)** on the login page (`sa` / `Ldb_Passw0rd!`). The demo database `ldb_demo`
  (from `docker/seed/mssql.sql`) is created by the `mssql-init` service. For the tests, run `WITH_SQLSRV=1 bin/test integration`
  (or set `LDB_TEST_SQLSRV_DSN/USER/PASS`; a `dblib:` DSN tests the FreeTDS path). The CI job is called `integration-sqlsrv`.

Please note: SQL Server schemas are shown under the database (default `dbo`). Paging uses `OFFSET … FETCH`, and an `ORDER BY` is added if it is missing.
There are no storage engines or charsets, comments are `MS_Description` extended properties, and IDENTITY cannot be added to or removed from an
existing column. A SQL dump of SQL Server tables uses `GO` batch separators for views, routines and triggers.

## Configuration

Configuration is optional: without it LDB offers the local MySQL/MariaDB and PostgreSQL servers. The quickest way to set it up:

```sh
php bin/setup            # interactive wizard, writes config/config.php
php bin/setup --check    # validate the configuration
```

Alternatively copy `config/config.sample.php` (every option, grouped and commented) to `config/config.php`, or set options from the environment as `LDB_<OPTION>` (for example `LDB_READ_ONLY=1`, `LDB_SERVERS='[{"id":"db","driver":"mysql","host":"db"}]'`), which is handy with Docker. Defaults are overridden by the file, and the file by the environment. See the [manual](docs/MANUAL.md#30-quick-setup) for the quick setup and the [full option reference](docs/MANUAL.md#31-all-options).

Generate the SQLite password hash:

```sh
php -r "echo password_hash('your-password', PASSWORD_DEFAULT), PHP_EOL;"
```

```php
return [
    'sqlite_paths' => ['/var/lib/ldb/sqlite'],
    'sqlite_password_hash' => '$2y$10$...',
];
```

## Security

Anyone who logs in gets the full permissions of their database account, including the SQL editor. The task of LDB is to ensure that
nobody gets more than that. Credentials are encrypted in the session (AES-256-GCM, key in a separate cookie), all POST requests
are CSRF-protected, cookies are `HttpOnly; SameSite=Strict`, a strict CSP is sent, and the login is rate-limited.
Please serve LDB over HTTPS, use `public/` as the document root, and restrict the allowed servers. [SECURITY.md](SECURITY.md) describes the
threat model and the deployment checklist.

**Reporting a vulnerability:** please do not open a public issue. Use a
[private security advisory](https://github.com/Pluxx/ldb/security/advisories/new) on GitHub, or write to
[dev@phongluutran.de](mailto:dev@phongluutran.de).

## Documentation

- [User manual](docs/MANUAL.md): installation, configuration, every feature, troubleshooting
- [SECURITY.md](SECURITY.md): threat model, deployment checklist, reporting
- [CHANGELOG.md](CHANGELOG.md): what changed in each release
- [TODO.md](TODO.md): roadmap and known limitations
- [docs/sso.md](docs/sso.md): single sign-on links for control panels
- [docs/nginx.conf.example](docs/nginx.conf.example): nginx + PHP-FPM example
- [ARCHITECTURE.md](ARCHITECTURE.md): API, data shapes and frontend rules, for contributors

## Development and contributing

```
public/           web root: index.php (SPA shell), api.php (JSON API), assets/dist/ (built, committed)
src/              PHP backend (namespace Ldb\, PSR-4): Kernel (route table), Controller, Db (drivers), Auth, Export, Import, Sql, Http
resources/js/     frontend sources: vanilla ES modules (views/, ui/, i18n/locales/, dev/mock-api.js)
resources/css/    Tailwind CSS v4 entry (app.css)
config/           config.sample.php, config.docker.php
docker/           PHP image and demo seed data for the dev stack
tests/            Unit and Integration (PHPUnit 9), e2e (Playwright browser tests)
bin/              build-assets, test, check-i18n.py
docs/             nginx.conf.example, sso.md (single sign-on links)
```

- **Code rules:** the code must run on PHP 7.4 to 8.5 and follow the [PER Coding Style](https://www.php-fig.org/per/coding-style/) (check with `composer cs`, fix with `composer cs-fix`), `declare(strict_types=1)`, prepared statements, identifiers only through `quoteIdentifier()`; inline scripts and `innerHTML` with data are not allowed. The API, the data shapes and the i18n, RTL and mobile rules are specified in [ARCHITECTURE.md](ARCHITECTURE.md).
- **Frontend build** (Tailwind v4 + esbuild + Lucide; output goes to `public/assets/dist/`):
  - With Docker, no local Node: `bin/build-assets` (runs `npm ci && npm run build` in `node:22-alpine`)
  - With local Node: `npm ci && npm run build`, or `npm run dev` to watch
- **UI without PHP:** serve `public/` statically and open it with `?mock=1` to use the mock API in the browser.
- **Tests:** see [TESTING.md](TESTING.md) for all test layers, how to run them and what a new feature must add. In short: `ddev ldb-test all` or `sh bin/test lint|unit|integration|all` (this runs in Docker, and the integration tests use the compose databases; use `PHP_VERSION=8.3 sh bin/test` for another PHP version), `npm test` for the JavaScript unit tests and `npm run test:e2e` for the browser tests. Without Docker, use `composer lint` and `composer test`.
- **i18n:** locales live in `resources/js/i18n/locales/<code>.js` (same keys as `en.js`, keep `{placeholders}`, plural keys `.one`/`.other`). To add or translate a locale, please edit or create the file, register it in `resources/js/i18n/index.js` and then run:

  ```sh
  python3 bin/check-i18n.py resources/js/i18n/locales
  ```

  Afterwards, rebuild the assets. Please never hard-code user-visible strings in views, but use `t()`.

**Contributing:** contributions are welcome. For larger changes, please open an issue first, so that we can agree on the approach.
Before you open a pull request, please run `sh bin/test all`, `npm test` and `npm run test:e2e`, and keep all translations complete
(`bin/check-i18n.py` must pass). If you change the frontend, please rebuild the assets and commit them.

**Adding a language:** copy `resources/js/i18n/locales/en.js` to `<code>.js` and translate it, register the language in `LOCALES` in
`resources/js/i18n/index.js` and in `resources/js/theme-boot.js` (the `supported` list, and the right-to-left list if needed), then run
`python3 bin/check-i18n.py resources/js/i18n/locales` and rebuild the assets.

## License

LDB is released under the [MIT license](LICENSE). Copyright (c) 2026 LDB contributors. Author: Phong Luu Tran.
