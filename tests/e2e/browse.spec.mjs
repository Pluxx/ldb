// Table browsing on a fresh MariaDB test database: paging, sort, filter, search, columns, record view,
// selection statistics, copy as IN list, batch edits (edit / insert / delete → review → apply),
// auto-refresh and Stop.
import {
  test, expect, testDatabase, openTable, grid, gridRows, cell, waitForApi, waitForGrid, toolbarAction,
  expectToast, dialog, clipboardText, isMobile, LdbApi,
} from './fixtures.mjs';

const ROWS = 60;
const COLORS = ['red', 'green', 'blue'];
const values = Array.from({ length: ROWS }, (_, k) => {
  const i = k + 1;
  return `(${i}, 'Item ${String(i).padStart(2, '0')}', ${i % 5}, ${(i * 1.5).toFixed(2)}, '${COLORS[i % 3]}', ${i % 4 === 0 ? 'NULL' : `'note ${i}'`})`;
});
const db = testDatabase(test, {
  setupSql: `
    CREATE TABLE items (id INT PRIMARY KEY AUTO_INCREMENT, name VARCHAR(50) NOT NULL, qty INT NOT NULL DEFAULT 0,
      price DECIMAL(8,2) NULL, color VARCHAR(10) NOT NULL, note VARCHAR(100) NULL);
    INSERT INTO items (id, name, qty, price, color, note) VALUES ${values.join(',\n')};
    CREATE VIEW slow_items AS SELECT id, name, SLEEP(0.5) AS waited FROM items;`,
});

const toolbar = (page) => page.getByRole('toolbar', { name: 'Table actions' });
const sqlLine = (page) => page.getByRole('tabpanel', { name: 'Browse' }).locator('code').first();
const pendingBar = (page) => page.getByRole('region', { name: 'Pending row changes' });

