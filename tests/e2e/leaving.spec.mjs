// Leaving a page: Back / Forward, unsaved input, an expired session.
import { test, expect, routes, go, openTable, waitForGrid, cell, dialog, testDatabase, isMobile, DEMO_DB, PRESETS } from './fixtures.mjs';

const db = testDatabase(test, {
  setupSql: "CREATE TABLE notes (id INT AUTO_INCREMENT PRIMARY KEY, body VARCHAR(100)); INSERT INTO notes (body) VALUES ('first')",
});
const heading = (page) => page.getByRole('main').getByRole('heading', { level: 1 });

async function editCell(page, column, value) {
  await cell(page, 0, column).dblclick();
  await cell(page, 0, column).getByRole('textbox').fill(value);
}

test('Back and Forward walk through the browse pages', async ({ page, conn }) => {
  for (const table of ['orders', 'customers', 'products']) await openTable(page, conn, DEMO_DB, null, table);
  for (const [step, table] of [['goBack', 'customers'], ['goBack', 'orders'], ['goForward', 'customers'], ['goForward', 'products']]) {
    await page[step]();
    await expect(heading(page)).toHaveText(table);
  }
});

test('pending rows: Back asks once, also about an open cell editor, and keeps the history', async ({ page, conn }) => {
  test.skip(isMobile(page), 'inline editor');
  for (const table of ['orders', 'customers', 'products']) await openTable(page, conn, DEMO_DB, null, table);
  await page.goBack();
  await expect(heading(page)).toHaveText('customers');
  await waitForGrid(page);
  await editCell(page, 'name', 'not saved');
  await page.goBack();
  await expect(dialog(page)).toContainText('Unsaved row changes');
  await dialog(page).getByRole('button', { name: 'Keep editing' }).click();
  await expect(heading(page)).toHaveText('customers');
  await expect(cell(page, 0, 'name')).toContainText('not saved');
  await page.goForward();
  await dialog(page).getByRole('button', { name: 'Discard' }).click();
  await expect(heading(page)).toHaveText('products');
  await expect(page.locator('dialog[open]')).toHaveCount(0);
  await page.goBack();
  await expect(heading(page)).toHaveText('customers');
});

