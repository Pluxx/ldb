// i18n / RTL smoke: language switch, right-to-left layout, key screens without horizontal overflow,
// long German labels. The "rtl" project runs the @rtl tests with an Arabic browser locale.
import { test, expect, routes, go, waitForGrid, horizontalOverflow, DEMO_DB } from './fixtures.mjs';

/** Key screens with a locale-independent "ready" check. */
const SCREENS = [
  ['server', (c) => routes.server(c), (p) => p.locator('main table tbody tr').first()],
  ['database', (c) => routes.db(c, DEMO_DB), (p) => p.locator('main table tbody tr').first()],
  ['browse', (c) => routes.table(c, DEMO_DB, null, 'customers', 'browse'), (p) => p.getByTestId('datagrid').locator('tbody tr[data-r]').first()],
  ['statistics', (c) => routes.table(c, DEMO_DB, null, 'orders', 'stats'), (p) => p.locator('main [role=meter]').first()],
  ['sql editor', (c) => routes.sql(c, { db: DEMO_DB }), (p) => p.locator('main textarea').first()],
  ['insights', (c) => routes.insights(c, DEMO_DB), (p) => p.locator('#ins-health')],
];

async function expectNoOverflow(page, label) {
  const o = await horizontalOverflow(page);
  expect(o.offenders, `${label}: elements outside the viewport`).toEqual([]);
  expect(o.scrollWidth, `${label}: page scrolls horizontally`).toBeLessThanOrEqual(o.width);
}

test.describe('i18n', () => {
  test('key screens render without horizontal overflow', { tag: '@rtl' }, async ({ page, conn }) => {
    const rtl = test.info().project.name === 'rtl'; // Arabic browser locale
    await expect(page.locator('html')).toHaveAttribute('lang', rtl ? 'ar' : 'en');
    await expect(page.locator('html')).toHaveAttribute('dir', rtl ? 'rtl' : 'ltr');
    for (const [name, route, ready] of SCREENS) {
      await go(page, route(conn));
      await expect(ready(page), name).toBeVisible();
      if (name === 'browse') await waitForGrid(page);
      await expect(page.locator('main h1').first()).toBeVisible();
      await expectNoOverflow(page, name);
    }
  });

  test('switching to Arabic flips the layout to right-to-left', async ({ page, conn }) => {
    await go(page, routes.table(conn, DEMO_DB, null, 'customers', 'browse'));
    await waitForGrid(page);
    await page.getByRole('banner').getByRole('button', { name: 'Language' }).click();
    await page.getByRole('menuitemradio', { name: 'العربية' }).click();
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await expect(page.locator('html')).toHaveAttribute('lang', 'ar');
    await expect(page.getByRole('tablist').first().getByRole('tab', { name: 'استعراض' })).toBeVisible();
    await waitForGrid(page);
    // Data cells keep their own direction
    await expect(page.getByTestId('datagrid').locator('tbody td[data-col="name"]').first()).toHaveAttribute('dir', 'auto');
    await expectNoOverflow(page, 'browse (ar)');
    // the choice is remembered
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
  });

  test('long German labels fit the browse toolbar', async ({ page, conn }) => {
    await page.evaluate(() => localStorage.setItem('ldb.locale', 'de'));
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('lang', 'de');
    await go(page, routes.table(conn, DEMO_DB, null, 'orders', 'browse'));
    await waitForGrid(page);
    const toolbar = page.getByRole('toolbar', { name: 'Tabellenaktionen' });
    await expect(toolbar).toBeVisible();
    const fit = await toolbar.evaluate((el) => ({ scroll: el.scrollWidth, client: el.clientWidth }));
    expect(fit.scroll).toBeLessThanOrEqual(fit.client);
    await expectNoOverflow(page, 'browse (de)');
  });
});