test.describe('browse', () => {
  test('pages through the rows', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'items');
    // the grid is virtualized: check the totals, not the rendered rows
    await expect(grid(page).getByRole('grid')).toHaveAttribute('aria-rowcount', String(ROWS + 1));
    await expect(page.getByText(`1–50 of ${ROWS}`)).toBeVisible();
    await expect(cell(page, 0, 'id')).toHaveText('1');
    const pageInput = page.getByRole('textbox', { name: 'Page', exact: true });
    await expect(pageInput).toHaveValue('1');
    const next = waitForApi(page, 'table.browse');
    await page.getByRole('button', { name: 'Next page' }).click();
    await next;
    await waitForGrid(page);
    await expect(pageInput).toHaveValue('2');
    await expect(page.getByText(`51–${ROWS} of ${ROWS}`)).toBeVisible();
    await expect(gridRows(page)).toHaveCount(ROWS - 50);
    await expect(cell(page, 0, 'id')).toHaveText('51');
    await expect(sqlLine(page)).toContainText('OFFSET 50');
  });

  test('an estimated total never hides rows: Next goes on, the end is counted', { tag: '@desktop-only' }, async ({ page, conn }) => {
    let estimate = 40; // lower than the real 60 rows
    let requests = 0;
    let cap = 0; // max_rows_browse below the chosen page size
    await page.route('**/api.php?action=table.browse', async (route) => {
      requests++;
      const res = await route.fetch();
      const json = await res.json();
      if (!route.request().postDataJSON().last_page) Object.assign(json.data, { total: estimate, total_estimated: true });
      if (cap) json.data = { ...json.data, per_page: cap, rows: json.data.rows.slice(0, cap) };
      await route.fulfill({ response: res, json });
    });
    const next = page.getByRole('button', { name: 'Next page' });
    await openTable(page, conn, db.name, null, 'items');
    await expect(page.getByText('1–50 of ≈ 40')).toBeVisible();
    await next.click();
    await expect(page.getByText('51–60 of ≈ 40')).toBeVisible();
    await expect(next).toBeDisabled();

    estimate = 5000; // far too high: page 100 does not exist
    await page.getByRole('button', { name: 'First page' }).click();
    await expect(cell(page, 0, 'id')).toHaveText('1');
    await toolbar(page).getByRole('button', { name: 'Refresh', exact: true }).click();
    await expect(page.getByText('of ≈ 5,000')).toBeVisible();
    requests = 0;
    await page.getByRole('button', { name: 'Last page' }).click();
    await expect(page.getByText('51–60 of 60')).toBeVisible();
    expect(requests).toBe(1);
    await page.getByRole('button', { name: 'Previous page' }).click();
    await expect(page.getByText('1–50 of 60')).toBeVisible(); // the counted total stays

    requests = 0;
    await openTable(page, conn, db.name, null, 'items', 'browse', { page: 90 }); // a link past the end
    await expect(page.getByText('51–60 of 60')).toBeVisible();
    expect(requests).toBe(2);

    cap = 20;
    await openTable(page, conn, db.name, null, 'items', 'browse', { page: 1 });
    await expect(page.getByText('1–20 of ≈ 5,000')).toBeVisible();
    await expect(next).toBeEnabled();
  });

  test('filters by the value of a cell', { tag: '@desktop-only' }, async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'items');
    await cell(page, 0, 'color').click({ button: 'right' });
    await page.getByRole('menuitem', { name: 'color = green' }).click();
    await expect(page.getByText('1–20 of 20')).toBeVisible();
    await cell(page, 1, 'note').click({ button: 'right' }); // id 4: NULL
    await page.getByRole('menuitem', { name: 'note IS NOT NULL' }).click();
    await expect(page.getByText('1–15 of 15')).toBeVisible();
    await expect(sqlLine(page)).toContainText("`color` = 'green' AND `note` IS NOT NULL");
    await expect(page.locator('#browse-filters').getByRole('button', { name: 'Remove condition' })).toHaveCount(2);
  });

  test('scrolling keeps the rendered rows gapless and the selection', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'items');
    await grid(page).getByRole('checkbox', { name: 'Select row 3', exact: true }).click();
    const scroller = grid(page).locator('.dg-scroll');
    const height = await scroller.evaluate((x) => x.scrollHeight);
    for (const top of [40, 200, 330, 700, 90, 5000, 600, 0]) { // small steps, jumps, both directions
      await scroller.evaluate((x, y) => { x.scrollTop = y; }, top);
      await expect.poll(() => scroller.evaluate((x) => {
        const rows = [...x.querySelectorAll('tr[data-r]')];
        const box = x.getBoundingClientRect();
        const gapless = rows.every((tr, i) => !i || Number(tr.dataset.r) === Number(rows[i - 1].dataset.r) + 1);
        const covers = rows[0].getBoundingClientRect().top <= box.top + 60 && rows[rows.length - 1].getBoundingClientRect().bottom >= box.bottom - 20;
        return gapless && covers;
      })).toBe(true);
      expect(Math.abs(await scroller.evaluate((x) => x.scrollHeight) - height)).toBeLessThanOrEqual(1);
    }
    await expect(grid(page).locator('tr[aria-selected="true"]')).toHaveCount(1);
    await expect(grid(page).getByRole('checkbox', { name: 'Select row 3', exact: true })).toBeChecked();
    await expect(grid(page).locator('tbody [tabindex="0"]')).toHaveCount(1);
  });

  test('sorts by a column header (ascending, then descending)', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'items');
    const header = grid(page).locator('th[data-col="qty"]');
    let loaded = waitForApi(page, 'table.browse');
    await header.getByRole('button').click();
    await loaded;
    await expect(header).toHaveAttribute('aria-sort', 'ascending');
    await expect(cell(page, 0, 'qty')).toHaveText('0');
    loaded = waitForApi(page, 'table.browse');
    await header.getByRole('button').click();
    await loaded;
    await expect(header).toHaveAttribute('aria-sort', 'descending');
    await expect(cell(page, 0, 'qty')).toHaveText('4');
    await expect(sqlLine(page)).toContainText('ORDER BY `qty` DESC');
  });

  test('filters with the filter builder', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'items');
    await toolbar(page).getByRole('button', { name: 'Filter' }).click();
    const form = page.getByRole('form', { name: 'Filter' });
    await form.getByRole('combobox', { name: 'Column' }).selectOption('color');
    await form.getByRole('combobox', { name: 'Operator' }).selectOption('=');
    await form.getByRole('textbox', { name: 'Value' }).fill('red');
    const loaded = waitForApi(page, 'table.browse');
    await form.getByRole('button', { name: 'Apply' }).click();
    await loaded;
    await waitForGrid(page);
    await expect(gridRows(page)).toHaveCount(ROWS / 3);
    await expect(toolbar(page).getByRole('button', { name: 'Filter 1' })).toBeVisible();
    await expect(sqlLine(page)).toContainText('WHERE');
  });

  test('searches all columns', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'items');
    const loaded = waitForApi(page, 'table.browse');
    await toolbar(page).getByRole('searchbox', { name: 'Search all columns' }).fill('Item 07');
    await loaded;
    await waitForGrid(page);
    await expect(gridRows(page)).toHaveCount(1);
    await expect(cell(page, 0, 'name')).toHaveText('Item 07');
  });

  test('hides a column and remembers it after a reload', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'items');
    await expect(grid(page).locator('th[data-col="note"]')).toHaveCount(1);
    await toolbarAction(page, 'Columns');
    const dlg = dialog(page);
    await expect(dlg).toBeVisible();
    await dlg.getByRole('checkbox', { name: 'note' }).uncheck();
    await dlg.getByRole('button', { name: 'Done' }).click();
    await expect(grid(page).locator('th[data-col="note"]')).toHaveCount(0);
    await expect(grid(page).locator('th[data-col="name"]')).toHaveCount(1);

    const loaded = waitForApi(page, 'table.browse');
    await page.reload();
    await loaded;
    await waitForGrid(page);
    await expect(grid(page).locator('th[data-col="name"]')).toHaveCount(1);
    await expect(grid(page).locator('th[data-col="note"]')).toHaveCount(0);
  });

  test('record view steps through the rows', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'items');
    await cell(page, 0, 'name').click();
    await toolbarAction(page, 'Record view');
    const dlg = dialog(page);
    await expect(dlg.getByText(/^Row 1 of 60$/)).toBeVisible();
    await expect(dlg).toContainText('Item 01');
    await dlg.getByRole('button', { name: 'Next row' }).click();
    await expect(dlg.getByText(/^Row 2 of 60$/)).toBeVisible();
    await expect(dlg).toContainText('Item 02');
    await page.keyboard.press('Escape');
    await expect(dlg).toBeHidden();
  });

  test('shows statistics for the selected rows', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'items');
    for (const r of [0, 1, 2]) await gridRows(page).nth(r).getByRole('checkbox').check();
    await cell(page, 2, 'price').click();
    const stats = grid(page).getByRole('status');
    await expect(stats).toContainText('3 rows selected');
    await expect(stats).toContainText('price');
    // 1.50 + 3.00 + 4.50
    await expect(stats).toContainText(/Sum\s*9/);
    await expect(stats).toContainText(/Max\s*4\.5/);
  });

  test('copies the selected values as an IN list', async ({ page, conn, browserName }) => {
    test.skip(browserName !== 'chromium', 'clipboard permissions are Chromium only');
    await openTable(page, conn, db.name, null, 'items');
    for (const r of [0, 2]) await gridRows(page).nth(r).getByRole('checkbox').check();
    await grid(page).locator('th[data-col="name"]').click({ button: 'right' });
    await page.getByRole('menuitem', { name: 'Copy selected rows as IN list' }).click();
    await expect.poll(() => clipboardText(page)).toBe("IN ('Item 01', 'Item 03')");
  });

  test('auto-refresh reloads quietly and can be switched off', { tag: '@slow' }, async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'items');
    // phones: the choices are radio items of the "More actions" menu
    const choose = async (label) => {
      if (isMobile(page)) await toolbar(page).getByRole('button', { name: 'More actions' }).click();
      else await toolbar(page).getByRole('button', { name: /^Auto-refresh/ }).click();
      await page.getByRole('menuitemradio', { name: label, exact: true }).click();
    };
    await choose('Every 5 s');
    if (!isMobile(page)) await expect(toolbar(page).getByRole('button', { name: 'Auto-refresh every 5 s' })).toBeVisible();
    // the next reload comes without any user action
    await waitForApi(page, 'table.browse');
    await choose('Auto-refresh off');
    if (isMobile(page)) {
      await toolbar(page).getByRole('button', { name: 'More actions' }).click();
      await expect(page.getByRole('menuitemradio', { name: 'Auto-refresh off' })).toHaveAttribute('aria-checked', 'true');
      await page.keyboard.press('Escape');
    } else {
      await expect(toolbar(page).getByRole('button', { name: 'Auto-refresh', exact: true })).toBeVisible();
    }
  });

  test('a late auto-refresh keeps the changes made meanwhile @desktop-only', { tag: '@slow' }, async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'items');
    let answer;
    const held = new Promise((resolve) => { answer = resolve; });
    let asked = false;
    await page.route('**/api.php?action=table.browse', async (route) => { asked = true; await held; await route.continue(); });
    await toolbar(page).getByRole('button', { name: /^Auto-refresh/ }).click();
    await page.getByRole('menuitemradio', { name: 'Every 5 s', exact: true }).click();
    await expect.poll(() => asked).toBe(true);
    await cell(page, 0, 'name').dblclick();
    const editor = page.getByRole('textbox', { name: 'Edit name' });
    await editor.fill('Edited during the refresh');
    await editor.press('Enter');
    await expect(pendingBar(page)).toContainText('1 edited');
    const loaded = waitForApi(page, 'table.browse');
    answer();
    await (await loaded).finished();
    await page.evaluate(() => new Promise((r) => { requestAnimationFrame(() => requestAnimationFrame(r)); }));
    await expect(pendingBar(page)).toContainText('1 edited');
    await expect(cell(page, 0, 'name')).toContainText('Edited during the refresh');
  });

  test('Stop cancels a slow page query on the server', async ({ page, conn }) => {
    const loaded = waitForApi(page, 'table.browse');
    await page.evaluate((h) => { location.hash = h; }, `#/c/${conn}/db/${db.name}/t/slow_items/browse`);
    const stop = grid(page).getByRole('button', { name: 'Stop' });
    await expect(stop).toBeVisible();
    const cancel = waitForApi(page, 'sql.cancel');
    await stop.click();
    expect((await (await cancel).json()).data.cancelled).toBe(true);
    expect((await loaded).status()).toBe(409);
    await expectToast(page, 'Loading stopped', 'info');
    await expect(grid(page)).toContainText('Loading stopped');
  });
});

