# LDB

**A modern, web-based database administration tool and a replacement for phpMyAdmin.**

[![CI](https://github.com/Pluxx/ldb/actions/workflows/ci.yml/badge.svg)](https://github.com/Pluxx/ldb/actions/workflows/ci.yml) [![Release](https://img.shields.io/github/v/release/Pluxx/ldb?include_prereleases)](https://github.com/Pluxx/ldb/releases/latest) [![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE) [![PHP](https://img.shields.io/badge/PHP-%3E%3D%207.4-777bb4)](#requirements) [![Languages](https://img.shields.io/badge/languages-20-brightgreen)](#highlights)

LDB works with **MySQL / MariaDB / Percona**, **PostgreSQL**, **SQLite** and **Microsoft SQL Server** (phpMyAdmin supports
only MySQL and MariaDB). The backend is plain PHP without runtime Composer dependencies, and the frontend is prebuilt, so
you install it on any PHP server with one uploaded file or by unzipping it. The full user manual is available here: [docs/MANUAL.md](docs/MANUAL.md)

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
- Data grid with sorting, search, pagination, a filter builder with saved filters, and foreign-key links in both directions: to the referenced row and to the rows that refer to it
- Inline edits, inserts and deletes are collected in a batch, reviewed as SQL and applied in one transaction; one value can be set in several rows at once
- Saved column visibility, record view, selection statistics (sum, average, min, max), copy as `INSERT`, `UPDATE`, `WHERE` or `IN (…)` list, CSV download, auto-refresh and a **Stop** button for slow loads

**SQL editor**
- Syntax highlighting, dialect-aware autocomplete (with join conditions from the foreign keys) and formatter, variables (`:name`), multiple statements and result sets, `EXPLAIN`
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
- Command palette (Ctrl/Cmd+K), keyboard shortcuts (F1 lists them), light, dark or system theme, mobile friendly layout, no CDN (works offline)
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

**With the installer** (one file, also for upgrades):

1. Download `ldb-installer.php` from the [latest release](https://github.com/Pluxx/ldb/releases/latest) and upload it to your website.
2. Open it in the browser, for example `https://example.com/ldb-installer.php`, and follow the steps. It asks for a code from a
   file that it creates next to itself, so nobody else can use it, and deletes itself at the end.

On the command line: `php ldb-installer.php --dir=/srv/ldb`, then `php /srv/ldb/bin/setup`.

**With the archive:**

1. Download `ldb-<version>.zip` from the [latest release](https://github.com/Pluxx/ldb/releases/latest) and verify it against `SHA256SUMS`.
2. Unzip it on your PHP server and point the `DocumentRoot` at the `public/` directory (recommended). Or unzip it into the
   web root, for example as `https://example.com/ldb/`: the root `.htaccess` then serves `public/` and denies access to
   internal files (this needs `mod_rewrite`).
3. Open the URL and log in with the credentials of your database account.

Neither way needs Composer or Node.js, and [configuration](#configuration) is optional. The manual covers
[Apache](docs/MANUAL.md#23-apache), [nginx](docs/MANUAL.md#24-nginx-and-php-fpm), a [git clone](docs/MANUAL.md#22-git-clone),
the [SQL Server drivers](docs/MANUAL.md#26-sql-server-drivers) and [upgrading](docs/MANUAL.md#27-upgrading).

### Try it with Docker

```sh
git clone https://github.com/Pluxx/ldb.git
cd ldb
docker compose up -d --build --wait
```

Then open <http://localhost:8080> and log in with the preset **MariaDB 11 (docker)** (`root` / `root`). The stack also contains
MySQL 8.0 and PostgreSQL 17, each with the multilingual demo database `ldb_demo`. `docker compose down` stops it. SQL Server
and the other logins are described [in the manual](docs/MANUAL.md#25-docker-development-stack).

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

## Configuration

Configuration is optional: without it LDB offers the local MySQL/MariaDB and PostgreSQL servers. The quickest way to set it up:

```sh
php bin/setup            # interactive wizard, writes config/config.php
php bin/setup --check    # validate the configuration
```

Alternatively copy `config/config.sample.php` (every option, grouped and commented) to `config/config.php`, or set options from the environment as `LDB_<OPTION>` (for example `LDB_READ_ONLY=1`, `LDB_SERVERS='[{"id":"db","driver":"mysql","host":"db"}]'`), which is handy with Docker. Defaults are overridden by the file, and the file by the environment. See the [manual](docs/MANUAL.md#30-quick-setup) for the quick setup and the [full option reference](docs/MANUAL.md#31-all-options).

SQLite needs a password hash and the allowed directories before anyone can log in, see [SQLite](docs/MANUAL.md#33-sqlite).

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
- [TESTING.md](TESTING.md): how to run the tests and what a new feature must add

## Development and contributing

```
public/           web root: index.php (SPA shell), api.php (JSON API), assets/dist/ (built, committed)
src/              PHP backend (namespace Ldb\, PSR-4): Kernel (route table), Controller, Db (drivers), Auth, Export, Import, Sql, Http
resources/js/     frontend sources: vanilla ES modules (views/, ui/, sql/, i18n/locales/)
resources/css/    Tailwind CSS v4 entry (app.css)
config/           config.sample.php and the presets of the Docker and DDEV stacks
installer/        template of the single-file installer (built by bin/package)
docker/           PHP image and demo seed data for the dev stack
tests/            Unit and Integration (PHPUnit 9), e2e (Playwright browser tests)
bin/              setup, twofa and sso-link for administrators; build-assets, build-installer, test, check-i18n.py and package for development
docs/             user manual, single sign-on, nginx example
```

- **Development environment:** `ddev start` serves LDB at <https://ldb.ddev.site> with all databases and demo data ([details](docs/MANUAL.md#25-docker-development-stack)); `ddev sqlserver on` adds SQL Server.
- **Code rules:** the code must run on PHP 7.4 to 8.5 and follow the [PER Coding Style](https://www.php-fig.org/per/coding-style/) (check with `composer cs`, fix with `composer cs-fix`), `declare(strict_types=1)`, prepared statements, identifiers only through `quoteIdentifier()`; inline scripts and `innerHTML` with data are not allowed. The API, the data shapes and the i18n, RTL and mobile rules are specified in [ARCHITECTURE.md](ARCHITECTURE.md).
- **Frontend build** (Tailwind v4 + esbuild + Lucide; output goes to `public/assets/dist/`):
  - With Docker, no local Node: `bin/build-assets` (runs `npm ci && npm run build` in `node:22-alpine`)
  - With local Node: `npm ci && npm run build`, or `npm run dev` to watch
- **UI without PHP:** run `npm run dev`, serve `public/` statically and open it with `?mock=1` to use a mock API in the browser. Run `npm run build` before you commit.
- **Tests:** `ddev ldb-test all` or `sh bin/test all` for PHP, `npm test` for the JavaScript unit tests and `npm run test:e2e` for the browser tests. See [TESTING.md](TESTING.md).
- **Texts:** never hard-code user-visible strings, use `t()`. Every locale in `resources/js/i18n/locales/` needs all keys of `en.js`.

**Contributing:** contributions are welcome. For larger changes, please open an issue first, so that we can agree on the approach.
Before you open a pull request, please run `sh bin/test all`, `npm test` and `npm run test:e2e`, and keep all translations complete
(`bin/check-i18n.py` must pass). If you change the frontend, please rebuild the assets and commit them.

**Adding or correcting a language:** edit the file in `resources/js/i18n/locales/`, or copy `en.js` to `<code>.js`, translate it (keep `{placeholders}` and the plural keys `.one`/`.other`) and register the language in `LOCALES` in
`resources/js/i18n/index.js` and in `resources/js/theme-boot.js` (the `supported` list, and the right-to-left list if needed). Then run
`python3 bin/check-i18n.py --strict resources/js/i18n/locales` and rebuild the assets.

## License

LDB is released under the [MIT license](LICENSE). Copyright (c) 2026 LDB contributors. Author: Phong Luu Tran.
