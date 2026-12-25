// Table structure: create a table with the table editor, add a column, drop the table.
import { test, expect, testDatabase, routes, go, dialog, expectToast, isMobile, LdbApi } from './fixtures.mjs';

const db = testDatabase(test);
const other = testDatabase(test);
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
      await expect(dlg.getByRole('checkbox', { name: 'Primary key' })).toBeVisible();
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
    let answer;
    const held = new Promise((resolve) => { answer = resolve; });
    await page.route(/action=table\.alter/, async (route) => { await held; await route.continue(); });
    await review.getByRole('button', { name: 'Execute' }).click();
    await page.keyboard.press('Escape'); // does not stop it: the result counts
    await expect(page.locator('dialog[open]')).toHaveCount(0);
    answer();
    await expect(columns.getByRole('button', { name: 'Edit column price' })).toBeVisible();
    await expect(page.getByRole('heading', { name: /^Columns/ })).toBeFocused(); // the pending bar with the focus is gone
    expect(await columnsOf(TABLE)).toEqual(['id', 'title', 'price']);
  });

  test('tells what a failed change left applied and keeps the rest', async ({ page, conn }) => {
    const api = await LdbApi.open('mariadb');
    try {
      await api.sql('CREATE TABLE part (id INT PRIMARY KEY, v INT, CONSTRAINT part_fk FOREIGN KEY (v) REFERENCES part (id)); INSERT INTO part VALUES (1, NULL), (2, NULL);', db.name);
    } finally { await api.close(); }
    await go(page, routes.table(conn, db.name, null, 'part', 'structure'));
    await page.getByRole('button', { name: 'Drop foreign key part_fk' }).click();
    await page.getByRole('button', { name: 'Edit column v' }).click();
    await dialog(page).getByRole('checkbox', { name: 'Allow NULL' }).uncheck(); // fails: the rows are NULL
    await dialog(page).getByRole('button', { name: 'Save' }).click();
    await page.getByRole('button', { name: 'Review & apply' }).click();
    const review = dialog(page);
    await review.getByRole('button', { name: 'Execute' }).click();
    await expect(review).toContainText('Applied before the error: 1 of 2 statements.');
    await expect(review.getByRole('button', { name: 'Execute' })).toBeHidden();
    await review.getByRole('button', { name: 'Cancel' }).click();
    await expect(page.getByText('1 pending change')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Drop foreign key part_fk' })).toHaveCount(0);
  });

  test('staged keys and positions follow renamed columns', async ({ page, conn }) => {
    const api = await LdbApi.open('mariadb');
    try { await api.sql('CREATE TABLE follow (id INT PRIMARY KEY, a INT, b INT)', db.name); } finally { await api.close(); }
    await go(page, routes.table(conn, db.name, null, 'follow', 'structure'));
    const indexes = page.getByRole('region', { name: /^Indexes/ });
    const columns = page.getByRole('region', { name: /^Columns/ });
    for (const column of ['a', 'b']) {
      await indexes.getByRole('button', { name: 'Add index' }).click();
      await dialog(page).getByRole('combobox', { name: 'Add column' }).selectOption(column);
      await dialog(page).getByRole('button', { name: 'Add index' }).click();
      await expect(dialog(page)).toBeHidden();
    }
    await columns.getByRole('button', { name: 'Edit column a' }).click();
    await dialog(page).getByRole('textbox', { name: 'Name', exact: true }).fill('a2');
    await dialog(page).getByRole('button', { name: 'Save' }).click();
    await expect(indexes.getByRole('cell', { name: 'a2', exact: true })).toBeVisible();
    await columns.getByRole('button', { name: 'More actions for b' }).click();
    await page.getByRole('menuitem', { name: 'Drop column' }).click();
    await expectToast(page, 'Removed with the column: idx_b');
    await columns.getByRole('button', { name: 'Edit column id' }).click();
    const position = dialog(page).getByRole('combobox', { name: 'Position' });
    await expect(position.getByRole('option')).toHaveText(['Keep position', 'First', 'After a2']);
    await position.selectOption('After a2');
    await dialog(page).getByRole('button', { name: 'Save' }).click();
    await page.getByRole('button', { name: 'Review & apply' }).click();
    await dialog(page).getByRole('button', { name: 'Execute' }).click();
    await expect(dialog(page)).toBeHidden();
    expect(await columnsOf('follow')).toEqual(['a2', 'id']);
  });

  test('keys of a new table follow its columns; the referenced columns belong to the chosen table', async ({ page, conn }) => {
    const api = await LdbApi.open('mariadb');
    try {
      await api.sql('CREATE TABLE ref_one (one_id INT UNSIGNED PRIMARY KEY); CREATE TABLE ref_two (two_id INT UNSIGNED PRIMARY KEY)', db.name);
    } finally { await api.close(); }
    await go(page, routes.createTable(conn, db.name));
    await page.getByRole('textbox', { name: 'Table name' }).fill('keyed');
    await page.getByRole('button', { name: 'Add foreign key' }).click();
    const dlg = dialog(page);
    await dlg.getByRole('combobox', { name: 'Add column' }).selectOption('id');
    await dlg.getByRole('combobox', { name: 'Referenced table' }).selectOption('ref_one');
    const mapped = dlg.getByRole('combobox', { name: 'Referenced column for id' });
    await expect(mapped).toHaveValue('one_id');
    let release;
    const held = new Promise((r) => { release = r; });
    await page.route(/action=table\.info/, async (route) => { await held; await route.continue(); });
    await dlg.getByRole('combobox', { name: 'Referenced table' }).selectOption('ref_two');
    await expect(dlg.getByRole('button', { name: 'Add foreign key' })).toBeDisabled();
    release();
    await expect(mapped).toHaveValue('two_id');
    await dlg.getByRole('button', { name: 'Add foreign key' }).click();
    await expect(dlg).toBeHidden();
    if (isMobile(page)) {
      await page.getByRole('button', { name: /^id/ }).click();
      await dlg.getByRole('textbox', { name: 'Name', exact: true }).fill('key');
      await dlg.getByRole('button', { name: 'Save' }).click();
    } else await page.getByRole('textbox', { name: 'Name of column 1' }).fill('key');
    await expect(page.locator('main')).toContainText('FOREIGN KEY (`key`) REFERENCES `ref_two` (`two_id`)');
  });

  test('links to tables of other databases', async ({ page, conn }) => {
    const api = await LdbApi.open('mariadb');
    await api.sql('CREATE TABLE near (id INT PRIMARY KEY)', db.name);
    await api.sql(`CREATE TABLE far (id INT PRIMARY KEY, FOREIGN KEY (id) REFERENCES \`${db.name}\`.near (id))`, other.name);
    await go(page, routes.table(conn, db.name, null, 'near', 'structure'));
    await page.getByRole('link', { name: 'far', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`/db/${other.name}/t/far/structure$`));
    await page.getByRole('link', { name: `${db.name}.near` }).click();
    await expect(page).toHaveURL(new RegExp(`/db/${db.name}/t/near/structure$`));
    try { await api.sql('DROP TABLE far', other.name); } finally { await api.close(); } // the databases could not be dropped otherwise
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
      expect(res.rows.flat()).not.toContain(TABLE);
    } finally { await api.close(); }
  });

  test('copies a table after naming what is left out, and moves the copy', async ({ page, conn }) => {
    const api = await LdbApi.open('mariadb');
    try {
      await api.sql('CREATE TABLE watched (id INT PRIMARY KEY)', db.name);
      await api.sql('CREATE TRIGGER watcher BEFORE INSERT ON watched FOR EACH ROW SET NEW.id = NEW.id', db.name);
      await api.sql('INSERT INTO watched VALUES (1)', db.name);
    } finally { await api.close(); }

    await go(page, routes.table(conn, db.name, null, 'watched', 'ops'));
    await page.getByRole('region', { name: 'Copy table' }).getByRole('button', { name: 'Copy' }).click();
    await expect(dialog(page)).toContainText('Not copied: trigger watcher');
    await dialog(page).getByRole('button', { name: 'Copy' }).click();
    await expectToast(page, 'Table copied to watched_copy', 'success');

    await go(page, routes.table(conn, db.name, null, 'watched_copy', 'ops'));
    const move = page.getByRole('region', { name: 'Move table' });
    await move.getByRole('combobox').selectOption(other.name);
    await move.getByRole('button', { name: 'Move' }).click();
    await dialog(page).getByRole('button', { name: 'Move' }).click();
    await expectToast(page, `Table watched_copy moved to ${other.name}`, 'success');
    await expect(page).toHaveURL(new RegExp(`${other.name}.*/t/watched_copy/structure$`));
  });
});