test.describe('batch edits', () => {
  test('inline edit → pending → review → apply', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'items');
    await cell(page, 0, 'name').dblclick();
    const editor = page.getByRole('textbox', { name: 'Edit name' });
    await editor.fill('Renamed item');
    await editor.press('Enter');
    await expect(pendingBar(page)).toContainText('1 edited');
    await pendingBar(page).getByRole('button', { name: /Review & apply/ }).click();
    const review = dialog(page);
    await expect(review).toContainText('UPDATE');
    await expect(review).toContainText('Renamed item');
    const applied = waitForApi(page, 'table.applyChanges');
    await review.getByRole('button', { name: 'Apply changes' }).click();
    expect((await applied).ok()).toBe(true);
    await expect(pendingBar(page)).toBeHidden();
    await expect(cell(page, 0, 'name')).toHaveText('Renamed item');

    const api = await LdbApi.open('mariadb');
    try {
      const [res] = await api.sql('SELECT name FROM items WHERE id = 1', db.name);
      expect(res.rows[0][0]).toBe('Renamed item');
    } finally { await api.close(); }
  });

  test('insert a row through the row form', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'items');
    await toolbar(page).getByRole('button', { name: 'Insert' }).click();
    const form = dialog(page);
    await form.getByRole('textbox', { name: 'name', exact: true }).fill('Inserted item');
    await form.getByRole('textbox', { name: 'qty', exact: true }).fill('3');
    await form.getByRole('textbox', { name: 'color', exact: true }).fill('violet');
    await form.getByRole('button', { name: 'Add to pending changes' }).click();
    await expect(pendingBar(page)).toContainText('1 new');
    await pendingBar(page).getByRole('button', { name: /Review & apply/ }).click();
    await expect(dialog(page)).toContainText('INSERT INTO');
    await dialog(page).getByRole('button', { name: 'Apply changes' }).click();
    await expect(pendingBar(page)).toBeHidden();

    const loaded = waitForApi(page, 'table.browse');
    await toolbar(page).getByRole('searchbox', { name: 'Search all columns' }).fill('Inserted item');
    await loaded;
    await waitForGrid(page);
    await expect(gridRows(page)).toHaveCount(1);
    await expect(cell(page, 0, 'color')).toHaveText('violet');
  });

  test('delete a selected row', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'items', 'browse', { search: 'Item 05' });
    await expect(gridRows(page)).toHaveCount(1);
    await gridRows(page).first().getByRole('checkbox').check();
    await toolbarAction(page, 'Delete');
    await expect(pendingBar(page)).toContainText('1 deleted');
    await pendingBar(page).getByRole('button', { name: /Review & apply/ }).click();
    await expect(dialog(page)).toContainText('DELETE FROM');
    const reloaded = waitForApi(page, 'table.browse');
    await dialog(page).getByRole('button', { name: 'Apply changes' }).click();
    await reloaded;
    await waitForGrid(page);
    await expect(gridRows(page)).toHaveCount(0);
    await expect(grid(page)).toContainText('No rows');
  });
});
