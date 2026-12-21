/**
 * Shared fixtures and helpers for the LDB browser tests (Playwright). See TESTING.md.
 *
 * Environment (defaults = DDEV, https://ldb.ddev.site with config/config.ddev.php):
 *   LDB_E2E_BASE_URL      app URL (docker compose stack: http://localhost:8080)
 *   LDB_E2E_SQLITE_DIR    directory of the SQLite demo file as the *server* sees it
 *                         (DDEV /var/www/html/var/sqlite, compose /var/www/data)
 *   LDB_E2E_MYSQL_USER / _PASSWORD, LDB_E2E_PGSQL_USER / _PASSWORD, LDB_E2E_SQLITE_PASSWORD
 * Preset ids (mariadb, mysql, pgsql, mariadb-ro) are the same in both configs.
 *
 * Isolation: specs never change the demo database. A spec that writes calls testDatabase(), which
 * creates `ldb_e2e_<time>_<random>` through the app's own API before the file's tests and drops it
 * afterwards (global-setup.mjs removes leftovers of aborted runs). The tests of one file run in order
 * (fullyParallel: false); files run in parallel workers.
 */
import { test as base, expect, request as pwRequest } from '@playwright/test';

export { expect };

const env = process.env;
export const BASE_URL = (env.LDB_E2E_BASE_URL || 'https://ldb.ddev.site').replace(/\/+$/, '') + '/';
export const SQLITE_DIR = (env.LDB_E2E_SQLITE_DIR || '/var/www/html/var/sqlite').replace(/\/+$/, '');
export const DEMO_DB = 'ldb_demo';

/** Login parameters (auth.login) per preset key. */
export const PRESETS = {
  mariadb: { driver: 'mysql', preset: 'mariadb', user: env.LDB_E2E_MYSQL_USER || 'root', password: env.LDB_E2E_MYSQL_PASSWORD || 'root' },
  mysql: { driver: 'mysql', preset: 'mysql', user: env.LDB_E2E_MYSQL_USER || 'root', password: env.LDB_E2E_MYSQL_PASSWORD || 'root' },
  pgsql: { driver: 'pgsql', preset: 'pgsql', user: env.LDB_E2E_PGSQL_USER || 'postgres', password: env.LDB_E2E_PGSQL_PASSWORD || 'postgres' },
  // read-only preset tagged env 'production' (config.ddev.php / config.docker.php)
  'mariadb-ro': { driver: 'mysql', preset: 'mariadb-ro', user: env.LDB_E2E_MYSQL_USER || 'root', password: env.LDB_E2E_MYSQL_PASSWORD || 'root' },
  sqlite: { driver: 'sqlite', file: `${SQLITE_DIR}/demo.sqlite`, password: env.LDB_E2E_SQLITE_PASSWORD || 'sqlite' },
};

/** Database name of the demo per preset in routes (SQLite has the single database "main"; PG uses a schema). */
export const DEMO = {
  mariadb: { db: DEMO_DB, schema: null },
  mysql: { db: DEMO_DB, schema: null },
  'mariadb-ro': { db: DEMO_DB, schema: null },
  pgsql: { db: DEMO_DB, schema: 'public' },
  sqlite: { db: 'main', schema: null },
};

/** Unique name for throw-away databases/tables: ldb_e2e_<base36 seconds>_<random>. */
export function uniqueName(prefix = 'ldb_e2e') {
  return `${prefix}_${Math.floor(Date.now() / 1000).toString(36)}_${Math.random().toString(36).slice(2, 8)}`;
}

// ------------------------------------------------------------------ API client

/**
 * Minimal client for api.php on its own request context (own session), for setup/teardown.
 * In-browser calls use pageApi() so they share the page's session.
 */
export class LdbApi {
  /** @param {import('@playwright/test').APIRequestContext} ctx */
  constructor(ctx) { this.ctx = ctx; this.csrf = ''; this.conn = null; }

