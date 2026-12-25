// Whole user flows: first sign-in, create and drop a database, risky questions, form errors, keyboard focus.
import { test, expect, testDatabase, routes, go, openTable, dialog, cell, isMobile, DEMO_DB } from './fixtures.mjs';

const db = testDatabase(test, {
  setupSql: `
    CREATE TABLE notes (id INT AUTO_INCREMENT PRIMARY KEY, state ENUM('new', 'done') NOT NULL DEFAULT 'new',
      made_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, body VARCHAR(50) NOT NULL);
    INSERT INTO notes (body) VALUES ('first'), ('second');`,
});

const editor = (page) => page.getByRole('textbox', { name: 'SQL editor' });
const pendingBar = (page) => page.getByRole('region', { name: 'Pending row changes' });

test('first sign-in: a configured server is chosen and errors are in plain words', async ({ page }) => {
  await page.goto('/#/login');
  const preset = page.getByLabel('Preset');
  await expect(preset).toHaveValue('mariadb');
  await preset.selectOption('');
  await page.getByLabel('Host').fill('nohost.invalid');
  await page.getByRole('textbox', { name: 'User' }).fill('nobody');
  await page.getByRole('button', { name: 'Connect' }).click();
  await expect(page.getByText('The database server does not answer.')).toBeVisible();
});

test('a new database opens; dropping it with Enter asks once and keeps the focus in the list', async ({ page, conn }) => {
  const name = `${db.name}x`;
  const main = page.getByRole('main');
  await go(page, routes.server(conn));
  await main.getByRole('button', { name: 'New database' }).click();
  await dialog(page).getByRole('textbox').first().fill(name);
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(new RegExp(`/db/${name}$`));

  await go(page, routes.server(conn));
  await main.getByRole('button', { name: `Drop database ${name}` }).click();
  await dialog(page).getByRole('textbox').fill(name);
  await page.keyboard.press('Enter');
  await expect(main.getByRole('link', { name, exact: true })).toHaveCount(0);
  await expect(dialog(page)).toHaveCount(0);
  await expect.poll(() => page.evaluate(() => document.activeElement !== document.body)).toBe(true);
});

test('a risky question starts on Cancel', async ({ page, conn }) => {
  await go(page, routes.sql(conn, { db: db.name }));
  await editor(page).fill('DELETE FROM notes');
  await page.keyboard.press('Control+Enter');
  await expect(dialog(page).getByRole('button', { name: 'Cancel' })).toBeFocused();
});

test('new table: a missing column name gets the focus', async ({ page, conn }) => {
  test.skip(isMobile(page), 'columns are edited in a dialog there');
  await go(page, `${routes.db(conn, db.name)}/create`);
  await page.getByLabel('Table name').fill('t_new');
  await page.getByRole('button', { name: 'Add column' }).click();
  await page.getByRole('button', { name: 'Create table' }).click();
  await expect(page.getByRole('textbox', { name: 'Name of column 2' })).toBeFocused();
});

test('insert form shows the defaults of lists and dates', async ({ page, conn }) => {
  await go(page, routes.table(conn, db.name, null, 'notes', 'insert'));
  await expect(dialog(page).getByLabel('state').locator('option').first()).toHaveText('DEFAULT: new');
  await expect(dialog(page).getByText(/datetime · DEFAULT: current_timestamp/i)).toBeVisible();
});

test('applying changes puts the focus back on the grid @desktop-only', async ({ page, conn }) => {
  await openTable(page, conn, db.name, null, 'notes');
  await cell(page, 0, 'body').dblclick();
  await page.keyboard.press('Control+A');
  await page.keyboard.type('changed');
  await page.keyboard.press('Enter');
  await pendingBar(page).getByRole('button', { name: /Review & apply/ }).click();
  await dialog(page).getByRole('button', { name: 'Apply changes' }).click();
  await expect(dialog(page)).toHaveCount(0);
  await expect.poll(() => page.evaluate(() => document.activeElement?.tagName)).toBe('TD');
});

test('what is typed right after Ctrl+K lands in the palette @desktop-only', async ({ page, conn }) => {
  await go(page, routes.sql(conn, { db: DEMO_DB }));
  await page.route(/chunks\/palette-/, async (route) => { await new Promise((r) => { setTimeout(r, 300); }); await route.continue(); });
  await editor(page).focus();
  await page.keyboard.press('Control+k');
  await page.keyboard.type('cust');
  await expect(page.getByRole('combobox', { name: 'Command palette' })).toHaveValue('cust');
  await expect(editor(page)).toHaveValue('');
});

test('a double click on Insert opens one form', async ({ page, conn }) => {
  await openTable(page, conn, db.name, null, 'notes');
  const insert = page.getByRole('main').getByRole('button', { name: 'Insert', exact: true });
  for (const columns of ['loaded', 'cached']) {
    await test.step(`columns ${columns}`, async () => {
      await insert.dblclick();
      await expect(page.locator('dialog[open]')).toHaveCount(1);
      await page.waitForTimeout(300); // a second form would come late
      await expect(page.locator('dialog[open]')).toHaveCount(1);
      await page.keyboard.press('Escape');
      await expect(page.locator('dialog[open]')).toHaveCount(0);
    });
  }
});
