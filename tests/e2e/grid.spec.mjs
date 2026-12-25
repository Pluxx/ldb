// Browse grid, row form and filters where answers arrive late or a state was kept for too long.
import { test, expect, testDatabase, routes, go, openTable, waitForApi, waitForGrid, cell, gridRows, dialog, pageApi } from './fixtures.mjs';

const db = testDatabase(test, {
  setupSql: `
    CREATE TABLE people (id INT PRIMARY KEY, name VARCHAR(20) NOT NULL);
    INSERT INTO people SELECT seq, CONCAT('person ', seq) FROM seq_1_to_300;
    CREATE TABLE notes (id INT PRIMARY KEY, person INT NULL, body VARCHAR(20), CONSTRAINT p FOREIGN KEY (person) REFERENCES people (id));
    INSERT INTO notes VALUES (1, 1, 'a'), (2, 2, 'b');
    CREATE TABLE no_key (name VARCHAR(20));`,
});
const pendingBar = (page) => page.getByRole('region', { name: 'Pending row changes' });

/** Hold the answers of an API action until the returned function is called. */
async function hold(page, action) {
  let release;
  const held = new Promise((resolve) => { release = resolve; });
  await page.route(new RegExp(`action=${action.replace('.', '\\.')}$`), async (route) => { await held; await route.continue(); });
  return release;
}

async function edit(page, row, column, value) {
  await cell(page, row, column).dblclick();
  await cell(page, row, column).getByRole('textbox').fill(value);
  await page.keyboard.press('Enter');
}

test.describe('grid @desktop-only', () => {
  test('a review started twice asks once and contains what was edited meanwhile', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'notes');
    await edit(page, 0, 'body', 'first');
    const release = await hold(page, 'table.applyChanges');
    await page.keyboard.press('Control+s');
    await page.keyboard.press('Control+s');
    await edit(page, 1, 'body', 'second');
    release();
    await expect(dialog(page)).toContainText('second');
    await expect(page.locator('dialog[open]')).toHaveCount(1);
    await dialog(page).getByRole('button', { name: 'Apply changes' }).click();
    await expect(page.locator('dialog[open]')).toHaveCount(0);
    await expect(pendingBar(page)).toBeHidden();
    expect((await pageApi(page, 'table.browse', { conn, db: db.name, table: 'notes' })).rows.map((r) => r[2])).toEqual(['first', 'second']);
  });

  test('a staged row can be deleted from a table without a key', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'no_key');
    const toolbar = page.getByRole('toolbar', { name: 'Table actions' });
    await toolbar.getByRole('button', { name: 'Insert' }).click();
    await dialog(page).getByRole('textbox', { name: 'name' }).fill('oops');
    await dialog(page).getByRole('button', { name: 'Add to pending' }).click();
    await expect(pendingBar(page)).toBeVisible();
    await toolbar.getByRole('button', { name: 'Delete' }).click();
    await expect(pendingBar(page)).toBeHidden();
  });

  test('editing a row from its menu does not select it behind the scenes', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'notes');
    await cell(page, 0, 'body').click({ button: 'right' });
    await page.getByRole('menuitem', { name: 'Edit row…' }).click();
    await dialog(page).getByRole('button', { name: 'Cancel' }).click();
    await page.getByRole('button', { name: 'Export', exact: true }).last().click();
    await expect(page.getByRole('menu')).toContainText('Current page');
  });

  test('row form: a chosen suggestion stays chosen, a cleared number becomes NULL', async ({ page, conn }) => {
    await page.clock.install();
    await openTable(page, conn, db.name, null, 'notes');
    const openForm = async () => {
      await cell(page, 1, 'body').click({ button: 'right' });
      await page.getByRole('menuitem', { name: 'Edit row…' }).click();
    };
    const person = dialog(page).getByRole('combobox', { name: 'person' });
    const save = () => dialog(page).getByRole('button', { name: 'Add to pending' }).click();
    await openForm();
    await person.fill('person 30');
    const option = dialog(page).getByRole('option').first();
    await expect(option).toContainText('person 30');
    await option.click();
    await expect(person).toHaveValue('30');
    const searched = [];
    page.on('request', (r) => { if (r.url().includes('action=table.fkValues')) searched.push(r); });
    await page.clock.runFor(1000);
    await save();
    await expect(cell(page, 1, 'person')).toContainText('30');
    expect(searched).toEqual([]);
    await openForm();
    await person.fill('');
    await save();
    await expect(cell(page, 1, 'person')).toContainText('NULL');
    await openForm();
    await dialog(page).getByRole('checkbox', { name: 'Set person to NULL' }).uncheck();
    await person.fill('nobody');
    await expect(dialog(page).getByText('No matching values')).toBeVisible();
    await person.press('ArrowUp');
    await person.press('Enter'); // no suggestion to take
  });

  test('filter: another operator keeps the text and the focus, an unapplied draft is not used', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'people', 'browse', { where: JSON.stringify([{ column: 'id', op: 'BETWEEN', value: ['1', '60'] }]) });
    await expect(page.getByText('1–50 of 60')).toBeVisible();
    await page.getByRole('textbox', { name: 'To' }).fill('55');
    const next = waitForApi(page, 'table.browse');
    await page.getByRole('button', { name: 'Next page' }).click();
    expect((await next).request().postDataJSON().filters[0].value).toEqual(['1', '60']);
    const operator = page.getByRole('combobox', { name: 'Operator' });
    await operator.selectOption('LIKE');
    await expect(operator).toBeFocused();
    const applied = waitForApi(page, 'table.browse');
    await page.getByRole('button', { name: 'Apply', exact: true }).click();
    expect((await applied).request().postDataJSON().filters[0].value).toBe('1, 55');
  });

  test('fewer rows than scrolled to: they are shown from the first', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'people', 'browse', { per_page: 250 });
    await page.locator('.dg-scroll').evaluate((el) => { el.scrollTop = 6000; });
    await expect(cell(page, 200, 'id')).toBeVisible();
    await page.getByRole('searchbox', { name: 'Search all columns' }).fill('person 1');
    await expect(cell(page, 0, 'name')).toBeInViewport();
    await expect(cell(page, 0, 'name')).toHaveText('person 1');
  });

  test('a page that was left neither loads nor opens its form', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'notes');
    const browsed = [];
    page.on('request', (r) => { if (r.url().includes('action=table.browse')) browsed.push(r.postDataJSON().table); });
    await page.getByRole('searchbox', { name: 'Search all columns' }).fill('a');
    await openTable(page, conn, db.name, null, 'people');
    const release = await hold(page, 'table.info');
    await go(page, routes.table(conn, db.name, null, 'no_key', 'insert'));
    await expect(page).toHaveURL(/insert$/);
    await go(page, routes.db(conn, db.name));
    await expect(page.getByRole('main').getByRole('heading', { level: 1 })).toHaveText(db.name);
    const answered = waitForApi(page, 'table.info');
    release();
    await answered;
    await page.evaluate(() => new Promise((resolve) => { setTimeout(resolve); }));
    await expect(page.locator('dialog[open]')).toHaveCount(0);
    expect(browsed).toEqual(['people']);
  });
});