  static async open(presetKey = 'mariadb') {
    const ctx = await pwRequest.newContext({ baseURL: BASE_URL, ignoreHTTPSErrors: true });
    const api = new LdbApi(ctx);
    await api.login(presetKey);
    return api;
  }

  async call(action, params = {}) {
    if (!this.csrf) this.csrf = (await this.raw('auth.status')).csrf;
    return this.raw(action, { conn: this.conn, ...params });
  }

  async raw(action, params = {}) {
    const res = await this.ctx.post(`api.php?action=${encodeURIComponent(action)}`, {
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': this.csrf },
      data: params,
    });
    const json = await res.json().catch(() => null);
    if (!json || !json.ok) throw new Error(`${action} failed (${res.status()}): ${JSON.stringify(json?.error || json)}`);
    return json.data;
  }

  async login(presetKey) {
    const data = await this.raw('auth.login', PRESETS[presetKey]);
    if (data.twofa_required) throw new Error(`Preset ${presetKey} has two-factor authentication enabled; reset it (bin/twofa reset) for the E2E tests`);
    this.csrf = data.csrf;
    this.conn = data.conn;
    return data.conn;
  }

  /** Run SQL (one or more statements) in a database; throws on the first failing statement. */
  async sql(sql, db = null) {
    const data = await this.call('sql.execute', { db, sql, stop_on_error: true });
    const failed = (data.results || []).find((r) => r.error);
    if (failed) throw new Error(`SQL failed: ${failed.error}\n${failed.sql}`);
    return data.results;
  }

  async listDatabases() { return (await this.call('db.list')).map((d) => d.name); }
  async createDatabase(name) { await this.call('db.create', { name }); }
  async dropDatabase(name) { await this.call('db.drop', { name }); }

  async close() {
    try { await this.raw('auth.logout'); } catch { /* session may be gone */ }
    await this.ctx.dispose();
  }
}

/**
 * Per spec file: a fresh database `ldb_e2e_…` on a preset, created before the first test of the
 * file (or describe block) and dropped after the last. `setupSql` runs inside it.
 * @returns {{name: string, preset: string}}  name is set once beforeAll has run
 */
export function testDatabase(t, { preset = 'mariadb', setupSql = '' } = {}) {
  const handle = { name: '', preset };
  t.beforeAll(async () => {
    const api = await LdbApi.open(preset);
    try {
      handle.name = uniqueName();
      await api.createDatabase(handle.name);
      if (setupSql) await api.sql(setupSql, handle.name);
    } finally { await api.close(); }
  });
  t.afterAll(async () => {
    if (!handle.name) return;
    const api = await LdbApi.open(preset);
    try { await api.dropDatabase(handle.name); } finally { await api.close(); }
  });
  return handle;
}

// ------------------------------------------------------------------ browser helpers

