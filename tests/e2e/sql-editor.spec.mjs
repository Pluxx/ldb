// SQL editor: run, several result sets with their own export menus, history with timings,
// error display and the risky-SQL confirmation.
import { readFile } from 'node:fs/promises';
import { test, expect, testDatabase, routes, go, waitForApi, dialog, clipboardText, loginApi, LdbApi, isMobile } from './fixtures.mjs';

const db = testDatabase(test, {
  setupSql: `
    CREATE TABLE notes (id INT PRIMARY KEY, body VARCHAR(50) NOT NULL);
    INSERT INTO notes VALUES (1, 'alpha'), (2, 'beta'), (3, 'gamma');
    CREATE PROCEDURE two_sets() BEGIN SELECT id FROM notes ORDER BY id; SELECT body, id FROM notes WHERE id > 1 ORDER BY id; END`,
});

const editor = (page) => page.getByRole('textbox', { name: 'SQL editor' });
const results = (page) => page.getByRole('region', { name: 'Results' });

async function openEditor(page, conn) {
  await go(page, routes.sql(conn, { db: db.name }));
  await expect(editor(page)).toBeVisible();
  await expect(page.getByRole('combobox', { name: 'Database' })).toHaveValue(db.name);
}

/** Replace the editor content and run all of it with the Run button. */
async function run(page, sql) {
  await editor(page).fill(sql);
  const done = waitForApi(page, 'sql.execute');
  await page.getByRole('toolbar', { name: 'Query actions' }).getByRole('button', { name: /^Run/ }).click();
  return done;
}

