// Following data and saving steps: rows that refer to a row, one value for several rows, saved filters, copy as
// UPDATE / WHERE, column comments, variables and join conditions in the SQL editor, note in the tab title, F1.
import { test, expect, LdbApi, DEMO, testDatabase, routes, go, openTable, waitForGrid, cell, gridRows, dialog, clipboardText, waitForApi } from './fixtures.mjs';

const menuItem = (page, name) => page.getByRole('menu').getByRole('menuitem', { name });
const cellMenu = (page, row, column) => cell(page, row, column).click({ button: 'right' });
const editor = (page) => page.getByRole('textbox', { name: 'SQL editor' });

for (const preset of ['mariadb', 'mysql', 'pgsql', 'sqlite']) {
  test(`foreign keys reach the browser: ${preset} @desktop-only`, async () => {
    const api = await LdbApi.open(preset);
    try {
      const { db, schema } = DEMO[preset];
      const { relations } = await api.call('sql.completions', { db, schema });
      expect(relations).toContainEqual({ table: 'orders', columns: ['customer_id'], ref_table: 'customers', ref_columns: ['id'] });
      const { referenced_by: refs } = await api.call('table.browse', { db, schema, table: 'customers', per_page: 1 });
      expect(refs).toContainEqual(expect.objectContaining({ table: 'orders', columns: ['customer_id'], ref_columns: ['id'] }));
    } finally { await api.close(); }
  });
}

