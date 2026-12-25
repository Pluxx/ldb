// Export a table as CSV (download) and import a small CSV file into a table.
import { fileURLToPath } from 'node:url';
import { readFile } from 'node:fs/promises';
import { test, expect, testDatabase, routes, go, dialog, expectToast, LdbApi } from './fixtures.mjs';

const CSV = fileURLToPath(new URL('./data/people.csv', import.meta.url));
const file = (name, text) => ({ name, mimeType: 'text/plain', buffer: Buffer.from(text) });
async function query(sql) {
  const api = await LdbApi.open('mariadb');
  try { return (await api.sql(sql, db.name))[0].rows; } finally { await api.close(); }
}
const db = testDatabase(test, {
  setupSql: `
    CREATE TABLE people (id INT PRIMARY KEY, city VARCHAR(40) NOT NULL, age INT NULL);
    INSERT INTO people VALUES (1, 'Berlin', 40), (2, 'Zürich', NULL);`,
});

test.describe('import / export', () => {
  test.describe.configure({ mode: 'serial' }); // the export checks the rows before the import adds more

  test('exports a table as CSV', async ({ page, conn }) => {
    await page.clock.setFixedTime(new Date('2020-02-03T04:05:06Z')); // the file name has the time of the browser
    await go(page, routes.export(conn, { db: db.name, tables: 'people' }));
    await expect(page.getByRole('checkbox', { name: /^people/ })).toBeChecked();
    await page.getByRole('radio', { name: /^CSV/ }).check();
    const downloading = page.waitForEvent('download');
    await page.getByRole('button', { name: 'Export', exact: true }).click();
    const download = await downloading;
    expect(download.suggestedFilename()).toBe(`${db.name}_people_20200203_040506.csv`);
    const text = (await readFile(await download.path(), 'utf8')).replace(/^\uFEFF/, '');
    const lines = text.trim().split(/\r?\n/);
    expect(lines[0]).toMatch(/^"?id"?,"?city"?,"?age"?$/);
    expect(lines).toHaveLength(3);
    expect(text).toContain('Zürich');
  });

  test('imports a CSV file into an existing table', async ({ page, conn }) => {
    await go(page, routes.import(conn, { db: db.name }));
    await expect(page.getByRole('combobox', { name: 'Database' })).toHaveValue(db.name);
    await page.locator('input[type=file]').setInputFiles(CSV);
    await expect(page.getByRole('radio', { name: 'CSV' })).toBeChecked();
    await page.getByRole('combobox', { name: 'Target table' }).selectOption('people');
    await expect(page.getByRole('region', { name: 'Preview and column mapping' })).toContainText('Lisbon');
    await page.getByRole('checkbox', { name: 'Empty fields become NULL' }).check(); // Oslo has no age
    await page.getByRole('button', { name: 'Import', exact: true }).click();
    await expectToast(page, /Import finished: /, 'success');

    expect(await query('SELECT id, city, age FROM people ORDER BY id')).toEqual([[1, 'Berlin', 40], [2, 'Zürich', null], [101, 'Lisbon', 31], [102, 'Oslo', null], [103, 'Kyoto', 45]]);
  });

  test('refuses to export a query that writes', async ({ page, conn }) => {
    await go(page, routes.export(conn, { db: db.name, query: 'DELETE FROM people WHERE id = 1 RETURNING *' }));
    await page.getByRole('button', { name: 'Export', exact: true }).click();
    await expectToast(page, 'Only queries that read data can be exported', 'error');
    expect(await query('SELECT COUNT(*) FROM people WHERE id = 1')).toEqual([[1]]);
  });

  test('a CSV file replaces all rows or none', async ({ page, conn }) => {
    await go(page, routes.import(conn, { db: db.name, table: 'people' }));
    await page.locator('input[type=file]').setInputFiles(file('people.csv', 'id,city,age\n7,Rome,1\n7,Twice,2\n'));
    await page.getByRole('checkbox', { name: 'Empty the table first' }).check();
    const replace = async (rows) => {
      await page.getByRole('button', { name: 'Import', exact: true }).click();
      await expect(dialog(page)).toContainText(`Rows to delete from people (${db.name}): ${rows}`);
      await dialog(page).getByRole('button', { name: 'Replace rows' }).click();
    };
    await replace(5);
    await expect(page.locator('main')).toContainText('Nothing was imported; people still has its old rows.');
    await expect(page.getByRole('heading', { name: 'Result' })).toBeInViewport();
    expect(await query('SELECT COUNT(*) FROM people')).toEqual([[5]]);

    await page.locator('input[type=file]').setInputFiles(file('people.csv', 'id,city,age\n7,Rome,1\n'));
    await expect(page.getByRole('checkbox', { name: 'Empty the table first' })).not.toBeChecked(); // chosen per file
    await page.getByRole('checkbox', { name: 'Empty the table first' }).check();
    await replace(5);
    await expectToast(page, /Import finished: /, 'success');
    expect(await query('SELECT id, city FROM people')).toEqual([[7, 'Rome']]);
  });

  test('an SQL import goes on with the corrected file', async ({ page, conn }) => {
    await go(page, routes.import(conn, { db: db.name }));
    const input = page.locator('input[type=file]');
    await input.setInputFiles(file('dump.sql', 'CREATE TABLE once (a INT);\nINSERT INTO onze VALUES (1);\nINSERT INTO once VALUES (2);'));
    await page.getByRole('button', { name: 'Import', exact: true }).click();
    await expect(page.locator('main')).toContainText('The import stopped because statement 2 failed.');
    await page.getByRole('button', { name: 'Retry the failed statement' }).click();
    const skip = page.getByRole('spinbutton', { name: 'Skip statements' });
    await expect(skip).toHaveValue('1');
    await input.setInputFiles(file('dump.sql', 'CREATE TABLE once (a INT);\nINSERT INTO once VALUES (1);\nINSERT INTO once VALUES (2);'));
    await expect(skip).toHaveValue('1');
    await page.getByRole('button', { name: 'Import', exact: true }).click();
    await expectToast(page, /2 statements executed/, 'success');
    expect(await query('SELECT a FROM once')).toEqual([[1], [2]]);
  });
});
