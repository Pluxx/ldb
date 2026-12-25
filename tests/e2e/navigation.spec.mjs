// Navigation: command palette (Ctrl+K), jump to a table, pin / unpin, the sidebar's pinned section,
// sidebar tree and breadcrumbs. Uses the demo database read-only (pins live in localStorage).
import { test, expect, routes, go, waitForApi, expectToast, isMobile, DEMO_DB } from './fixtures.mjs';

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

  test('the Back button closes a dialog together with its page', async ({ page, conn }) => {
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
