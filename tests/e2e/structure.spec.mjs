// Table structure: create a table with the table editor, add a column, drop the table.
import { test, expect, testDatabase, routes, go, dialog, expectToast, isMobile, LdbApi } from './fixtures.mjs';

const db = testDatabase(test);
const TABLE = 'gadgets';

async function columnsOf(table) {
  const api = await LdbApi.open('mariadb');
  try {
    const [res] = await api.sql(`SHOW COLUMNS FROM \`${table}\``, db.name);
    return res.rows.map((r) => r[0]);
  } finally { await api.close(); }
}

test.describe('structure', () => {
  test.describe.configure({ mode: 'serial' }); // each step builds on the previous one
  test('creates a table with the table editor', async ({ page, conn }) => {
    await go(page, routes.createTable(conn, db.name));
    await page.getByRole('textbox', { name: 'Table name' }).fill(TABLE);
    await page.getByRole('button', { name: 'Add column' }).click();
    if (isMobile(page)) {
      // phones edit each column in a dialog
      const dlg = dialog(page);
      await dlg.getByRole('textbox', { name: 'Name', exact: true }).fill('title');
      await dlg.getByRole('button', { name: 'Add column' }).click();
      await expect(dlg).toBeHidden();
    } else {
      await page.getByRole('textbox', { name: 'Name of column 2' }).fill('title');
    }
    await expect(page.getByRole('region', { name: 'SQL preview' }).or(page.locator('main'))).toContainText('CREATE TABLE');
    await page.getByRole('button', { name: 'Create table' }).click();
    await expectToast(page, `Table ${TABLE} created`, 'success');
    await expect(page).toHaveURL(new RegExp(`/t/${TABLE}/structure$`));
    expect(await columnsOf(TABLE)).toEqual(['id', 'title']);
  });

  test('adds a column in the structure editor', async ({ page, conn }) => {
    await go(page, routes.table(conn, db.name, null, TABLE, 'structure'));
    const columns = page.getByRole('region', { name: /^Columns/ });
    await expect(columns.getByRole('button', { name: 'Edit column title' })).toBeVisible();
    await columns.getByRole('button', { name: 'Add column' }).click();
    if (isMobile(page)) {
      const dlg = dialog(page);
      await dlg.getByRole('textbox', { name: 'Name', exact: true }).fill('price');
      await dlg.getByRole('combobox', { name: 'Type' }).fill('DECIMAL');
      await dlg.getByRole('combobox', { name: 'Type' }).press('Enter');
      await dlg.getByRole('textbox', { name: 'Precision, scale' }).fill('8,2');
      await dlg.getByRole('button', { name: 'Add column' }).click();
      await expect(dlg).toBeHidden();
    } else {
      const name = columns.getByRole('textbox', { name: /^Name of new column/ }).or(page.getByRole('textbox', { name: /^Name of column/ })).last();
      await name.fill('price');
      const type = page.getByRole('combobox', { name: /^Type of/ }).last();
      await type.fill('DECIMAL');
      await type.press('Enter');
      await page.getByRole('textbox', { name: /^Length of/ }).last().fill('8,2');
    }
    await expect(page.getByText('1 pending change')).toBeVisible();
    await expect(page.getByText('null', { exact: true })).toHaveCount(0); // no stray "null" text in the bar
    await page.getByRole('button', { name: 'Review & apply' }).click();
    const review = dialog(page);
    await expect(review).toContainText('ALTER TABLE');
    await expect(review).toContainText('ADD COLUMN `price` DECIMAL(8,2)');
    await review.getByRole('button', { name: 'Execute' }).click();
    await expect(review).toBeHidden();
    await expect(columns.getByRole('button', { name: 'Edit column price' })).toBeVisible();
    expect(await columnsOf(TABLE)).toEqual(['id', 'title', 'price']);
  });

  test('drops the table after typing its name', async ({ page, conn }) => {
    await go(page, routes.table(conn, db.name, null, TABLE, 'ops'));
    await page.getByRole('region', { name: 'Danger zone' }).getByRole('button', { name: 'Drop table' }).click();
    const confirm = dialog(page);
    const drop = confirm.getByRole('button', { name: 'Drop table' });
    await expect(drop).toBeDisabled();
    await confirm.getByRole('textbox', { name: `Type ${TABLE} to confirm` }).fill(TABLE);
    await drop.click();
    await expect(page).toHaveURL(new RegExp(`/db/${db.name}$`));
    const api = await LdbApi.open('mariadb');
    try {
      const [res] = await api.sql('SHOW TABLES', db.name);
      expect(res.rows).toEqual([]);
    } finally { await api.close(); }
  });
});