test.describe('workflow @desktop-only', () => {
  const db = testDatabase(test, {
    setupSql: `CREATE TABLE people (id INT PRIMARY KEY, name VARCHAR(40) COMMENT 'Full name', status VARCHAR(10) NULL, age INT, next_age INT AS (age + 1), seen DATETIME(3) DEFAULT '2024-01-01 10:00:00.123');
      CREATE TABLE pets (id INT PRIMARY KEY, owner_id INT, FOREIGN KEY (owner_id) REFERENCES people (id));
      INSERT INTO people (id, name, status, age) VALUES (1, 'Ann', 'new', 30), (2, 'Bob', 'old', 40), (3, 'Cy', NULL, 50);
      INSERT INTO pets VALUES (10, 1), (11, 2), (12, 2);`,
  });

  test('goes to the rows that refer to a row', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'people');
    await cellMenu(page, 1, 'name');
    const loaded = waitForApi(page, 'table.browse');
    await menuItem(page, 'pets.owner_id').click();
    await loaded;
    await waitForGrid(page);
    await expect(gridRows(page)).toHaveCount(2);
  });

  test('sets one value in the selected rows, staged and at once', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'people');
    const setAll = async (value, button) => {
      await cell(page, 0, 'status').click();
      await page.keyboard.press('Control+a');
      await cellMenu(page, 0, 'status');
      await menuItem(page, 'Set status in the selected rows').click();
      await expect(dialog(page).getByRole('textbox')).not.toHaveValue('');
      await dialog(page).getByRole('textbox').fill(value);
      await dialog(page).getByRole('button', { name: button }).click();
    };
    await setAll('done', 'Add to pending changes');
    await expect(page.getByRole('region', { name: /pending/i })).toContainText('3 edited');
    await page.keyboard.press('Control+s');
    await dialog(page).getByRole('button', { name: 'Apply changes' }).click();
    await expect(cell(page, 2, 'status')).toHaveText('done');
    await waitForGrid(page);

    await page.getByRole('button', { name: 'Edit settings' }).click();
    await page.getByRole('menuitemradio', { name: 'Save edits immediately' }).or(page.getByRole('menuitemcheckbox', { name: 'Save edits immediately' })).click();
    await waitForGrid(page);
    const saved = waitForApi(page, 'table.applyChanges');
    await setAll("it's", 'Save');
    expect((await (await saved).json()).ok).toBe(true);
    await expect(cell(page, 1, 'status')).toHaveText("it's");
  });

  test('an unchanged start value is copied exactly', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'people');
    await cell(page, 0, 'seen').click();
    await page.keyboard.press('Control+a');
    await cellMenu(page, 0, 'seen');
    await menuItem(page, 'Set seen in the selected rows').click();
    await dialog(page).getByRole('button', { name: 'Add to pending changes' }).click();
    await expect(dialog(page)).toHaveCount(0);
    await expect(cell(page, 1, 'seen')).toHaveText('2024-01-01 10:00:00.123');
    await expect(page.getByRole('region', { name: /pending/i })).toBeHidden();
  });

  test('saves a filter for the table, applies and deletes it', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'people', 'browse', { where: JSON.stringify([{ column: 'age', op: '>', value: '35' }]) });
    await expect(gridRows(page)).toHaveCount(2);
    const saved = page.getByRole('button', { name: 'Saved filters' });
    await saved.click();
    await menuItem(page, 'Save filter').click();
    await dialog(page).getByRole('textbox').fill('Older');
    await page.keyboard.press('Enter');
    await expect(dialog(page)).toHaveCount(0);

    await page.reload();
    await openTable(page, conn, db.name, null, 'people', 'browse', { page: 1 });
    await expect(gridRows(page)).toHaveCount(3);
    await page.getByRole('button', { name: 'Filter', exact: true }).click();
    await saved.click();
    await page.getByRole('menu').getByText('Older').click();
    await expect(gridRows(page)).toHaveCount(2);
    await saved.click();
    await menuItem(page, 'Delete: Older').click();
    await saved.click();
    await expect(page.getByRole('menu').getByText('Older')).toHaveCount(0);
  });

  test('copies rows as UPDATE and WHERE; the header shows the column comment', async ({ page, conn, browserName }) => {
    test.skip(browserName === 'webkit', 'WebKit does not let a test read the clipboard');
    await openTable(page, conn, db.name, null, 'people');
    await cell(page, 1, 'name').click();
    await page.keyboard.press('Space');
    const copyAs = async (name) => {
      await page.getByRole('toolbar').first().getByRole('button', { name: 'Export', exact: true }).click();
      await menuItem(page, name).click();
    };
    await copyAs('Copy as SQL WHERE');
    await expect.poll(() => clipboardText(page)).toBe('WHERE `id` = 2');
    await copyAs('Copy as SQL UPDATE');
    await expect.poll(() => clipboardText(page)).toMatch(/^UPDATE `people` SET `name` = 'Bob', .*`age` = 40, `seen` = '[^']*' WHERE `id` = 2;$/);
    await expect(page.locator('th[data-col="name"] button')).toHaveAttribute('title', /Full name/);
  });

  test('asks for the values of variables and suggests join conditions', async ({ page, conn }) => {
    await go(page, routes.sql(conn, { db: db.name }));
    await editor(page).fill("SELECT name, ':x' FROM people WHERE name = :who LIMIT :n");
    await page.keyboard.press('Control+Enter');
    await expect(dialog(page)).toBeVisible();
    await dialog(page).getByRole('textbox', { name: ':who' }).fill("x' OR '1'='1");
    await dialog(page).getByRole('textbox', { name: ':n' }).fill('5; DROP');
    await page.keyboard.press('Enter');
    await expect(dialog(page).getByRole('alert').filter({ hasText: 'Enter a number' })).toBeVisible();
    await dialog(page).getByRole('textbox', { name: ':n' }).fill('5');
    const request = page.waitForRequest((r) => r.url().includes('sql.execute'));
    await page.keyboard.press('Enter');
    expect((await request).postDataJSON().sql).toBe("SELECT name, ':x' FROM people WHERE name = 'x'' OR ''1''=''1' LIMIT 5");
    await expect(page.getByText('0 rows').first()).toBeVisible();

    await editor(page).fill('SELECT * FROM people p JOIN pets t ON');
    await page.keyboard.type(' ');
    await expect(page.getByRole('option', { name: 't.owner_id = p.id' })).toBeVisible();
    await page.keyboard.press('Tab');
    await expect(editor(page)).toHaveValue('SELECT * FROM people p JOIN pets t ON t.owner_id = p.id');
  });

  test('a query that ends in a background tab is noted in its title', async ({ page, conn }) => {
    await go(page, routes.sql(conn, { db: db.name }));
    await editor(page).fill('SELECT * FROM people');
    const title = await page.title();
    const setHidden = (hidden) => page.evaluate((v) => {
      Object.defineProperty(document, 'hidden', { configurable: true, get: () => v });
      document.dispatchEvent(new Event('visibilitychange'));
    }, hidden);
    await setHidden(true);
    await page.keyboard.press('Control+Enter');
    await expect(page).toHaveTitle(`✓ 3 rows · ${title}`);
    await setHidden(false);
    await expect(page).toHaveTitle(title);
  });

  test('F1 lists the keyboard shortcuts', async ({ page, conn }) => {
    await go(page, routes.db(conn, db.name));
    await page.keyboard.press('F1');
    await expect(page.getByRole('dialog', { name: 'Keyboard shortcuts' })).toContainText('Command palette');
    await page.keyboard.press('Escape');
    await expect(dialog(page)).toHaveCount(0);
  });
});
