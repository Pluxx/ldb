// Schema compare: the script belongs to the current selection, choices while something is still loading,
// leaving the page, and the URL. Plus the database overview (views, routines that share a name).
import { test, expect, testDatabase, routes, go, loginApi, waitForApi, dialog, DEMO_DB } from './fixtures.mjs';

const main = (page) => page.getByRole('main');
const compareButton = (page) => main(page).getByRole('button', { name: 'Compare', exact: true });

/** Hold the answers of an API action until the returned function is called. */
async function hold(page, action, matches = () => true) {
  let release;
  const held = new Promise((resolve) => { release = resolve; });
  await page.route(`**/api.php?action=${action}`, async (route) => {
    if (matches(route.request().postDataJSON())) await held;
    await route.continue().catch(() => {});
  });
  return release;
}

test.describe('schema compare', () => {
  const db = testDatabase(test, { setupSql: 'CREATE TABLE t_a (id INT PRIMARY KEY); CREATE VIEW v_a AS SELECT id FROM t_a; INSERT INTO t_a VALUES (1)' });
  const url = (conn) => `#/c/${conn}/db/${db.name}/diff?sdb=${DEMO_DB}`;

  test('another selection takes the script away', async ({ page, conn }) => {
    await go(page, url(conn));
    await compareButton(page).click();
    const generate = main(page).getByRole('button', { name: 'Generate script' });
    const script = main(page).getByRole('heading', { name: 'Migration script' });
    await generate.click();
    await expect(script).toBeVisible();
    const box = main(page).getByRole('checkbox', { name: /^(Include|Select)/ }).first();
    await box.focus();
    await page.keyboard.press('Space');
    await expect(script).toBeHidden();
    await expect(box).toBeFocused();
    await generate.click();
    await expect(script).toBeVisible();
    await main(page).getByRole('button', { name: 'Select none' }).click();
    await expect(script).toBeHidden();
  });

  test('a comparison that ends after leaving keeps the new address', async ({ page, conn }) => {
    const release = await hold(page, 'diff.compare');
    await go(page, url(conn));
    await compareButton(page).click();
    await expect(main(page).getByText('Reading both schemas…').first()).toBeVisible();
    await go(page, routes.db(conn, db.name));
    await expect(main(page).getByRole('link', { name: 't_a' })).toBeVisible();
    const late = waitForApi(page, 'diff.compare');
    release();
    await late;
    await page.waitForTimeout(300); // the address would have changed by now
    await expect(page).toHaveURL(new RegExp(`/db/${db.name}$`));
  });

  test('compares only once the choices are loaded', async ({ page, conn }) => {
    const release = await hold(page, 'db.list');
    await page.reload(); // the list may be cached
    await go(page, `#/c/${conn}/db/${db.name}/diff`);
    await expect(main(page).getByRole('heading', { level: 1 })).toBeVisible();
    await expect(compareButton(page)).toBeDisabled();
    release();
    await expect(compareButton(page)).toBeEnabled();
  });

  test('views in the selection are neither emptied nor optimized', async ({ page, conn }) => {
    await go(page, routes.db(conn, db.name));
    await main(page).getByRole('checkbox', { name: 'Select v_a' }).click();
    const bulk = page.getByRole('region', { name: 'Bulk actions' });
    await expect(bulk.getByRole('button', { name: 'Drop' })).toBeVisible();
    await expect(bulk.getByRole('button', { name: 'Empty' })).toHaveCount(0);
    await expect(bulk.getByRole('button', { name: 'Optimize' })).toHaveCount(0);
    await main(page).getByRole('checkbox', { name: 'Select t_a' }).click();
    await bulk.getByRole('button', { name: 'Empty' }).click();
    const emptied = page.waitForRequest((r) => r.url().includes('action=table.empty'));
    await dialog(page).getByRole('button', { name: 'Empty' }).click();
    expect((await emptied).postDataJSON().tables).toEqual(['t_a']);
  });
});

test.describe('PostgreSQL schemas', () => {
  const db = testDatabase(test, {
    preset: 'pgsql',
    setupSql: `CREATE SCHEMA app; CREATE SCHEMA other; CREATE TABLE app.t_a (id int);
      CREATE FUNCTION app.twice(n int) RETURNS int LANGUAGE sql AS 'SELECT 2 * n';
      CREATE FUNCTION app.twice() RETURNS int LANGUAGE sql AS 'SELECT 42'`,
  });

  test('opens the function without arguments among those that share its name', async ({ page }) => {
    const conn = await loginApi(page, 'pgsql');
    await go(page, routes.db(conn, db.name, 'app'));
    const info = page.waitForRequest((r) => r.url().includes('action=routine.info'));
    await main(page).getByRole('link', { name: /twice\(\)/ }).click();
    expect((await info).postDataJSON().signature).toBe('');
    await expect(main(page).getByText('SELECT 42')).toBeVisible();
  });

  test('keeps the target schema in the address', async ({ page }) => {
    const conn = await loginApi(page, 'pgsql');
    await page.goto('about:blank'); // the app reads its connections at the start
    const target = await loginApi(page, 'pgsql', { read_only: true });
    expect(target).not.toBe(conn);
    await go(page, `#/c/${conn}/db/${db.name}@app/diff?sc=${conn}&sdb=${db.name}&ss=other&tc=${target}&tdb=${db.name}&ts=app`);
    await expect(compareButton(page)).toBeEnabled();
    await expect(page).toHaveURL(/[?&]ts=app/);
  });

  test('compares the chosen schema, also when schemas load slowly', async ({ page }) => {
    const conn = await loginApi(page, 'pgsql');
    await go(page, `#/c/${conn}/db/${db.name}@app/diff?sdb=${db.name}&ss=other`);
    await expect(compareButton(page)).toBeEnabled();
    const release = await hold(page, 'db.schemas', (p) => p.db === DEMO_DB);
    const source = main(page).getByRole('combobox', { name: 'Database' }).first();
    await source.selectOption(DEMO_DB);
    await expect(compareButton(page)).toBeDisabled();
    await source.selectOption(db.name); // its schemas are known already
    await expect(compareButton(page)).toBeEnabled();
    const late = waitForApi(page, 'db.schemas');
    release();
    await late;
    await page.waitForTimeout(200);
    await expect(main(page).getByRole('combobox', { name: 'Schema' }).first().locator('option')).toHaveText(['public', 'app', 'other']);
  });
});