/** Call the API from inside the page (same session and CSRF token as the app). */
export async function pageApi(page, action, params = {}) {
  return page.evaluate(async ([a, p]) => {
    const st = await (await fetch('api.php?action=auth.status', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' })).json();
    const r = await fetch(`api.php?action=${a}`, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': st.data.csrf }, body: JSON.stringify(p) });
    const j = await r.json();
    if (!j.ok) throw new Error(`${a}: ${JSON.stringify(j.error)}`);
    return j.data;
  }, [action, params]);
}

/**
 * Fast login without the form: auth.login on the browser context's own request context (shares
 * the cookies), then open the app on the new connection. Returns the connection id.
 */
export async function loginApi(page, presetKey = 'mariadb', extra = {}) {
  const req = page.context().request;
  const status = await (await req.post(`${BASE_URL}api.php?action=auth.status`, { data: {} })).json();
  const res = await req.post(`${BASE_URL}api.php?action=auth.login`, {
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': status.data?.csrf || '' },
    data: { ...PRESETS[presetKey], ...extra },
  });
  const json = await res.json();
  if (!json.ok) throw new Error(`login ${presetKey} failed: ${JSON.stringify(json.error)}`);
  const conn = json.data.conn;
  await page.goto(`/#/c/${conn}`);
  await expect(page.locator('#main')).toBeVisible();
  return conn;
}

/**
 * Log in through the login form (preset select, credentials). Leaves the page on the server view.
 * @param {import('@playwright/test').Page} page
 */
export async function loginUI(page, presetKey, { add = false } = {}) {
  await page.goto(add ? '/#/login?add=1' : '/#/login');
  const p = PRESETS[presetKey];
  const form = page.locator('form');
  await expect(form.getByRole('button', { name: 'Connect' })).toBeVisible();
  if (p.driver === 'sqlite') {
    await page.getByLabel('Preset').selectOption('');
    await page.getByRole('radio', { name: /SQLite/ }).click();
    await page.getByLabel('Database file').fill(p.file);
  } else {
    await page.getByLabel('Preset').selectOption(p.preset);
    await page.getByLabel('User', { exact: true }).fill(p.user);
  }
  await page.getByLabel('Password', { exact: true }).fill(p.password);
  await form.getByRole('button', { name: 'Connect' }).click();
  await expect(page).toHaveURL(/#\/c\/[^/]+$/);
  return page.url().replace(/.*#\/c\//, '');
}

/** Set the hash route (no reload). Wait for the view's content afterwards (openTable() does it for browse). */
export async function go(page, hash) {
  await page.evaluate((h) => { location.hash = h; }, hash.startsWith('#') ? hash : `#${hash}`);
}

/** Route builders (mirror resources/js/router.js `href`). */
const enc = (s) => encodeURIComponent(String(s)).replace(/@/g, '%40');
const dbSeg = (db, schema) => `${enc(db)}${schema ? `@${enc(schema)}` : ''}`;
const qs = (params) => {
  if (!params) return '';
  const s = new URLSearchParams(Object.entries(params).map(([k, v]) => [k, typeof v === 'string' ? v : JSON.stringify(v)])).toString();
  return s ? `?${s}` : '';
};
export const routes = {
  server: (conn) => `#/c/${enc(conn)}`,
  sql: (conn, params) => `#/c/${enc(conn)}/sql${qs(params)}`,
  db: (conn, db, schema) => `#/c/${enc(conn)}/db/${dbSeg(db, schema)}`,
  insights: (conn, db, schema) => `#/c/${enc(conn)}/db/${dbSeg(db, schema)}/insights`,
  createTable: (conn, db, schema) => `#/c/${enc(conn)}/db/${dbSeg(db, schema)}/create`,
  import: (conn, params) => `#/c/${enc(conn)}/import${qs(params)}`,
  export: (conn, params) => `#/c/${enc(conn)}/export${qs(params)}`,
  table: (conn, db, schema, table, tab = 'browse', params) => `#/c/${enc(conn)}/db/${dbSeg(db, schema)}/t/${enc(table)}/${enc(tab)}${qs(params)}`,
};

const isAction = (action) => (r) => r.url().includes(`action=${action}`) && r.request().method() === 'POST';

/** Wait for the next response of an API action (register before triggering it). */
export function waitForApi(page, action) {
  return page.waitForResponse(isAction(action));
}

/** The browse data grid (wrapper with aria-busy). */
export const grid = (page) => page.getByTestId('datagrid').first();

/** Wait until the grid is not loading. */
export async function waitForGrid(page) {
  await expect(grid(page)).toHaveAttribute('aria-busy', 'false');
}

/**
 * Open a table tab and wait until its data is loaded (browse: table.browse answered, grid idle).
 */
export async function openTable(page, conn, db, schema, table, tab = 'browse', params) {
  const loaded = tab === 'browse' ? waitForApi(page, 'table.browse') : null;
  await go(page, routes.table(conn, db, schema, table, tab, params));
  if (loaded) {
    await loaded;
    await waitForGrid(page);
  }
}

/** Data rows of the browse grid (rendered rows only: the grid is virtualized). */
export const gridRows = (page) => grid(page).locator('tbody tr[data-r]');
/** One cell by visible row index and column name. */
export function cell(page, rowIndex, column) {
  return grid(page).locator(`tbody tr[data-r="${rowIndex}"] td[data-col="${column}"]`);
}

/** Toast notifications (bottom corner). */
export const toasts = (page) => page.getByTestId('toast');
export async function expectToast(page, text, type) {
  const tst = toasts(page).filter({ hasText: text }).last();
  await expect(tst).toBeVisible();
  if (type) await expect(tst).toHaveAttribute('data-type', type);
  return tst;
}

/** Visible dialog (modal) on top. */
export const dialog = (page) => page.locator('dialog[open]').last();

/** Read the clipboard (Chromium projects grant clipboard-read). */
export const clipboardText = (page) => page.evaluate(() => navigator.clipboard.readText());

/** True for the phone-sized project (toolbar actions move into the "More" menu, sidebar is a drawer). */
export const isMobile = (page) => (page.viewportSize()?.width || 1280) < 640;

/**
 * Click a browse toolbar action: the button on wide screens, the "More" overflow menu entry on phones.
 * @param {string|RegExp} name  accessible name (button) / menu item text
 */
export async function toolbarAction(page, name) {
  const toolbar = page.getByRole('toolbar').first();
  const btn = toolbar.getByRole('button', { name, exact: typeof name === 'string' });
  if (await btn.isVisible()) { await btn.click(); return; }
  await toolbar.getByRole('button', { name: 'More actions', exact: true }).click();
  await page.getByRole('menu').getByRole('menuitem', { name, exact: typeof name === 'string' }).click();
}

/** Errors in the browser console / uncaught exceptions; assert empty at the end of a test. */
export function collectErrors(page) {
  const errors = [];
  page.on('pageerror', (e) => errors.push(`pageerror: ${e.message}`));
  page.on('console', (m) => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) errors.push(`console: ${m.text()}`); });
  return errors;
}

/** Elements in <main> that stick out of the viewport horizontally without a scrolling ancestor. */
export function horizontalOverflow(page) {
  return page.evaluate(() => {
    const w = document.documentElement.clientWidth;
    const out = [];
    document.querySelectorAll('main *').forEach((e) => {
      const r = e.getBoundingClientRect();
      if (!r.width || (r.right <= w + 1 && r.left >= -1) || getComputedStyle(e).position === 'fixed') return;
      for (let p = e.parentElement; p; p = p.parentElement) if (/(auto|scroll|hidden|clip)/.test(getComputedStyle(p).overflowX)) return;
      out.push(`${e.tagName.toLowerCase()} ${Math.round(r.left)}..${Math.round(r.right)} "${(e.textContent || '').trim().slice(0, 40)}"`);
    });
    return { scrollWidth: document.documentElement.scrollWidth, width: w, offenders: out.slice(0, 10) };
  });
}

// ------------------------------------------------------------------ test with fixtures

/**
 * `test` with:
 *   preset  (option, default 'mariadb')    which login the `conn` fixture uses
 *   conn    logged-in connection id; the page is open on the server view
 *   errors  console errors / page errors collected during the test (checked automatically)
 */
export const test = base.extend({
  preset: ['mariadb', { option: true }],
  errors: [async ({ page }, use, testInfo) => {
    const errors = collectErrors(page);
    await use(errors);
    if (testInfo.status === testInfo.expectedStatus && !testInfo.annotations.some((a) => a.type === 'allow-console-errors')) {
      expect(errors, 'no console errors / uncaught exceptions').toEqual([]);
    }
  }, { auto: true }],
  conn: async ({ page, preset }, use) => {
    await use(await loginApi(page, preset));
  },
});
