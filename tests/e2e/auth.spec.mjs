// Login form per engine, failures, logout, several connections, read-only + environment tag, direct login.
import { test, expect, loginUI, loginApi, pageApi, PRESETS, BASE_URL, routes, go, openTable, DEMO_DB } from './fixtures.mjs';

const connButton = (page) => page.getByRole('banner').getByRole('button', { name: /^Switch connection/ });

test.describe('login form', () => {
  for (const preset of ['mariadb', 'pgsql', 'sqlite']) {
    test(`logs in with the ${preset} preset`, async ({ page }) => {
      const conn = await loginUI(page, preset);
      expect(conn).toMatch(/^[A-Za-z0-9_-]+$/);
      await expect(page.getByRole('main').getByRole('heading', { level: 1 })).toHaveText(
        { mariadb: 'MariaDB', pgsql: 'PostgreSQL', sqlite: 'SQLite' }[preset],
      );
      await expect(connButton(page)).toBeVisible();
    });
  }

  test('the database of a preset does not stay with the next one', async ({ page }) => {
    await page.route('**/api.php?action=auth.status*', async (route) => {
      const response = await route.fetch();
      const json = await response.json();
      const preset = { driver: 'mysql', host: 'x', port: 3306, user: null, read_only: false, env: null };
      json.data.presets = [{ ...preset, id: 'a', label: 'A', database: 'app' }, { ...preset, id: 'b', label: 'B', database: null }];
      await route.fulfill({ response, json });
    });
    await page.goto('/#/login');
    const database = page.getByRole('textbox', { name: 'Database' });
    await page.getByLabel('Preset').selectOption('a');
    await expect(database).toHaveValue('app');
    await page.getByLabel('Preset').selectOption('b');
    await expect(database).toHaveValue('');
    await database.fill('mine');
    await page.getByLabel('Preset').selectOption('');
    await page.getByLabel('Preset').selectOption('b');
    await expect(database).toHaveValue('mine');
  });

  test('wrong password shows an error and keeps the form', async ({ page }) => {
    await page.goto('/#/login');
    await page.getByLabel('Preset').selectOption(PRESETS.mariadb.preset);
    await page.getByLabel('User', { exact: true }).fill(PRESETS.mariadb.user);
    await page.getByLabel('Password', { exact: true }).fill('definitely-wrong');
    await page.getByRole('button', { name: 'Connect' }).click();
    await expect(page.getByRole('alert').filter({ hasText: /Login failed|Access denied/ })).toBeVisible();
    await expect(page.getByLabel('Password', { exact: true })).toHaveValue('');
    await expect(page).toHaveURL(/#\/login/);
  });

  test('log out returns to the login page', async ({ page }) => {
    await loginApi(page, 'mariadb');
    await page.getByRole('button', { name: 'Log out' }).click();
    await expect(page).toHaveURL(/#\/login/);
    await expect(page.getByRole('button', { name: 'Connect' })).toBeVisible();
    // The session is gone server-side too.
    const status = await pageApi(page, 'auth.status');
    expect(status.connections).toEqual([]);
  });

  test('adds a second connection and switches between them', async ({ page }) => {
    const first = await loginApi(page, 'mariadb');
    await connButton(page).click();
    await page.getByRole('menuitem', { name: /^Add connection/ }).click();
    await expect(page.getByRole('heading', { name: 'Add a connection' })).toBeVisible();
    const second = await loginUI(page, 'pgsql', { add: true });
    expect(second).not.toBe(first);
    await expect(connButton(page)).toContainText('postgres');

    await connButton(page).click();
    const items = page.getByRole('menu').getByRole('menuitemradio');
    await expect(items).toHaveCount(2);
    await expect(items.nth(1)).toHaveAttribute('aria-checked', 'true');
    await items.nth(0).click();
    await expect(page).toHaveURL(new RegExp(`#/c/${first}$`));
    await expect(page.getByRole('main').getByRole('heading', { level: 1 })).toHaveText('MariaDB');
  });
});

test.describe('read-only production preset', () => {
  test('shows the environment tag and hides all write actions', async ({ page }) => {
    const conn = await loginApi(page, 'mariadb-ro');
    await expect(page.locator('html')).toHaveAttribute('data-env', 'production');
    await expect(connButton(page)).toContainText('Production');
    await expect(connButton(page)).toContainText('Read-only');
    await expect(page).toHaveTitle(/^\[Production\] /);

    await openTable(page, conn, DEMO_DB, null, 'orders');
    const tabs = page.getByRole('tablist', { name: 'Table views' });
    await expect(tabs.getByRole('tab', { name: 'Browse' })).toBeVisible();
    await expect(tabs.getByRole('tab', { name: 'Insert' })).toHaveCount(0);
    const toolbar = page.getByRole('toolbar', { name: 'Table actions' });
    for (const name of ['Insert', 'Edit', 'Duplicate', 'Delete', 'Edit settings']) {
      await expect(toolbar.getByRole('button', { name, exact: true })).toHaveCount(0);
    }
    // Double-click does not open a cell editor.
    await page.getByTestId('datagrid').locator('tbody tr[data-r="0"] td[data-col="status"]').dblclick();
    await expect(page.locator('.dg-editor')).toHaveCount(0);

    // Server view: no "New database" / "Drop database".
    await go(page, routes.server(conn));
    await expect(page.getByRole('region', { name: 'Databases' }).getByRole('link', { name: DEMO_DB })).toBeVisible();
    await expect(page.getByRole('button', { name: 'New database' })).toHaveCount(0);
    await expect(page.getByRole('button', { name: /^Drop database/ })).toHaveCount(0);
  });

  test('the server refuses writes (403 read_only)', async ({ page }) => {
    const conn = await loginApi(page, 'mariadb-ro');
    const err = await pageApi(page, 'table.insert', { conn, db: DEMO_DB, table: 'orders', values: { customer_id: 1 } }).catch((e) => e.message);
    expect(err).toContain('read_only');
    const sqlErr = await pageApi(page, 'sql.execute', { conn, db: DEMO_DB, sql: "UPDATE orders SET status = 'paid'" })
      .then((res) => res.results[0].error, (e) => e.message);
    expect(sqlErr).toBeTruthy();
  });
});

test('direct login (signon.php) is disabled: 404 page', async ({ page }) => {
  await page.goto('/');
  const [response] = await Promise.all([
    page.waitForResponse((r) => r.url().includes('signon.php')),
    page.evaluate((base) => {
      const f = document.createElement('form');
      f.method = 'POST';
      f.action = `${base}signon.php`;
      for (const [k, v] of Object.entries({ preset: 'mariadb', user: 'root', password: 'root' })) {
        const i = document.createElement('input');
        i.type = 'hidden'; i.name = k; i.value = v; f.appendChild(i);
      }
      document.body.appendChild(f);
      f.submit();
    }, BASE_URL),
  ]);
  expect(response.status()).toBe(404);
  await expect(page.getByRole('heading', { name: 'Single sign-on failed' })).toBeVisible();
  await expect(page.getByText('Direct login is not enabled on this server.')).toBeVisible();
  await expect(page.getByRole('link', { name: 'sign in manually' })).toHaveAttribute('href', /#\/login/);
});

test.describe('two-factor page (answers of the server simulated)', () => {
  const answer = (page, action, data) => page.route(`**/api.php?action=${action}*`, async (route) => { await data.wait; await route.fulfill({ json: { ok: true, data } }); });

  test('new recovery codes are shown although the dialog was closed too early', async ({ page }) => {
    const conn = await loginApi(page, 'mariadb');
    let release;
    await answer(page, 'twofa.status', { enabled: true, available: true, account: 'root', recovery_remaining: 3 });
    await answer(page, 'twofa.recoveryRegenerate', { recovery_codes: ['aaaa-bbbb'], wait: new Promise((resolve) => { release = resolve; }) });
    await go(page, `#/c/${conn}/security`);
    await page.getByRole('button', { name: 'New recovery codes' }).click();
    await page.getByRole('dialog').getByRole('textbox').fill('123456');
    await page.getByRole('dialog').getByRole('button', { name: 'Confirm' }).click();
    await page.keyboard.press('Escape');
    release();
    await expect(page.getByRole('dialog')).toContainText('aaaa-bbbb');
  });

  test('a name too long for the QR code leaves the key; setup leads to the page asked for', async ({ page }) => {
    const conn = await loginApi(page, 'mariadb');
    await answer(page, 'twofa.status', { enabled: false, available: true, account: 'x', enroll_required: true });
    await answer(page, 'twofa.enrollStart', { uri: `otpauth://totp/${'x'.repeat(400)}`, secret: 'ABCDEFGH', account: 'x' });
    await answer(page, 'twofa.enrollConfirm', { recovery_codes: ['aaaa-bbbb'] });
    await go(page, `#/c/${conn}/security?next=${encodeURIComponent('/c/old/sql?db=mysql')}`);
    await expect(page.getByRole('main')).toContainText('ABCD EFGH');
    await page.getByRole('main').getByRole('textbox').fill('123456');
    await page.getByRole('dialog').getByRole('button').last().click();
    await expect(page.getByRole('combobox', { name: 'Database' })).toHaveValue('mysql');
  });
});
