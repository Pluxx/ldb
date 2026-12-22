# WCAG 2.2 AA: open checks

Delete this file when the list is done.

## Checked (2026-12-22)

- **Chromium:** `tests/e2e/a11y.spec.mjs` covers the login page, 29 screens, dialogs and menus, light and dark (axe, square
  corners, 320 px width, alternatives to dragging, focus not hidden by the pending changes bar). Part of `npm run test:e2e`.
- **WebKit (Safari's engine):** the same spec. The contrast errors of the dark theme were a bug: with "reduce motion", every element
  had a 0.01 ms transition of every property, so inherited colours reached the text late.
- **Firefox:** last run before the dark red palette, 37 of 38 passed; the failing point is fixed.
- **Every button** (`tests/a11y/crawl.mjs`): MariaDB 429, MySQL 431, PostgreSQL 424 and SQLite 331 states. One finding, `target-size`
  after "Add column" on the structure page: the pending changes bar partly covers what is scrolled under it. The page can be
  scrolled, and the focus now stays clear of the bar, so this is not a violation; the crawl still reports it. The header
  buttons "not opened" on the insert page are behind its dialog, as intended. SQL Server (692 states) was last run before the latest fixes.
- **Accessibility tree in Chromium**, by keyboard: login, browse, create table and SQL editor.

## Open (needs people or devices)

1. **Screen readers:** nobody has used LDB with NVDA, JAWS, VoiceOver or Orca yet. Try login, browse and edit a row, create a table, run a
   query, and the diagram.
2. **Real Safari and iOS**, and 200 % text size in the browser settings.

## How to run

```bash
npm run test:e2e -- a11y                                             # Chromium
LDB_E2E_FIREFOX=1 npm run test:e2e -- a11y --project=firefox

# WebKit in Docker, against the DDEV site (use the image of the installed Playwright version)
docker run --rm --network host --ipc=host --add-host ldb.ddev.site:127.0.0.1 -u "$(id -u):$(id -g)" \
  -e HOME=/tmp -e LDB_E2E_WEBKIT=1 -e LDB_E2E_WORKERS=2 -v "$PWD":/w:ro -w /w \
  mcr.microsoft.com/playwright:v1.66.1-noble \
  npx playwright test a11y --project=webkit --reporter=line --output=/tmp/results

ENG=mariadb node tests/a11y/crawl.mjs                                # or mysql, pgsql, sqlite: 10 to 20 minutes each
```

SQL Server is not in the default DDEV web container. The crawl expects an LDB with the `sqlsrv` PHP extension at
`http://localhost:8098/` (another address: `B=http://host:port/`) and the server of `docker compose --profile mssql up -d mssql`.
