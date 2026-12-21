// Accessibility smoke: axe-core on core screens; fails on serious or critical WCAG 2.1 A/AA violations.
import AxeBuilder from '@axe-core/playwright';
import { test, expect, routes, go, waitForGrid, DEMO_DB } from './fixtures.mjs';

async function expectNoSeriousViolations(page, label) {
  const result = await new AxeBuilder({ page })
    .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
    .analyze();
  const serious = result.violations
    .filter((v) => v.impact === 'serious' || v.impact === 'critical')
    .map((v) => `${v.id} (${v.impact}): ${v.help}\n    ${v.nodes.slice(0, 5).map((n) => n.target.join(' ')).join('\n    ')}`);
  expect(serious, `${label}: axe violations`).toEqual([]);
}

test.describe('accessibility (axe)', () => {
  test('login page', { tag: '@rtl' }, async ({ page }) => {
    await page.goto('/#/login');
    await expect(page.locator('form button[type=submit]')).toBeVisible();
    await expectNoSeriousViolations(page, 'login');
  });

  const screens = [
    ['server overview', (c) => routes.server(c), (p) => p.locator('main table tbody tr').first()],
    ['browse', (c) => routes.table(c, DEMO_DB, null, 'customers', 'browse'), (p) => p.getByTestId('datagrid').locator('tbody tr[data-r]').first()],
    ['sql editor', (c) => routes.sql(c, { db: DEMO_DB }), (p) => p.locator('main textarea').first()],
    ['statistics', (c) => routes.table(c, DEMO_DB, null, 'orders', 'stats'), (p) => p.locator('main [role=meter]').first()],
    ['insights', (c) => routes.insights(c, DEMO_DB), (p) => p.locator('#ins-health')],
  ];
  for (const [name, route, ready] of screens) {
    test(name, { tag: '@rtl' }, async ({ page, conn }) => {
      await go(page, route(conn));
      await expect(ready(page)).toBeVisible();
      if (name === 'browse') await waitForGrid(page);
      await expectNoSeriousViolations(page, name);
    });
  }
});
