// Database insights: size breakdown bars and index health findings for seeded problems.
import { test, expect, testDatabase, routes, go, loginApi, DEMO_DB } from './fixtures.mjs';

const db = testDatabase(test, {
  setupSql: `
    CREATE TABLE orders (id INT PRIMARY KEY, customer INT NOT NULL, placed DATE NOT NULL,
      INDEX ix_customer (customer), INDEX ix_customer_dup (customer), INDEX ix_customer_placed (customer, placed));
    CREATE TABLE loose (val INT NOT NULL);
    INSERT INTO orders VALUES (1, 1, '2026-01-01'), (2, 2, '2026-01-02');
    INSERT INTO loose VALUES (1), (2);`,
});

test.describe('insights', () => {
  test.beforeEach(async ({ page, conn }) => {
    await go(page, routes.insights(conn, db.name));
    await expect(page.getByRole('heading', { level: 1 })).toContainText('Insights');
  });

  test('size breakdown lists every table with a bar', async ({ page }) => {
    const sizes = page.getByRole('region', { name: 'Size breakdown' });
    for (const table of ['orders', 'loose']) {
      await expect(sizes.getByRole('link', { name: table, exact: true })).toBeVisible();
      await expect(sizes.getByRole('img', { name: new RegExp(`^${table}: data .*% of the database$`) })).toBeVisible();
    }
    await expect(sizes.getByRole('img', { name: /^All tables \(2\): .*100% of the database$/ })).toBeVisible();
  });

  test('index health reports the seeded duplicate, redundant index and missing primary key', async ({ page }) => {
    const healthRegion = page.getByRole('region', { name: 'Index health' });
    // a check with findings is a collapsible <details>, an empty one a <section>: find it by its heading
    const finding = (name) => healthRegion.locator('section, details').filter({ has: page.getByRole('heading', { name, level: 3 }) });
    const dup = finding(/^Duplicate indexes/);
    await expect(dup.getByRole('heading', { level: 3 })).toHaveText(/Duplicate indexes\s*1/);
    await expect(dup).toContainText('ix_customer_dup on orders');
    await expect(dup.getByRole('button', { name: 'Copy DROP statement for ix_customer_dup' })).toBeVisible();
    const redundant = finding(/^Redundant indexes/);
    await expect(redundant.getByRole('heading', { level: 3 })).toHaveText(/Redundant indexes\s*1/);
    await expect(redundant).toContainText('ix_customer on orders');
    await expect(redundant).toContainText('ix_customer_placed');
    const noPk = finding(/^Tables without primary key/);
    await expect(noPk.getByRole('heading', { level: 3 })).toHaveText(/Tables without primary key\s*1/);
    await expect(noPk).toContainText('loose');
    await expect(finding(/^Foreign keys without index/).getByRole('heading', { level: 3 })).toHaveText(/Foreign keys without index\s*0/);
  });
});

test('the default schema has one growth history, with or without its name in the address', async ({ page }) => {
  const conn = await loginApi(page, 'pgsql');
  const keys = () => page.evaluate(() => Object.keys(localStorage).filter((k) => k.startsWith('ldb.insights.growth.')));
  await go(page, routes.insights(conn, DEMO_DB));
  await expect.poll(keys).toHaveLength(1);
  const [key] = await keys();
  expect(key).toMatch(/@public$/);
  // as LDB 0.2.0 stored it
  await page.evaluate((k) => {
    const day = { v: 1, names: ['former'], days: [{ d: '2020-01-01', r: [1], b: [1] }] };
    localStorage.clear();
    localStorage.setItem(k.replace(/@public$/, ''), JSON.stringify(day));
  }, key);
  await page.reload();
  await expect.poll(keys).toEqual([key]);
  await go(page, routes.insights(conn, DEMO_DB, 'public'));
  await expect(page.getByRole('region', { name: 'Size breakdown' })).toBeVisible();
  expect(await keys()).toEqual([key]);
});

test('monitor: after a pause the rates start anew @desktop-only', async ({ page, conn }) => {
  let ts = Date.now();
  let queries = 1000;
  await page.addInitScript(() => localStorage.setItem('ldb.monitor.interval', '2'));
  await page.route('**/api.php?action=server.metrics*', (route) => route.fulfill({
    json: { ok: true, data: { driver: 'mysql', ts, uptime: 1000, counters: { queries, slow_queries: 0 }, gauges: { connections: 3 }, long: [] } },
  }));
  await go(page, `#/c/${conn}/server/monitor`);
  const value = page.locator('main figure').first().locator('figcaption span');
  const live = page.getByRole('button', { name: 'Pause' });
  await expect(live).toBeVisible();
  await expect(value).toHaveText('—');
  ts += 2000; queries += 20;
  await expect(value).toHaveText('10');
  ts += 60000; queries += 60000; // 1000 per second in between
  await expect(value).toHaveText('—');
  ts += 2000; queries += 40;
  await expect(value).toHaveText('20');
});
