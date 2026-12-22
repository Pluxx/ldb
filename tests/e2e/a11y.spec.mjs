// Accessibility and design rules on every screen, in the light and the dark theme: axe-core reports no
// WCAG 2.0-2.2 A/AA violation of any impact, no corner is rounded, and nothing scrolls sideways
// (also at 320 px, WCAG 1.4.10). Runs in the desktop project, and tagged screens in the RTL project.
import AxeBuilder from '@axe-core/playwright';
import { test, expect, routes, go, openTable, cell, dialog, waitForGrid, DEMO_DB } from './fixtures.mjs';

const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];

async function axeViolations(page) {
  const { violations } = await new AxeBuilder({ page }).options({ runOnly: { type: 'tag', values: TAGS }, rules: { 'label-content-name-mismatch': { enabled: true } } }).analyze();
  return violations.map((v) => `${v.id} (${v.impact}): ${v.help}\n    ${v.nodes.slice(0, 5).map((n) => n.target.join(' ')).join('\n    ')}`);
}

/** Visible elements (and pseudo-elements) with a rounded corner. */
const roundedElements = (page) => page.evaluate(() => {
  const corners = ['TopLeft', 'TopRight', 'BottomLeft', 'BottomRight'];
  const rounded = (cs) => corners.some((c) => !/^0(px|%)?( 0(px|%)?)?$/.test(cs[`border${c}Radius`]));
  const out = new Set();
  for (const el of document.querySelectorAll('body *')) {
    if (!el.getClientRects().length) continue;
    const round = rounded(getComputedStyle(el))
      || ['::before', '::after'].some((p) => { const cs = getComputedStyle(el, p); return cs.content !== 'none' && rounded(cs); })
      || (el.tagName === 'rect' && parseFloat(getComputedStyle(el).rx) > 0);
    if (round) out.add(`${el.tagName.toLowerCase()}.${el.getAttribute('class') || ''}`);
  }
  return [...out];
});

async function expectAccessible(page, label) {
  await page.emulateMedia({ reducedMotion: 'reduce' }); // colours are measured, not mid-transition values
  await page.waitForTimeout(300); // scroll boxes become tab stops shortly after rendering (ui/scrollfocus.js)
  for (const theme of ['light', 'dark']) {
    await page.evaluate((x) => document.documentElement.setAttribute('data-theme', x), theme);
    expect.soft(await axeViolations(page), `${label}, ${theme}: axe violations`).toEqual([]);
  }
  expect.soft(await roundedElements(page), `${label}: rounded corners`).toEqual([]);
  const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  expect.soft(await overflow(), `${label}: horizontal overflow`).toBeLessThanOrEqual(1);
}

const table = (name, tab) => (c) => routes.table(c, DEMO_DB, null, name, tab);
const db = (path) => (c) => `/c/${c}/db/${DEMO_DB}${path}`;
const server = (tab) => (c) => `/c/${c}/server/${tab}`;
const heading = (p) => p.locator('main').getByRole('heading').first();
const firstRow = (p) => p.locator('main table tbody tr').filter({ visible: true }).first();
const group = (p) => p.locator('main details').first();
const form = (p) => p.locator('main form, main .input').filter({ visible: true }).first();

/** [name, route, element that shows the screen is ready, tag] */
const SCREENS = [
  ['server overview', (c) => routes.server(c), firstRow, '@rtl'],
  ['server variables', server('variables'), group],
  ['server status', server('status'), group],
  ['server processes', server('processes'), firstRow],
  ['server users', server('users'), firstRow],
  ['server collations', server('collations'), firstRow],
  ['server monitor', server('monitor'), (p) => p.locator('main figure').first(), '@rtl'],
  ['two-factor sign-in', (c) => `/c/${c}/security`, heading],
  ['import', (c) => `/c/${c}/import`, heading, '@rtl'],
  ['export', (c) => `/c/${c}/export?db=${DEMO_DB}`, (p) => p.locator('main').getByRole('radio').first(), '@rtl'],
  ['database', db(''), firstRow, '@rtl'],
  ['diagram', db('/erd'), (p) => p.locator('.erd-t').first(), '@rtl'],
  ['database search', db('/search'), form],
  ['create table', db('/create'), form, '@rtl'],
  ['database settings', db('/settings'), heading],
  ['compare', db('/diff'), heading],
  ['insights', (c) => routes.insights(c, DEMO_DB), (p) => p.locator('#ins-health'), '@rtl'],
  ['routine editor', db('/routine?new=procedure'), form],
  ['trigger editor', db('/trigger?new=1'), form],
  ['event editor', db('/event?new=1'), form],
  ['browse', table('customers', 'browse'), (p) => p.getByTestId('datagrid').locator('tbody tr[data-r]').first(), '@rtl'],
  ['structure', table('orders', 'structure'), firstRow, '@rtl'],
  ['table SQL', table('orders', 'sql'), (p) => p.locator('main textarea').first()],
  ['table search', table('orders', 'search'), (p) => p.locator('main select, main .input').filter({ visible: true }).first()],
  ['insert', table('orders', 'insert'), (p) => p.getByRole('dialog')],
  ['DDL', table('orders', 'ddl'), (p) => p.locator('main pre').first()],
  ['statistics', table('orders', 'stats'), (p) => p.locator('main [role=meter]').first(), '@rtl'],
  ['operations', table('orders', 'ops'), heading],
  ['SQL editor', (c) => routes.sql(c, { db: DEMO_DB }), (p) => p.locator('main textarea').first(), '@rtl'],
];

