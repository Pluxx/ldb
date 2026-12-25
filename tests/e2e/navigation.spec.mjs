// Navigation: command palette (Ctrl+K), jump to a table, pin / unpin, the sidebar's pinned section,
// sidebar tree and breadcrumbs. Uses the demo database read-only (pins live in localStorage).
import { test, expect, routes, go, waitForApi, expectToast, isMobile, loginApi, testDatabase, DEMO_DB } from './fixtures.mjs';

const palette = (page) => page.getByRole('dialog', { name: 'Command palette' });

async function openPalette(page) {
  if (isMobile(page)) await page.getByRole('button', { name: 'Search or jump to…' }).click();
  else await page.keyboard.press('Control+k');
  await expect(palette(page)).toBeVisible();
  return palette(page).getByRole('combobox', { name: 'Command palette' });
}

async function openSidebar(page) {
  if (!isMobile(page)) return page.getByRole('complementary', { name: 'Sidebar' });
  const toggle = page.getByRole('button', { name: 'Toggle sidebar' });
  if ((await toggle.getAttribute('aria-expanded')) !== 'true') await toggle.click();
  return page.getByRole('complementary', { name: 'Sidebar' });
}

test.describe('navigation', () => {
  test('command palette jumps to a table', async ({ page, conn }) => {
    await go(page, routes.db(conn, DEMO_DB));
    const input = await openPalette(page);
    await input.fill('products');
    await expect(palette(page).getByRole('option', { name: /^products/ }).first()).toHaveAttribute('aria-selected', 'true');
    await input.press('Enter');
    await expect(palette(page)).toBeHidden();
    await expect(page).toHaveURL(new RegExp(`/db/${DEMO_DB}/t/products/browse$`));
    await expect(page.getByRole('main').getByRole('heading', { level: 1 })).toHaveText('products');
  });

  test('the Back button closes an untouched dialog together with its page', async ({ page, conn }) => {
    await go(page, routes.db(conn, DEMO_DB));
    await go(page, routes.table(conn, DEMO_DB, null, 'products', 'insert'));
    await expect(page.getByRole('dialog')).toBeVisible();
    await page.goBack();
    await expect(page.getByRole('dialog')).toBeHidden();
    await expect(page).toHaveURL(new RegExp(`/db/${DEMO_DB}$`));
  });

  test('Ctrl+K loads the palette on first use, closes it again and gives the focus back', async ({ page, conn }) => {
    test.skip(isMobile(page), 'keyboard shortcut');
    const loaded = [];
    page.on('request', (r) => { if (/chunks\/palette-/.test(r.url())) loaded.push(r.url()); });
    await go(page, routes.db(conn, DEMO_DB));
    expect(loaded).toEqual([]);
    const search = page.getByRole('main').getByRole('searchbox', { name: 'Filter tables' }); // not the one of the page before
    await search.focus();
    await page.keyboard.press('Control+k');
    await expect(palette(page).getByRole('option').first()).toBeVisible();
    expect(loaded.length).toBeGreaterThan(0);
    await page.keyboard.press('Control+k');
    await expect(palette(page)).toBeHidden();
    await expect(search).toBeFocused();
  });

  test('pins and unpins a table from the palette; the sidebar shows the pinned section', async ({ page, conn }) => {
    await go(page, routes.db(conn, DEMO_DB));
    let input = await openPalette(page);
    await input.fill('customers');
    await input.press('Shift+Enter');
    await expectToast(page, 'Pinned customers', 'success');
    await page.keyboard.press('Escape');
    await expect(palette(page)).toBeHidden();

    let sidebar = await openSidebar(page);
    const pinned = sidebar.getByRole('treeitem', { name: /^Pinned/ });
    await expect(pinned).toHaveAccessibleName('Pinned 1');
    await expect(sidebar.getByRole('group').first().getByRole('treeitem', { name: 'customers' })).toBeVisible();

    // The palette lists it under "Pinned" when opened empty
    if (isMobile(page)) { // close the drawer
      await sidebar.getByRole('button', { name: 'Close' }).click();
      await expect(page.getByRole('button', { name: 'Toggle sidebar' })).toHaveAttribute('aria-expanded', 'false');
    }
    input = await openPalette(page);
    await expect(palette(page)).toContainText('Pinned');
    await input.fill('customers');
    await input.press('Shift+Enter');
    await expectToast(page, 'Unpinned customers', 'success');
    await page.keyboard.press('Escape');

    sidebar = await openSidebar(page);
    await expect(sidebar.getByRole('treeitem', { name: /^Pinned/ })).toHaveCount(0);
  });

  test('sidebar tree opens a table', async ({ page, conn }) => {
    await go(page, routes.db(conn, DEMO_DB));
    const sidebar = await openSidebar(page);
    await sidebar.getByRole('treeitem', { name: 'order_items' }).click();
    await expect(page).toHaveURL(new RegExp(`/db/${DEMO_DB}/t/order_items/browse$`));
  });

  test('system databases have no drop button', async ({ page, conn }) => {
    await go(page, routes.server(conn));
    const row = (name) => page.locator(`main tr[data-db="${name}"]`);
    await expect(row(DEMO_DB).getByRole('button', { name: `Drop database ${DEMO_DB}` })).toBeVisible();
    await expect(row('mysql')).toBeVisible();
    await expect(row('mysql').getByRole('button')).toHaveCount(0);
  });

  test('breadcrumbs lead back to the database', { tag: '@desktop-only' }, async ({ page, conn }) => {
    await go(page, routes.table(conn, DEMO_DB, null, 'orders', 'structure'));
    const crumbs = page.getByRole('navigation', { name: 'Breadcrumbs' });
    await expect(crumbs.getByRole('link', { name: 'orders' })).toHaveAttribute('aria-current', 'page');
    await crumbs.getByRole('link', { name: DEMO_DB }).click();
    await expect(page).toHaveURL(new RegExp(`/db/${DEMO_DB}$`));
    await expect(crumbs.getByRole('link', { name: DEMO_DB })).toHaveAttribute('aria-current', 'page');
  });

  test('a pinned view gets the menu of a view @desktop-only', async ({ page, conn }) => {
    await go(page, routes.db(conn, DEMO_DB));
    const views = page.locator('#sidebar').getByRole('treeitem', { name: 'v_order_summary' });
    await views.click({ button: 'right' });
    await page.getByRole('menuitem', { name: 'Pin', exact: true }).click();
    await expect(views).toHaveCount(2);
    await views.first().click({ button: 'right' });
    await expect(page.getByRole('menuitem', { name: 'Drop view' })).toBeVisible();
    await expect(page.getByRole('menuitem', { name: 'Empty' })).toHaveCount(0);
  });

  test('switching the server removes the rows of the other one at once @desktop-only', async ({ page, conn }) => {
    await page.goto('about:blank'); // a loaded page does not know the second login
    const other = await loginApi(page, 'mysql');
    await go(page, routes.db(conn, DEMO_DB));
    await page.reload(); // nothing of the other server is cached
    const row = page.locator('#sidebar').getByRole('treeitem', { name: 'order_items' });
    await expect(row).toBeVisible();
    let answer;
    const held = new Promise((resolve) => { answer = resolve; });
    await page.route(/action=server\.overview/, async (route) => { await held; await route.continue(); });
    await go(page, routes.server(other));
    await expect(row).toHaveCount(0);
    answer();
    await expect(page.locator('#sidebar').getByRole('treeitem', { name: DEMO_DB })).toBeVisible();
  });

  test('refreshing the sidebar keeps the expanded tables @desktop-only', async ({ page, conn }) => {
    await go(page, routes.db(conn, DEMO_DB));
    const sidebar = page.locator('#sidebar');
    const leaves = sidebar.locator('.tree-leaf');
    await expect(leaves.first()).toBeVisible();
    const before = await leaves.count();
    const answered = Promise.all([waitForApi(page, 'db.list'), waitForApi(page, 'db.objects')]);
    await sidebar.getByRole('button', { name: /refresh/i }).click();
    expect(await leaves.count()).toBe(before); // no placeholder while reloading
    await answered;
    await expect(leaves).toHaveCount(before);
    await expect(sidebar.locator('.skeleton')).toHaveCount(0);
  });

  test('the sidebar closes to a rail, stays closed after a reload and finds from there @desktop-only', async ({ page, conn }) => {
    await go(page, routes.db(conn, DEMO_DB));
    const sidebar = page.locator('#sidebar');
    const width = async () => (await sidebar.boundingBox()).width;
    const toggle = sidebar.getByRole('button', { name: 'Toggle sidebar' });
    await toggle.click();
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await expect.poll(width).toBeLessThan(60);
    await expect(sidebar.getByRole('treeitem').first()).toBeHidden(); // neither focusable nor read out
    await page.reload();
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    expect(await width()).toBeLessThan(60);
    await sidebar.getByRole('button', { name: 'Filter databases and tables' }).click();
    await expect(sidebar.getByRole('searchbox')).toBeFocused();
    await expect.poll(width).toBeGreaterThan(200);
  });

  test('animations can be switched off for good', async ({ page, conn }) => {
    await go(page, routes.db(conn, DEMO_DB));
    const motion = () => page.evaluate(() => document.documentElement.dataset.motion);
    const before = await motion();
    const other = before === 'on' ? 'off' : 'on';
    await page.getByRole('button', { name: 'Theme' }).click();
    await page.getByRole('menuitemcheckbox', { name: 'Animations' }).click();
    expect(await motion()).toBe(other);
    await page.reload();
    expect(await motion()).toBe(other);
  });
});