test.describe('SQL editor', () => {
  test('runs a query and shows the rows', async ({ page, conn }) => {
    await openEditor(page, conn);
    await run(page, 'SELECT id, body FROM notes ORDER BY id');
    await expect(results(page)).toContainText('3 rows');
    const grid = results(page).getByRole('grid');
    await expect(grid.locator('td[data-col="body"]').first()).toHaveText('alpha');
    await expect(grid.locator('td[data-col="body"]').last()).toHaveText('gamma');
  });

  test('several result sets each get an export menu', async ({ page, conn, browserName }) => {
    await openEditor(page, conn);
    await run(page, 'CALL two_sets()');
    const exp1 = results(page).getByRole('button', { name: 'Export result set 1' });
    const exp2 = results(page).getByRole('button', { name: 'Export result set 2' });
    await expect(exp1).toBeVisible();
    await expect(exp2).toBeVisible();
    await exp2.click();
    const menu = page.getByRole('menu');
    await expect(menu.getByRole('menuitem', { name: 'Copy as JSON' })).toBeVisible();
    if (browserName !== 'chromium') return; // clipboard permissions are Chromium only
    await menu.getByRole('menuitem', { name: 'Copy as JSON' }).click();
    await expect.poll(async () => JSON.parse(await clipboardText(page))).toEqual([{ body: 'beta', id: 2 }, { body: 'gamma', id: 3 }]);
  });

  test('downloads the result as CSV', async ({ page, conn }) => {
    await openEditor(page, conn);
    await run(page, `SELECT id, NULL AS empty, 'a "b", c' AS quoted, -5 AS num, '=1+1' AS formula FROM notes WHERE id < 3 ORDER BY id`);
    await results(page).getByRole('button', { name: 'Export', exact: true }).click();
    const download = page.waitForEvent('download');
    await page.getByRole('menuitem', { name: 'Download CSV' }).click();
    const file = await download;
    expect(file.suggestedFilename()).toBe('result.csv');
    expect(await readFile(await file.path(), 'utf8')).toBe('\uFEFFid,empty,quoted,num,formula\r\n1,,"a ""b"", c",-5,\'=1+1\r\n2,,"a ""b"", c",-5,\'=1+1');
  });

  test('formatting keeps the statement at the caret and what was typed meanwhile', async ({ page, conn }) => {
    await openEditor(page, conn);
    const box = editor(page);
    const format = async () => {
      const done = waitForApi(page, 'sql.format');
      await box.press('ControlOrMeta+Shift+F');
      return done;
    };
    await box.fill('select 1; select 2');
    await format();
    await expect(box).toHaveValue('SELECT 1;\nSELECT 2');
    const executed = page.waitForRequest((r) => r.url().includes('sql.execute'));
    await box.press('ControlOrMeta+Enter');
    expect((await executed).postDataJSON().sql).toBe('SELECT 2');

    let answer;
    await page.route('**/api.php?action=sql.format*', async (route) => { await new Promise((resolve) => { answer = resolve; }); await route.continue(); });
    await box.fill('select 1');
    const done = format();
    await expect.poll(() => typeof answer).toBe('function');
    await box.pressSequentially('0');
    answer();
    await done;
    await expect(box).toHaveValue('select 10');
  });

  test('a cell is written to the database the query ran in', async ({ page, conn }) => {
    await openEditor(page, conn);
    await run(page, 'SELECT id, body FROM notes ORDER BY id');
    await page.getByRole('combobox', { name: 'Database' }).selectOption('');
    await results(page).getByRole('grid').locator('td[data-col="body"]').first().dblclick();
    await page.keyboard.press('ControlOrMeta+A');
    await page.keyboard.type('alpha');
    const sent = page.waitForRequest((r) => r.url().includes('table.update'));
    await page.keyboard.type('!');
    await page.keyboard.press('Enter');
    const request = await sent;
    expect(request.postDataJSON()).toMatchObject({ db: db.name, table: 'notes', values: { body: 'alpha!' } });
    expect((await (await request.response()).json()).ok).toBe(true);
    const api = await LdbApi.open('mariadb');
    await api.sql("UPDATE notes SET body = 'alpha' WHERE id = 1", db.name);
    await api.close();
  });

  test('a script without statements ends', async ({ page, conn }) => {
    await openEditor(page, conn);
    await run(page, '-- only a comment');
    await expect(results(page)).toContainText('Nothing to run');
    await expect(page.getByRole('toolbar', { name: 'Query actions' }).getByRole('button', { name: /^Run/ })).toBeEnabled();
  });

  test('a new query is opened once, also when the page is drawn again', async ({ page, conn }) => {
    await openEditor(page, conn);
    await editor(page).fill('SELECT 1');
    await go(page, routes.sql(conn, { db: db.name, new: 1 }));
    await expect(editor(page)).toHaveValue('');
    await editor(page).fill('SELECT 2');
    await page.reload();
    await expect(editor(page)).toHaveValue('SELECT 2');
    await expect(page.getByRole('combobox', { name: 'Database' })).toHaveValue(db.name);
  });

  test('history opened from a table goes to the SQL editor', { tag: '@desktop-only' }, async ({ page, conn }) => {
    await openEditor(page, conn);
    await run(page, 'SELECT 4711');
    await editor(page).fill('');
    await go(page, `#/c/${conn}/db/${db.name}/t/notes/sql`);
    await expect(editor(page)).toHaveValue(/notes/);
    await page.getByRole('button', { name: 'History', exact: true }).click();
    await page.getByRole('complementary').getByRole('button', { name: /4711/ }).click();
    await expect(page).toHaveURL(/#\/c\/[^/]+\/sql$/);
    await expect(editor(page)).toHaveValue('SELECT 4711');
  });

  test('the side panel closes when the window gets narrow', { tag: '@desktop-only' }, async ({ page, conn }) => {
    await openEditor(page, conn);
    const button = page.getByRole('button', { name: 'History', exact: true });
    await button.click();
    await expect(button).toHaveAttribute('aria-pressed', 'true');
    await page.setViewportSize({ width: 900, height: 800 });
    await expect(button).toHaveAttribute('aria-pressed', 'false');
    await expect(page.getByPlaceholder('Search history')).toBeHidden();
  });

  test('the toolbar stays on one row', { tag: '@desktop-only' }, async ({ page, conn }) => {
    await openEditor(page, conn);
    const bar = page.getByRole('toolbar', { name: 'Query actions' });
    for (const width of [1536, 1280, 1100]) {
      await page.setViewportSize({ width, height: 800 });
      await expect.poll(async () => (await bar.boundingBox()).height, `at ${width} px`).toBeLessThan(60);
    }
    await expect(bar.getByRole('button', { name: 'Format' })).toBeVisible();
  });

  test('history keeps the runs with their timings', async ({ page, conn }) => {
    await openEditor(page, conn);
    const sql = 'SELECT COUNT(*) AS n FROM notes';
    await run(page, sql);
    await run(page, sql);
    await page.getByRole('button', { name: 'History' }).click();
    const panel = isMobile(page) ? dialog(page) : page.getByRole('complementary', { name: 'History and saved queries' });
    const entry = panel.getByRole('listitem').filter({ hasText: sql }).first();
    await expect(entry).toBeVisible();
    await expect(entry).toContainText(/2× · avg \S+/);
  });

  test('shows the database error of a failing statement', async ({ page, conn }) => {
    await openEditor(page, conn);
    await run(page, 'SELECT 1 AS ok;\nSELECT missing_column FROM notes');
    const res = results(page);
    await expect(res.getByRole('tab', { name: /Error/ })).toHaveAttribute('aria-selected', 'true');
    await expect(res.getByRole('alert')).toContainText("Unknown column 'missing_column'");
    await expect(res.getByRole('tab', { name: /Result 1/ })).toBeVisible();
  });

  test('asks before running risky statements', async ({ page, conn }) => {
    await openEditor(page, conn);
    await editor(page).fill('DELETE FROM notes');
    await page.getByRole('toolbar', { name: 'Query actions' }).getByRole('button', { name: /^Run/ }).click();
    const confirm = dialog(page);
    await expect(confirm.getByRole('heading', { name: 'Run risky statements?' })).toBeVisible();
    await expect(confirm).toContainText('DELETE FROM notes');
    // Cancel: nothing runs
    await confirm.getByRole('button', { name: 'Cancel' }).click();
    await expect(confirm).toBeHidden();
    const api = await LdbApi.open('mariadb');
    try {
      expect((await api.sql('SELECT COUNT(*) FROM notes', db.name))[0].rows[0][0]).toBe(3);
    } finally { await api.close(); }

    // Run anyway: it runs
    await page.getByRole('toolbar', { name: 'Query actions' }).getByRole('button', { name: /^Run/ }).click();
    const done = waitForApi(page, 'sql.execute');
    await dialog(page).getByRole('button', { name: 'Run anyway' }).click();
    await done;
    await expect(results(page)).toContainText('3 rows affected');
  });

  test('suggestions: Tab completes, Enter keeps a finished word or alias', async ({ page, conn }) => {
    await openEditor(page, conn);
    const ed = editor(page);
    const list = page.getByRole('listbox', { name: 'Suggestions' });
    await ed.fill('');
    await ed.pressSequentially('SELECT * FROM ');
    await expect(list.getByRole('option', { name: /^notes/ })).toBeVisible(); // tables right after FROM
    await ed.press('Tab');
    await expect(ed).toHaveValue('SELECT * FROM notes');
    await ed.pressSequentially(' n');
    await ed.press('Enter'); // the alias stays, Enter is a line break
    await expect(ed).toHaveValue('SELECT * FROM notes n\n');
    await ed.pressSequentially('WHERE n.bo');
    await expect(list.getByRole('option')).toHaveCount(1);
    await ed.press('Escape');
    await expect(list).toBeHidden();
    await ed.press('Tab'); // list closed: Tab still completes the word …
    await expect(ed).toHaveValue('SELECT * FROM notes n\nWHERE n.body');
    await ed.press('Tab'); // … and indents when there is nothing to complete
    await expect(ed).toHaveValue('SELECT * FROM notes n\nWHERE n.body  ');
  });

  test('suggestions include a table created in the editor', async ({ page, conn }) => {
    await openEditor(page, conn);
    const reloaded = waitForApi(page, 'sql.completions');
    await run(page, 'CREATE TABLE fresh_table (id INT PRIMARY KEY, colour VARCHAR(9))');
    await reloaded;
    const ed = editor(page);
    await ed.fill('');
    await ed.pressSequentially('SELECT * FROM fre');
    await expect(page.getByRole('option', { name: /^fresh_table/ })).toBeVisible();
  });

  test('the highlighted copy follows edits line by line', async ({ page, conn }) => {
    await openEditor(page, conn);
    const ed = editor(page);
    const lines = () => page.locator('.sqled-line').allTextContents();
    await ed.fill("SELECT 1;\n\nSELECT 'a\nb';\nSELECT 3;");
    await expect.poll(lines).toEqual(['SELECT 1;', '', "SELECT 'a", "b';", 'SELECT 3;']);
    await ed.evaluate((x) => x.setSelectionRange(9, 11));
    await ed.press('Backspace');
    await expect.poll(lines).toEqual(["SELECT 1;SELECT 'a", "b';", 'SELECT 3;']);
    await ed.press('ControlOrMeta+a');
    await ed.press('Backspace');
    await expect.poll(lines).toEqual(['']);
  });

  test('two windows keep each other’s tabs; a closed tab can be brought back', async ({ page, conn }) => {
    const tabs = (p) => p.getByRole('tablist', { name: 'Query tabs' }).getByRole('tab');
    await go(page, routes.sql(conn));
    await editor(page).fill('SELECT 1');
    const other = await page.context().newPage();
    await other.goto(`/${routes.sql(conn)}`);
    await other.getByRole('button', { name: 'New tab' }).click();
    await editor(other).fill('SELECT 2');
    await expect(tabs(page)).toHaveCount(2);
    await editor(page).fill('SELECT 10');
    await page.reload(); // at once: not saved by the timer yet
    await expect(tabs(page)).toHaveCount(2);
    await tabs(page).first().click();
    await expect(editor(page)).toHaveValue('SELECT 10');

    await tabs(page).first().press('Delete');
    await expect(tabs(other)).toHaveCount(1);
    await page.getByTestId('toast').getByRole('button', { name: 'Undo' }).click();
    await expect(editor(page)).toHaveValue('SELECT 10');
    await expect(tabs(other)).toHaveCount(2);
    await other.close();
  });

  test('each server has its own tabs; the shared list of older versions is kept', async ({ page, conn }) => {
    await page.evaluate(() => localStorage.setItem('ldb.sql.tabs', JSON.stringify({ tabs: [{ id: 'q-2', title: 'Old', sql: 'SELECT 1' }, { id: 'q-2', title: 'Old too', sql: 'SELECT 2' }], active: 'q-2' })));
    await go(page, routes.sql(conn));
    await page.getByRole('tab', { name: 'Old too' }).click();
    await expect(editor(page)).toHaveValue('SELECT 2');
    await page.getByRole('tab', { name: 'Old', exact: true }).click();
    await expect(editor(page)).toHaveValue('SELECT 1');
    await page.goto('about:blank');
    const pg = await loginApi(page, 'pgsql');
    await go(page, routes.sql(pg));
    await expect(editor(page)).toHaveValue('');
  });

  test('the Run button names what it runs; running closes the suggestions', { tag: '@desktop-only' }, async ({ page, conn }) => {
    await go(page, routes.sql(conn));
    const run = page.getByRole('toolbar', { name: 'Query actions' }).getByRole('button', { name: /^Run/ });
    await editor(page).pressSequentially('SELECT 1 lim');
    await expect(page.getByRole('listbox')).toBeVisible();
    await expect(run).toHaveAccessibleName('Run all');
    await page.keyboard.press('Control+Enter');
    await expect(page.getByRole('listbox')).toBeHidden();
    await page.keyboard.press('Control+a');
    await expect(run).toHaveAccessibleName('Run selection');
  });
});