test.describe('accessible and square', () => {
  test('login page', { tag: '@rtl' }, async ({ page }) => {
    await page.goto('/#/login');
    await expect(page.locator('form button[type=submit]')).toBeVisible();
    await expectAccessible(page, 'login');
  });

  for (const [name, route, ready, tag] of SCREENS) {
    test(name, { tag: tag || [] }, async ({ page, conn }) => {
      await go(page, route(conn));
      await expect(ready(page)).toBeVisible();
      await expectAccessible(page, name);
    });
  }

  test('no sideways scrolling at 320 px', async ({ page, conn }) => {
    await page.setViewportSize({ width: 320, height: 640 });
    for (const [name, route, ready] of SCREENS) {
      await page.keyboard.press('Escape'); // the insert dialog of the screen before
      await go(page, route(conn));
      await expect(ready(page)).toBeVisible();
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
      expect.soft(overflow, name).toBeLessThanOrEqual(1);
    }
  });
});

test.describe('accessible and square: dialogs, menus and states', () => {
  test('grid: context menu, record view, pending changes', { tag: '@desktop-only' }, async ({ page, conn }) => {
    await go(page, routes.table(conn, DEMO_DB, null, 'customers', 'browse'));
    await waitForGrid(page);
    const cell = (r, c) => page.locator(`tr[data-r="${r}"] td[data-c="${c}"]`);
    await cell(0, 1).click({ button: 'right' });
    await expect(page.getByRole('menu')).toBeVisible();
    await expectAccessible(page, 'context menu');
    await page.keyboard.press('Escape');
    await page.getByRole('button', { name: 'Record view' }).click();
    await expect(page.getByRole('dialog')).toBeVisible();
    await expectAccessible(page, 'record view');
    await page.keyboard.press('Escape');
    await cell(1, 1).dblclick();
    await page.keyboard.type('x');
    await page.keyboard.press('Enter');
    await page.locator('tr[data-r="3"] input[data-check]').click();
    await page.locator('tr[data-r="4"] input[data-check]').click();
    await cell(3, 0).focus();
    await page.keyboard.press('Delete');
    await expect(page.locator('tr.dg-row-deleted').first()).toBeVisible();
    await expectAccessible(page, 'pending changes');
  });

  test('variables, value for several rows and shortcut overview', async ({ page, conn }) => {
    await go(page, routes.sql(conn, { db: DEMO_DB }));
    await page.getByRole('textbox', { name: 'SQL editor' }).fill('SELECT :a, :b LIMIT :n');
    await page.keyboard.press('Control+Enter');
    await dialog(page).getByRole('button', { name: 'Run' }).click();
    await expect(dialog(page).getByRole('alert')).toBeVisible(); // :n is empty
    if (process.env.SHOT) await page.screenshot({ path: `${process.env.SHOT}/params.png` });
    await expectAccessible(page, 'values for variables');
    await page.keyboard.press('Escape');

    await openTable(page, conn, DEMO_DB, null, 'orders');
    await cell(page, 0, 'status').click();
    await page.keyboard.press('Control+a');
    await cell(page, 0, 'status').click({ button: 'right' });
    if (process.env.SHOT) await page.screenshot({ path: `${process.env.SHOT}/menu.png` });
    await expectAccessible(page, 'cell menu');
    await page.getByRole('menuitem', { name: 'Set status in the selected rows' }).click();
    await expectAccessible(page, 'value for several rows');
    await page.keyboard.press('Escape');

    await page.keyboard.press('F1');
    await expect(dialog(page)).toBeVisible();
    if (process.env.SHOT) await page.screenshot({ path: `${process.env.SHOT}/keys.png` });
    await expectAccessible(page, 'shortcut overview');
  });

  test('command palette and confirmation dialog', { tag: '@rtl' }, async ({ page, conn }) => {
    await go(page, db('')(conn));
    await expect(firstRow(page)).toBeVisible();
    await page.keyboard.press('Control+k');
    await expect(page.getByRole('dialog')).toBeVisible();
    await page.keyboard.type('or');
    await expect(page.getByRole('option').first()).toBeVisible();
    await expectAccessible(page, 'command palette');
    await page.keyboard.press('Escape');
    await page.locator('main tbody input[type=checkbox]').first().click();
    await page.locator('main [role=region] .btn-danger').click();
    await expect(page.getByRole('dialog')).toBeVisible();
    await expectAccessible(page, 'confirmation');
  });

  test('SQL results, errors and history', async ({ page, conn }) => {
    await go(page, routes.sql(conn, { db: DEMO_DB }));
    await page.locator('main textarea').first().fill('SELECT * FROM orders LIMIT 20; SELECT nope FROM orders');
    await page.getByRole('toolbar', { name: 'Query actions' }).getByRole('button', { name: /^Run/ }).click();
    await expect(page.locator('main').getByRole('alert')).toBeVisible();
    await expectAccessible(page, 'SQL error');
    await page.getByRole('button', { name: 'History', exact: true }).click();
    await expectAccessible(page, 'SQL history');
  });

  test('user privileges and new user', async ({ page, conn }) => {
    await go(page, server('users')(conn));
    await page.getByRole('button', { name: 'New user' }).click();
    await expect(page.getByRole('dialog')).toBeVisible();
    await expectAccessible(page, 'new user');
    await page.keyboard.press('Escape');
    await page.locator('main').getByText('root', { exact: true }).first().click();
    await page.getByRole('tab', { name: /^Global/ }).click();
    await expectAccessible(page, 'privileges');
  });
});

