// Table statistics tab: health panel, column profile (analyze again) and top values; engines read the demo.
import { test, expect, testDatabase, routes, go, waitForApi, loginApi, DEMO } from './fixtures.mjs';

const cities = ['Berlin', 'Berlin', 'Berlin', 'Berlin', 'Berlin', 'Paris', 'Paris', 'Paris', 'Rome', 'Rome'];
const db = testDatabase(test, {
  setupSql: `
    CREATE TABLE people (id INT PRIMARY KEY AUTO_INCREMENT, city VARCHAR(40) NOT NULL, age INT NULL);
    INSERT INTO people (city, age) VALUES ${cities.map((c, i) => `('${c}', ${i < 2 ? 'NULL' : 20 + i})`).join(', ')};`,
});

const health = (page) => page.getByRole('region', { name: 'Table health' });
const profile = (page) => page.getByRole('region', { name: 'Column profile' });
const profileRow = (page, column) => profile(page).getByRole('row').filter({ has: page.getByRole('button', { name: column, exact: true }) });

test.describe('statistics', () => {
  test('health panel shows rows, sizes and the auto-increment headroom', async ({ page, conn }) => {
    await go(page, routes.table(conn, db.name, null, 'people', 'stats'));
    await expect(health(page)).toContainText(/Rows\s*10\s*exact count/);
    await expect(health(page)).toContainText('Data size');
    await expect(health(page).getByRole('heading', { name: 'Auto-increment headroom' })).toBeVisible();
    await expect(health(page).getByRole('meter', { name: 'Used range of id' })).toBeVisible();
  });

  test('profiles the columns and analyzes again on request', async ({ page, conn }) => {
    await go(page, routes.table(conn, db.name, null, 'people', 'stats'));
    // columns: Column, Type, NULLs, Distinct, Min, Max, Average
    await expect(profileRow(page, 'city').getByRole('cell').nth(3)).toHaveText('3');
    await expect(profileRow(page, 'age').getByRole('cell').nth(2)).toHaveText(/^2\s*20%$/);
    await expect(profile(page)).toContainText('All rows: 10');
    const again = waitForApi(page, 'table.profile');
    await profile(page).getByRole('button', { name: 'Analyze again' }).click();
    expect((await again).ok()).toBe(true);
    await expect(profileRow(page, 'city')).toContainText('Berlin');
  });

  test('expands the most frequent values of a column', async ({ page, conn }) => {
    await go(page, routes.table(conn, db.name, null, 'people', 'stats'));
    const city = profile(page).getByRole('button', { name: 'city', exact: true });
    await city.click();
    await expect(city).toHaveAttribute('aria-expanded', 'true');
    const top = profile(page).getByRole('list').filter({ has: page.getByRole('listitem') }).first();
    await expect(top.getByRole('listitem').first()).toContainText('Berlin');
    await expect(top.getByRole('listitem').first()).toContainText('5 · 50%');
    await expect(top.getByRole('listitem')).toHaveCount(3);
  });

  for (const preset of ['pgsql', 'sqlite']) {
    test(`renders on ${preset} (demo database, read only)`, async ({ page }) => {
      const conn = await loginApi(page, preset);
      await go(page, routes.table(conn, DEMO[preset].db, DEMO[preset].schema, 'orders', 'stats'));
      await expect(health(page)).toContainText('Rows');
      await expect(profileRow(page, 'status')).toBeVisible();
      await expect(profile(page).getByRole('alert')).toHaveCount(0);
    });
  }
});