test.describe('PostgreSQL sidebar @desktop-only', () => {
  test.use({ preset: 'pgsql' });
  const db = testDatabase(test, {
    preset: 'pgsql',
    setupSql: "CREATE FUNCTION f(integer) RETURNS integer LANGUAGE sql AS 'SELECT 11'; CREATE FUNCTION f() RETURNS integer LANGUAGE sql AS 'SELECT 22';",
  });

  test('the overload without parameters is opened, marked and dropped, not another one', async ({ page, conn }) => {
    await go(page, routes.db(conn, db.name, 'public'));
    const sidebar = page.locator('#sidebar');
    const row = sidebar.getByRole('treeitem', { name: 'f()', exact: true });
    await expect(row).toBeVisible();
    await expect(sidebar.locator('[aria-current="page"]')).toHaveText(/public/); // not its database as well
    await row.click();
    await expect(row).toHaveAttribute('aria-current', 'page');
    await expect(page.getByRole('main')).toContainText('SELECT 22');
    await row.click({ button: 'right' });
    await page.getByRole('menuitem', { name: 'Drop' }).click();
    await page.getByRole('dialog').getByRole('textbox').fill('f');
    await page.getByRole('dialog').getByRole('button', { name: 'Drop' }).click();
    await expect(page).toHaveURL(new RegExp(`/db/${db.name}@public$`));
    await expect(sidebar.getByRole('treeitem', { name: 'f', exact: true })).toBeVisible();
    await sidebar.getByRole('treeitem', { name: 'f', exact: true }).click();
    await expect(page.getByRole('main')).toContainText('SELECT 11');
  });
});
