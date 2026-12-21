// Export a table as CSV (download) and import a small CSV file into a table.
import { fileURLToPath } from 'node:url';
import { readFile } from 'node:fs/promises';
import { test, expect, testDatabase, routes, go, expectToast, LdbApi } from './fixtures.mjs';

const CSV = fileURLToPath(new URL('./data/people.csv', import.meta.url));
const db = testDatabase(test, {
  setupSql: `
    CREATE TABLE people (id INT PRIMARY KEY, city VARCHAR(40) NOT NULL, age INT NULL);
    INSERT INTO people VALUES (1, 'Berlin', 40), (2, 'Zürich', NULL);`,
});

test.describe('import / export', () => {
  test.describe.configure({ mode: 'serial' }); // the export checks the rows before the import adds more

  test('exports a table as CSV', async ({ page, conn }) => {
    await go(page, routes.export(conn, { db: db.name, tables: 'people' }));
    await expect(page.getByRole('checkbox', { name: /^people/ })).toBeChecked();
    await page.getByRole('radio', { name: /^CSV/ }).check();
    const downloading = page.waitForEvent('download');
    await page.getByRole('button', { name: 'Export', exact: true }).click();
    const download = await downloading;
    expect(download.suggestedFilename()).toMatch(/\.csv$/);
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

    const api = await LdbApi.open('mariadb');
    try {
      const [res] = await api.sql('SELECT id, city, age FROM people ORDER BY id', db.name);
      expect(res.rows).toEqual([[1, 'Berlin', 40], [2, 'Zürich', null], [101, 'Lisbon', 31], [102, 'Oslo', null], [103, 'Kyoto', 45]]);
    } finally { await api.close(); }
  });
});
