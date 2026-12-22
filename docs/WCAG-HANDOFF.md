# WCAG 2.2 AA: open checks

Postponed on 2026-12-22 while LDB is in development. Delete this file when the list is done.

## Checked

- **Chromium:** `tests/e2e/a11y.spec.mjs` covers the login page, 29 screens, dialogs and menus, light and dark (axe, square
  corners, 320 px width, alternatives to dragging). It is part of `npm run test:e2e`.
- **Firefox:** the same spec with the design before the dark red palette: 37 of 38 passed. The failing one was a bug (half of the
  column resize handle lay under the next header cell). It is fixed; five tests were repeated with the new palette and pass.
- **Every button, before the last fixes** (`tests/a11y/crawl.mjs`): SQL Server 692, PostgreSQL 388 and SQLite 318 states.
  Findings: the filter button's name (fixed since) and the two points below. Some buttons could not be opened (37, 31 and 18),
  because the script got stuck on unsaved changes; that is corrected in the script, but it has not completed a run since.
- **Accessibility tree in Chromium**, by keyboard: login, browse, create table and SQL editor. The stops have names, and
  row counts, query results and errors are announced.

## Open

1. **WebKit (Safari's engine):** the spec fails in the dark theme with `color-contrast` on text that inherits its colour. The run
   was stopped at test 26 of 38. A separate script that waited 500 ms after the theme switch found no violation, nor did a login
   page loaded in dark, so stale colours right after the switch are likely, but this is not proven. Waiting two frames in
   `expectAccessible()` was not enough. Next: load each screen in the dark theme instead of switching it.
2. **Table structure page:** the crawl reported `target-size` for "New trigger" as partly covered after "Add column" and
   "Refresh" (PostgreSQL, SQLite). It could not be reproduced by hand; a toast message is the suspect. The crawl now
   records visible toasts.
3. **Command palette, light theme:** low contrast was reported once (SQLite), probably measured during the theme switch.
   The crawl now waits longer. Confirm that it is gone.
4. **Repeat the crawl** on the current build for all engines. MariaDB and MySQL have not completed a run.
5. **Screen readers:** nobody has used LDB with NVDA, JAWS, VoiceOver or Orca yet. Try login, browse and edit a row, create a table, run a
   query, and the diagram.
6. **Real Safari and iOS**, and 200 % text size in the browser settings.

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