test('structure changes, a new table and privileges are not lost by a link or logging out', { tag: '@desktop-only' }, async ({ page, conn }) => {
  const staysAndLeaves = async (leave, title) => {
    await leave();
    await expect(dialog(page).getByRole('heading', { name: title })).toBeVisible();
    await dialog(page).getByRole('button', { name: 'Cancel' }).click();
    await leave();
    await dialog(page).getByRole('button', { name: 'Discard' }).click();
    await expect(page.locator('dialog[open]')).toHaveCount(0);
  };
  await openTable(page, conn, DEMO_DB, null, 'products', 'structure');
  await page.getByRole('button', { name: 'Add column' }).click();
  await staysAndLeaves(() => page.getByRole('tab', { name: 'Browse' }).click(), 'Discard pending changes?');
  await waitForGrid(page);

  await go(page, `#/c/${conn}/server/users`);
  await page.getByRole('main').getByRole('button', { name: /^root/ }).first().click();
  await page.getByRole('tab', { name: 'Global' }).click();
  await page.getByRole('tabpanel').getByRole('checkbox').last().click();
  await expect(page.getByRole('region', { name: 'Pending privilege changes' })).toBeVisible();
  await staysAndLeaves(() => page.goBack(), 'Discard pending changes?');
  await expect(heading(page)).toHaveText('products');

  await go(page, routes.createTable(conn, DEMO_DB));
  await expect(page.getByLabel('Table name')).toBeFocused();
  await page.goBack(); // nothing entered: not asked
  await expect(heading(page)).toHaveText('products');
  await page.goForward();
  await page.getByLabel('Table name').fill('not_created');
  await staysAndLeaves(() => page.getByRole('button', { name: 'Log out' }).click(), 'Discard unsaved changes?');
  await expect(page).toHaveURL(/#\/login$/);
});

test('a filled-in row form asks once before Esc, x or Back drop it', { tag: '@desktop-only' }, async ({ page, conn }) => {
  await go(page, routes.db(conn, db.name));
  await go(page, routes.table(conn, db.name, null, 'notes', 'insert'));
  const form = page.getByRole('dialog', { name: 'Insert row into notes' });
  const question = page.getByRole('dialog', { name: 'Discard unsaved changes?' });
  const input = form.getByRole('textbox', { name: 'body' });
  await input.fill('typed');
  for (const leave of [
    () => page.keyboard.press('Escape'),
    () => page.keyboard.press('Escape'), // browsers let a page refuse only the first one
    () => form.getByRole('button', { name: 'Close' }).click(),
    () => page.goBack(),
  ]) {
    await leave();
    await question.getByRole('button', { name: 'Cancel' }).click();
    await expect(question).toBeHidden();
    await expect(input).toHaveValue('typed');
  }
  await input.press('Escape');
  await expect(question).toBeVisible();
  await page.goBack(); // the question already open also answers this
  await expect(page).toHaveURL(/\/notes\/insert$/);
  await expect(page.locator('dialog[open]')).toHaveCount(2);
  await question.getByRole('button', { name: 'Discard' }).click();
  await expect(page.locator('dialog[open]')).toHaveCount(0);
  await expect(page).toHaveURL(new RegExp(`/db/${db.name}$`));

  await page.goForward();
  await input.fill('typed');
  await input.press('Escape');
  await question.getByRole('button', { name: 'Discard' }).click();
  await expect(form).toBeHidden();
  await page.goBack(); // nothing left to ask about
  await expect(page).toHaveURL(new RegExp(`/db/${db.name}$`));
});

test('expired session: staged rows are saved after logging in again', { tag: '@desktop-only' }, async ({ page, conn }) => {
  await openTable(page, conn, db.name, null, 'notes');
  await editCell(page, 'body', 'kept');
  await page.context().clearCookies();
  await page.keyboard.press('Control+s');
  await dialog(page).getByLabel('Password').fill('root');
  await dialog(page).getByRole('button', { name: 'Connect' }).click();
  await expect(page.locator('dialog[open]')).toHaveCount(0);
  await page.keyboard.press('Control+s');
  await dialog(page).getByRole('button', { name: 'Apply changes' }).click();
  await expect(page.locator('dialog[open]')).toHaveCount(0);
  await page.reload(); // the address has the new connection, too
  await expect(cell(page, 0, 'body')).toHaveText('kept');
});

/** Change the answers of auth.login as another server state would. */
const changeLogin = (page, change) => page.route(/action=auth\.login/, async (route) => {
  const response = await route.fetch();
  const body = await response.json();
  change(body.data);
  await route.fulfill({ response, json: body });
});

test('expired session: a second factor that is required now is set up in another tab', { tag: '@desktop-only' }, async ({ page, conn }) => {
  await openTable(page, conn, db.name, null, 'notes');
  await editCell(page, 'body', 'staged');
  await changeLogin(page, (data) => { data.twofa_enroll = true; });
  await page.context().clearCookies();
  await page.keyboard.press('Control+s');
  await dialog(page).getByLabel('Password').fill('root');
  await dialog(page).getByRole('button', { name: 'Connect' }).click();
  const setup = dialog(page).getByRole('link', { name: 'Set up two-factor authentication' });
  await expect(setup).toHaveAttribute('href', /\/security$/);
  await expect(setup).toHaveAttribute('target', '_blank');
  await dialog(page).getByRole('button', { name: 'Close' }).last().click();
  await expect(page.locator('dialog[open]')).toHaveCount(0);
  await expect(cell(page, 0, 'body')).toContainText('staged');
});

test.describe('SQLite', () => {
  test.use({ preset: 'sqlite' });
  test('expired session: another file of the same name is refused', { tag: '@desktop-only' }, async ({ page, conn }) => {
    await openTable(page, conn, 'main', null, 'customers');
    await editCell(page, 'name', 'kept');
    let logins = 0;
    await changeLogin(page, (data) => { if (++logins === 1) data.connections.at(-1).file_id = 'other'; });
    await page.context().clearCookies();
    await page.keyboard.press('Control+s');
    await dialog(page).getByLabel('Database file').fill(PRESETS.sqlite.file);
    await dialog(page).getByLabel('Password').fill(PRESETS.sqlite.password);
    await dialog(page).getByRole('button', { name: 'Connect' }).click();
    await expect(dialog(page).getByRole('alert')).toContainText('another file with the same name');
    await dialog(page).getByRole('button', { name: 'Connect' }).click();
    await expect(page.locator('dialog[open]')).toHaveCount(0);
    await expect(cell(page, 0, 'name')).toContainText('kept');
  });
});

test('expired session: without unsaved input the login page leads back to the page', async ({ page, conn }) => {
  await openTable(page, conn, DEMO_DB, null, 'orders');
  await page.context().clearCookies();
  await page.getByRole('tab', { name: 'Structure' }).click();
  await page.getByLabel('User', { exact: true }).fill('root');
  await page.getByLabel('Password', { exact: true }).fill('root');
  await page.getByRole('button', { name: 'Connect' }).click();
  await expect(page).toHaveURL(new RegExp(`/db/${DEMO_DB}/t/orders/structure$`));
});

test('long pages scroll inside, not the application', async ({ page, conn }) => {
  await page.emulateMedia({ reducedMotion: 'reduce' }); // the opening animation would hide the fault
  await go(page, `#/c/${conn}/server/monitor`);
  const summary = page.locator('main p.sr-only').last(); // of the lowest chart
  await expect.poll(() => summary.evaluate((el) => el.getBoundingClientRect().bottom - window.innerHeight)).toBeGreaterThan(0);
  expect(await page.evaluate(() => document.documentElement.scrollHeight - window.innerHeight)).toBe(0);
});

test('a login in another tab leads to the page that was asked for', async ({ page, conn }) => {
  await go(page, `#/login?next=${encodeURIComponent(routes.table(conn, DEMO_DB, null, 'orders').slice(1))}`);
  await expect(heading(page)).toHaveText('orders');
  await go(page, `#/login?next=${encodeURIComponent(routes.table('old', DEMO_DB, null, 'orders').slice(1))}`);
  await expect(page).toHaveURL(/#\/login\?.*add=1/);
  await expect(page.getByRole('main')).toBeVisible();
});
