// Interactions that depend on timing or on state kept between redraws: actions stay on the connection they were
// started on, Shift ranges, rejected edits, the SQL side panel, CSV column mapping, keyboard use of the login form.
import { test, expect, testDatabase, routes, go, openTable, loginApi, waitForApi, dialog, cell, gridRows, toasts, DEMO_DB } from './fixtures.mjs';

const db = testDatabase(test, {
  setupSql: `
    CREATE TABLE t_a (id INT PRIMARY KEY, name VARCHAR(20) NOT NULL);
    CREATE TABLE t_b (id INT PRIMARY KEY);
    CREATE TABLE t_c (id INT PRIMARY KEY);
    CREATE TABLE t_d (id INT PRIMARY KEY);
    CREATE TABLE no_key (name VARCHAR(20));
    INSERT INTO no_key VALUES ('one'), ('two');
    INSERT INTO t_a SELECT seq, CONCAT('row ', seq) FROM seq_1_to_60;`,
});

const editor = (page) => page.getByRole('textbox', { name: 'SQL editor' });

test.describe('interactions @desktop-only', () => {
  test('a table is dropped on the connection its menu was opened on', async ({ page }) => {
    const other = await loginApi(page, 'mysql');
    await page.goto('about:blank'); // the app reads its connections at the start
    const conn = await loginApi(page, 'mariadb');
    await go(page, routes.db(conn, db.name));
    await page.locator('#sidebar').getByRole('treeitem', { name: 't_a' }).click({ button: 'right' });
    await page.getByRole('menuitem', { name: 'Drop table' }).click();
    await expect(dialog(page)).toBeVisible();
    // e.g. the browser's Back button while the question is open
    await go(page, routes.server(other));
    await expect(page.getByRole('main').getByRole('heading', { level: 1 })).toHaveText('MySQL');
    let sent = null;
    await page.route('**/api.php?action=table.drop', async (route) => {
      sent = route.request().postDataJSON();
      await route.fulfill({ json: { ok: true, data: true } });
    });
    await dialog(page).getByRole('button', { name: 'Drop', exact: true }).click();
    await expect.poll(() => sent).toMatchObject({ conn, db: db.name, tables: ['t_a'] });
  });

  test('Shift-click selects a range in the table list', async ({ page, conn }) => {
    await go(page, routes.db(conn, db.name));
    const box = (name) => page.getByRole('main').getByRole('checkbox', { name: `Select ${name}` });
    await box('t_a').click();
    await box('t_d').click({ modifiers: ['Shift'] });
    for (const name of ['t_a', 't_b', 't_c', 't_d']) await expect(box(name)).toBeChecked();
    await expect(box('no_key')).not.toBeChecked();
  });

  test('Shift+Space selects a range of rows; another page starts a new one', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 't_a', 'browse', { per_page: 25 });
    const selected = page.locator('tbody tr[data-r][aria-selected="true"]');
    await cell(page, 1, 'name').click();
    await page.keyboard.press('Space');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Shift+Space');
    await expect(selected).toHaveCount(3);
    const next = waitForApi(page, 'table.browse');
    await page.getByRole('button', { name: /^Next page/ }).click();
    await next;
    await expect(selected).toHaveCount(0);
    await cell(page, 5, 'id').press('Shift+Space');
    await expect(selected).toHaveCount(1);
  });

  test('opening a table leaves the focus on the grid, also from a tab of the page', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 't_a');
    await expect(page.locator('td[data-c="0"]').first()).toBeFocused();
    await page.getByRole('main').getByRole('tab', { name: 'Structure' }).or(page.getByRole('main').getByRole('link', { name: 'Structure' })).first().click();
    await expect(page).toHaveURL(/\/structure/);
    const loaded = waitForApi(page, 'table.browse');
    await page.getByRole('main').getByRole('tab', { name: 'Browse' }).or(page.getByRole('main').getByRole('link', { name: 'Browse' })).first().click();
    await loaded;
    await expect(page.locator('td[data-c="0"]').first()).toBeFocused();
  });

  test('a batch applied to a table without a primary key selects nothing', async ({ page, conn }) => {
    await openTable(page, conn, db.name, null, 'no_key');
    await expect(gridRows(page)).toHaveCount(2);
    await page.getByRole('main').getByRole('button', { name: /^(Insert|New row|Add row)/ }).first().click();
    await dialog(page).getByRole('textbox', { name: /^name/ }).fill('three');
    await dialog(page).getByRole('button', { name: /^(Insert|Add|Save|Stage)/ }).last().click();
    await gridRows(page).first().getByRole('checkbox').click();
    await page.getByRole('button', { name: /^Review/ }).click();
    const loaded = waitForApi(page, 'table.browse');
    await dialog(page).getByRole('button', { name: /^Apply/ }).click();
    await loaded;
    await expect(gridRows(page)).toHaveCount(3);
    await expect(page.locator('tbody tr[data-r][aria-selected="true"]')).toHaveCount(0);
  });

  test('history: an entry brings its database along; the panel docks when the window gets wide', async ({ page, conn }) => {
    await page.setViewportSize({ width: 700, height: 800 });
    await go(page, routes.sql(conn, { db: db.name }));
    await editor(page).fill('SELECT COUNT(*) FROM t_b');
    const done = waitForApi(page, 'sql.execute');
    await page.getByRole('toolbar', { name: 'Query actions' }).getByRole('button', { name: /^Run/ }).click();
    await done;
    await page.getByRole('button', { name: 'History' }).click();
    await expect(dialog(page)).toBeVisible();
    await page.setViewportSize({ width: 1280, height: 800 });
    const panel = page.getByRole('complementary', { name: 'History and saved queries' });
    await expect(panel).toBeVisible();
    await expect(page.locator('dialog[open]')).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'History', exact: true })).toHaveAttribute('aria-pressed', 'true');

    const select = page.getByRole('combobox', { name: 'Database' });
    await select.selectOption('');
    await editor(page).fill('');
    await panel.getByRole('listitem').filter({ hasText: 't_b' }).getByRole('button').first().click();
    await expect(select).toHaveValue(db.name);
    await expect(editor(page)).toHaveValue('SELECT COUNT(*) FROM t_b');
    await editor(page).fill('SELECT * FROM t_');
    await page.keyboard.press('Control+Space');
    await expect(page.getByRole('option', { name: /t_a/ }).first()).toBeVisible();
  });

  test('CSV import maps the columns again when the delimiter changes', async ({ page, conn }) => {
    await go(page, routes.import(conn, { db: db.name }));
    await page.locator('input[type=file]').setInputFiles({ name: 't_a.csv', mimeType: 'text/csv', buffer: Buffer.from('id;name\n101;x\n') });
    await page.getByRole('combobox', { name: 'Target table' }).selectOption('t_a');
    const mapping = page.getByRole('region', { name: 'Preview and column mapping' }).getByRole('combobox');
    const delimiter = page.getByRole('combobox', { name: 'Delimiter' });
    await expect(mapping).toHaveCount(2);
    await delimiter.selectOption(',');
    await expect(mapping).toHaveCount(1);
    await delimiter.selectOption(';');
    await expect(mapping).toHaveCount(2);
    await expect(mapping.nth(0)).toHaveValue('id');
    await expect(mapping.nth(1)).toHaveValue('name');
    // the same columns: a manual choice stays
    await mapping.nth(1).selectOption('');
    const enclosure = page.getByLabel('Enclosure');
    await enclosure.fill("'");
    await enclosure.press('Tab');
    await expect(enclosure).toHaveValue("'");
    await expect(mapping.nth(1)).toHaveValue('');
  });

  test('a rejected edit does not touch the page loaded meanwhile', async ({ page, conn }) => {
    await page.evaluate(() => localStorage.setItem('ldb.browse.editMode', JSON.stringify('immediate')));
    await page.reload();
    await openTable(page, conn, db.name, null, 't_a', 'browse', { per_page: 25 });
    let answer;
    const held = new Promise((resolve) => { answer = resolve; });
    await page.route('**/api.php?action=table.update', async (route) => {
      await held;
      await route.fulfill({ status: 400, json: { ok: false, error: { code: 'db_error', message: 'rejected by test' } } });
    });
    await cell(page, 0, 'name').dblclick();
    await page.keyboard.press('Control+A');
    await page.keyboard.type('changed');
    await page.keyboard.press('Enter');
    const next = waitForApi(page, 'table.browse');
    await page.getByRole('button', { name: /^Next page/ }).click();
    await next;
    const first = await cell(page, 0, 'id').textContent();
    expect(first).not.toBe('1');
    answer();
    await expect(toasts(page).filter({ hasText: 'rejected by test' })).toBeVisible();
    await expect(cell(page, 0, 'name')).toHaveText(`row ${first}`);
  });

  test('schema compare: changing the choice discards a running comparison', async ({ page, conn }) => {
    let answer;
    const held = new Promise((resolve) => { answer = resolve; });
    let calls = 0;
    await page.route('**/api.php?action=diff.compare', async (route) => {
      calls++;
      if (calls === 1) await held;
      await route.continue().catch(() => {});
    });
    await go(page, `#/c/${conn}/db/${db.name}/diff?sdb=${DEMO_DB}`);
    const compare = page.getByRole('button', { name: 'Compare', exact: true });
    await expect(compare).toBeEnabled();
    await expect(page.getByRole('combobox', { name: 'Database' }).nth(1)).toHaveValue(db.name);
    await compare.click();
    await expect(compare).toBeDisabled();
    const comparing = page.getByText('Reading both schemas…').first();
    await expect(comparing).toBeVisible();
    await page.getByRole('button', { name: /^Swap/ }).click();
    await expect(comparing).toHaveCount(0);
    await expect(compare).toBeEnabled();
    const late = waitForApi(page, 'diff.compare');
    answer();
    await late;
    await page.waitForTimeout(300); // a result would be drawn by now
    await expect(page.getByRole('main').getByText('t_a')).toHaveCount(0);
  });

  test('ER diagram: an interrupted drag keeps the new position', async ({ page, conn }) => {
    await go(page, `#/c/${conn}/db/${db.name}/erd`);
    const card = page.locator('.erd-t[data-name="t_b"]');
    await expect(card).toBeVisible();
    await card.evaluate((el) => {
      const r = el.getBoundingClientRect();
      const fire = (type, dx) => el.dispatchEvent(new PointerEvent(type, { bubbles: true, pointerId: 7, pointerType: 'touch', button: 0, clientX: r.left + 20 + dx, clientY: r.top + 10 }));
      fire('pointerdown', 0);
      fire('pointermove', 60);
      fire('pointercancel', 60);
    });
    await expect.poll(() => page.evaluate(() => Object.entries(localStorage).some(([k, v]) => k.startsWith('ldb.erd') && v.includes('"t_b":[')))).toBe(true);
  });

  test('privileges: a database that cannot be loaded leaves the one before', async ({ page }) => {
    const conn = await loginApi(page, 'pgsql');
    await go(page, `#/c/${conn}/server/users`);
    await page.getByRole('main').getByText('postgres', { exact: true }).first().click();
    await page.getByRole('tab', { name: /^Tables/ }).click();
    const picker = page.getByRole('main').getByRole('combobox', { name: 'Database' });
    await expect(picker).toBeVisible();
    const before = await picker.inputValue();
    const other = await picker.locator('option').evaluateAll((all, cur) => all.map((o) => o.value).find((v) => v !== cur), before);
    await page.route('**/api.php?action=server.privileges', (route) => route.fulfill({ status: 400, json: { ok: false, error: { code: 'db_error', message: 'no access (test)' } } }));
    await picker.selectOption(other);
    await expect(toasts(page).filter({ hasText: 'no access (test)' })).toBeVisible();
    await expect(picker).toHaveValue(before);
  });
});

test('login: choosing a driver with the arrow keys leaves the preset', async ({ page }) => {
  await page.goto('/#/login');
  const preset = page.getByLabel('Preset');
  await preset.selectOption('mariadb');
  await page.getByRole('radio', { checked: true }).focus();
  await page.keyboard.press('ArrowRight');
  await expect(preset).toHaveValue('');
  await expect(page.getByRole('radio', { name: /PostgreSQL/ })).toHaveAttribute('aria-checked', 'true');
  await expect(page.getByLabel('Host')).toBeVisible();
});