test('the bar with pending changes never hides the focus (WCAG 2.4.11)', { tag: '@desktop-only' }, async ({ page, conn }) => {
  await page.setViewportSize({ width: 1280, height: 700 });
  await go(page, table('orders', 'structure')(conn));
  await page.getByRole('button', { name: 'Add column' }).click();
  const bar = page.locator('main .sticky.bottom-0');
  await expect(bar).toBeVisible();
  const last = page.getByRole('link', { name: 'New trigger' });
  for (let i = 0; i < 40 && !(await last.evaluate((el) => el === document.activeElement)); i++) {
    await page.keyboard.press('Tab');
    const hidden = await bar.evaluate((el) => {
      const focus = document.activeElement;
      return !el.contains(focus) && focus.getBoundingClientRect().bottom > el.getBoundingClientRect().top ? focus.outerHTML.slice(0, 120) : '';
    });
    expect(hidden).toBe('');
  }
  await expect(last).toBeFocused();
});

test.describe('dragging has a click alternative (WCAG 2.5.7)', { tag: '@desktop-only' }, () => {
  test('column width: click fits the content, Shift+arrow resizes', async ({ page, conn }) => {
    await go(page, routes.table(conn, DEMO_DB, null, 'customers', 'browse'));
    await waitForGrid(page);
    const head = page.locator('th[data-col="email"]');
    const width = async () => (await head.boundingBox()).width;
    const before = await width();
    await head.getByRole('button').focus();
    await page.keyboard.press('Shift+ArrowRight');
    expect(await width()).toBeCloseTo(before + 16, 0);
    await head.locator('.dg-resize').click();
    const fitted = await width();
    expect(fitted).not.toBeCloseTo(before + 16, 0);
    const cut = await page.locator('td[data-col="email"]').evaluateAll((tds) => tds.filter((x) => x.scrollWidth > x.clientWidth + 1).length);
    expect(cut, 'values cut off').toBe(0);
    // the same from the menu of the header
    await head.getByRole('button').focus();
    await page.keyboard.press('Shift+ArrowRight');
    await head.click({ button: 'right' });
    await page.getByRole('menuitem', { name: 'Fit width to content' }).click();
    expect(await width()).toBeCloseTo(fitted, 0);
  });

  test('sidebar width and SQL split: a click steps through sizes', async ({ page, conn }) => {
    await go(page, routes.sql(conn, { db: DEMO_DB }));
    for (const name of ['Resize sidebar', 'Resize editor and results']) {
      const handle = page.getByRole('separator', { name });
      const before = await handle.getAttribute('aria-valuenow');
      await handle.click();
      await expect(handle, name).not.toHaveAttribute('aria-valuenow', before);
    }
  });

  test('diagram: "Move table" places it with a click', async ({ page, conn }) => {
    await go(page, db('/erd')(conn));
    const card = page.locator('.erd-t[data-name="audit_log"]');
    await expect(card).toBeVisible();
    const title = card.getByRole('button', { name: 'Table audit_log' });
    await title.focus(); // highlights its relations; the other tables step back but stay readable
    await expect(page.locator('svg.erd')).toHaveClass(/is-dim/);
    expect(await page.locator('.erd-t[data-name="customers"]').evaluate((el) => getComputedStyle(el).opacity)).toBe('1');
    await page.keyboard.press('Enter');
    await page.getByRole('menuitem', { name: /^Move table/ }).click();
    const canvas = await page.locator('svg.erd').boundingBox();
    const target = { x: canvas.width - 160, y: 40 };
    await page.locator('svg.erd').click({ position: target });
    const box = await card.boundingBox();
    expect(Math.abs(box.x - canvas.x - target.x)).toBeLessThan(4);
    expect(Math.abs(box.y - canvas.y - target.y)).toBeLessThan(4);
    await expect(title).toBeFocused();
  });
});
