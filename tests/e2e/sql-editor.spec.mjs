// SQL editor: run, several result sets with their own export menus, history with timings,
// error display and the risky-SQL confirmation.
import { readFile } from 'node:fs/promises';
import { test, expect, testDatabase, routes, go, waitForApi, dialog, clipboardText, LdbApi, isMobile } from './fixtures.mjs';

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
});
