// Interactions that depend on timing or on state kept between redraws: actions stay on the connection they were
// started on, Shift ranges, rejected edits, the SQL side panel, CSV column mapping, keyboard use of the login form.
import { test, expect, LdbApi, uniqueName, testDatabase, routes, go, openTable, loginApi, waitForApi, dialog, cell, gridRows, toasts, DEMO_DB } from './fixtures.mjs';

const db = testDatabase(test, {
  setupSql: `
    CREATE TABLE t_a (id INT PRIMARY KEY, name VARCHAR(20) NOT NULL);
    CREATE TABLE t_b (id INT PRIMARY KEY);
    CREATE TABLE t_c (id INT PRIMARY KEY);
    CREATE TABLE t_d (id INT PRIMARY KEY);
    CREATE TABLE no_key (name VARCHAR(20));
    CREATE TABLE parent (id INT PRIMARY KEY);
    ${[1, 2, 3].map((n) => `CREATE TABLE kid_${n} (id INT PRIMARY KEY, parent_id INT, ${[1, 2, 3, 4, 5, 6, 7].map((d) => `d${d} INT`).join(', ')},
      CONSTRAINT fk_${n} FOREIGN KEY (parent_id) REFERENCES parent (id));`).join('\n')}
    INSERT INTO no_key VALUES ('one'), ('two');
    INSERT INTO t_a SELECT seq, CONCAT('row ', seq) FROM seq_1_to_60;`,
});

const editor = (page) => page.getByRole('textbox', { name: 'SQL editor' });

test.describe('interactions @desktop-only', () => {
  test('a drop question closes with its page and drops nothing on the next connection', async ({ page }) => {
    const other = await loginApi(page, 'mysql');
    await page.goto('about:blank'); // the app reads its connections at the start
    const conn = await loginApi(page, 'mariadb');
    await go(page, routes.db(conn, db.name));
    await page.locator('#sidebar').getByRole('treeitem', { name: 't_a' }).click({ button: 'right' });
    await page.getByRole('menuitem', { name: 'Drop table' }).click();
    await expect(dialog(page)).toBeVisible();
    let sent = false;
    page.on('request', (r) => { if (r.url().includes('action=table.drop')) sent = true; });
    // e.g. the browser's Back button while the question is open
    await go(page, routes.server(other));
    await expect(page.getByRole('main').getByRole('heading', { level: 1 })).toHaveText('MySQL');
    await expect(dialog(page)).toBeHidden();
    expect(sent).toBe(false);
  });

  test('menus and messages can be used in a dialog, at their place in the window', async ({ page, conn }) => {
    await go(page, routes.db(conn, db.name));
    await page.getByRole('main').getByRole('checkbox', { name: 'Select t_a' }).click();
    await page.getByRole('main').getByRole('button', { name: 'Optimize' }).click();
    const result = dialog(page).getByRole('gridcell').first();
    await result.click({ button: 'right' });
    const box = await result.boundingBox();
    const menu = await page.getByRole('menu').boundingBox();
    expect(menu.x).toBeGreaterThan(box.x);
    expect(menu.x).toBeLessThan(box.x + box.width);
    await page.keyboard.press('Escape'); // closes the menu, not the dialog
    await expect(page.getByRole('menu')).toHaveCount(0);
    await expect(result).toBeVisible();
    await result.click({ button: 'right' });
    await page.getByRole('menuitem', { name: /^Copy/ }).first().click();
    await expect(dialog(page).getByRole('status')).toHaveText(/copied/i);
    await expect(toasts(page)).toBeInViewport({ ratio: 1 });
    await toasts(page).hover(); // stays while the pointer is on it
    await page.keyboard.press('Escape');
    await expect(page.locator('dialog')).toHaveCount(0);
    await toasts(page).getByRole('button', { name: 'Close' }).click();
    await expect(toasts(page)).toHaveCount(0);
  });

  test('a form is sent once, and closing it meanwhile does not hide the result', async ({ page, conn }) => {
    await go(page, routes.table(conn, db.name, null, 't_b', 'insert'));
    let sent = 0;
    let answer;
    const held = new Promise((resolve) => { answer = resolve; });
    await page.route(/action=table\.insert/, async (route) => { sent++; await held; await route.continue(); });
    const id = dialog(page).getByRole('textbox', { name: 'id' });
    await id.fill('7');
    await id.press('Enter');
    await id.press('Enter');
    await dialog(page).getByRole('button', { name: 'Cancel' }).click();
    await expect(page.locator('dialog[open]')).toHaveCount(0);
    const inserted = waitForApi(page, 'table.insert');
    answer();
    await inserted;
    await expect(cell(page, 0, 'id')).toHaveText('7');
    expect(sent).toBe(1);
  });

  test('the discard question closes when the row form was saved meanwhile', async ({ page, conn }) => {
    await page.evaluate(() => localStorage.setItem('ldb.browse.editMode', '"immediate"'));
    await openTable(page, conn, db.name, null, 't_a');
    let answer;
    const held = new Promise((resolve) => { answer = resolve; });
    await page.route(/action=table\.update/, async (route) => { await held; await route.continue(); });
    await cell(page, 0, 'name').click({ button: 'right' });
    await page.getByRole('menuitem', { name: 'Edit row…' }).click();
    await dialog(page).getByRole('textbox', { name: 'name' }).fill('saved');
    await dialog(page).getByRole('button', { name: 'Save' }).click();
    await page.keyboard.press('Escape');
    await expect(page.locator('dialog[open]')).toHaveCount(2);
    answer();
    await expect(cell(page, 0, 'name')).toHaveText('saved');
    await expect(page.locator('dialog[open]')).toHaveCount(0);
  });

  test('palette: a page that is still loading opens once, and one that fails leads back', async ({ page, conn }) => {
    let answer;
    let held = null;
    await page.route(/action=db\.list/, async (route) => {
      await held;
      await route.fulfill({ status: 500, json: { ok: false, error: { code: 'db', message: 'list failed' } } });
    });
    await page.reload(); // nothing cached
    await page.getByRole('button', { name: 'Search or jump to…' }).click();
    const palette = page.getByRole('dialog', { name: 'Command palette' });
    const input = palette.getByRole('combobox');
    const entry = palette.getByRole('option', { name: /^Export database/ });
    await expect(palette.getByRole('option').first()).toBeVisible();
    await input.fill('no such entry');
    await input.press('ArrowDown');
    await expect(input).not.toHaveAttribute('aria-activedescendant');
    await input.fill('Export database');
    held = new Promise((resolve) => { answer = resolve; });
    await input.press('Enter');
    await input.press('Enter');
    await expect(entry).toHaveCount(0);
    answer();
    await expect(toasts(page)).toContainText('list failed');
    await expect(entry).toBeVisible();
    await expect(input).toHaveValue('Export database');
    await expect(palette.getByRole('button', { name: 'Back' })).toBeHidden();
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

  test('CSV import: another file gets its own table unless one was chosen; NULLs show in the preview', async ({ page, conn }) => {
    await go(page, routes.import(conn, { db: db.name }));
    const pick = (name, text) => page.locator('input[type=file]').setInputFiles({ name, mimeType: 'text/csv', buffer: Buffer.from(text) });
    const table = page.getByRole('combobox', { name: 'Target table' });
    const nulls = page.getByRole('region', { name: 'Preview and column mapping' }).locator('.badge-null');
    await pick('t_a.csv', 'id,name\n1,none\n2,\n');
    await expect(table).toHaveValue('t_a');
    const marker = page.getByRole('textbox', { name: /NULL/ });
    await marker.fill('none');
    await expect(nulls).toHaveCount(1);
    await expect(marker).toBeFocused();
    await page.getByRole('checkbox', { name: 'Empty fields become NULL' }).click();
    await expect(nulls).toHaveCount(2);
    await pick('t_b.csv', 'id\n1\n');
    await expect(table).toHaveValue('t_b');
    await table.selectOption('t_a');
    await pick('t_c.csv', 'id\n5\n');
    await expect(page.getByRole('cell', { name: '5', exact: true })).toBeVisible();
    await expect(table).toHaveValue('t_a');
  });

  test('CSV import with "Empty the table first": started once, for the table asked about, never after the page was left', async ({ page, conn }) => {
    let answer;
    let held;
    let asked = 0;
    const hold = () => { held = new Promise((resolve) => { answer = resolve; }); };
    await page.route(/action=table\.browse/, async (route) => { asked++; await held; await route.continue(); });
    let sent = null;
    await page.route(/action=import\.upload/, (route) => { sent = route.request().postData(); return route.fulfill({ status: 400, json: { ok: false, error: { code: 'db', message: 'stop' } } }); });
    await go(page, routes.import(conn, { db: db.name }));
    const table = page.getByRole('combobox', { name: 'Target table' });
    const start = async () => {
      await page.locator('input[type=file]').setInputFiles({ name: 't_a.csv', mimeType: 'text/csv', buffer: Buffer.from('id,name\n1,x\n') });
      await expect(table).toHaveValue('t_a');
      await page.getByRole('checkbox', { name: 'Empty the table first' }).check();
      hold();
      await page.getByRole('button', { name: 'Import', exact: true }).evaluate((button) => { button.click(); button.click(); });
      await expect.poll(() => asked).toBeGreaterThan(0);
    };
    await start();
    await table.selectOption('no_key');
    answer();
    await expect(dialog(page)).toContainText('t_a');
    await dialog(page).getByRole('button', { name: 'Replace rows' }).click();
    await expect(toasts(page)).toContainText('stop');
    await expect(page.locator('dialog[open]')).toHaveCount(0);
    expect(asked).toBe(1);
    expect(sent).toMatch(/name="table"\r\n\r\nt_a\r\n/);

    asked = 0;
    sent = null;
    await go(page, routes.server(conn));
    await go(page, routes.import(conn, { db: db.name }));
    await start();
    const answered = waitForApi(page, 'table.browse');
    await go(page, routes.server(conn));
    answer();
    await answered;
    await page.evaluate(() => new Promise((resolve) => { setTimeout(resolve); }));
    await expect(page.locator('dialog[open]')).toHaveCount(0);
    expect(sent).toBeNull();
  });

  test('export: the query is the one in the field, also right after typing', async ({ page, conn }) => {
    await go(page, `#/c/${conn}/export?db=${db.name}`);
    await page.getByRole('radio', { name: 'Query' }).click();
    await page.getByRole('main').getByRole('textbox', { name: 'Query' }).fill('SELECT 1');
    await page.route(/action=export\.check/, (route) => route.fulfill({ status: 400, json: { ok: false, error: { code: 'db', message: 'stop' } } }));
    const check = page.waitForRequest(/action=export\.check/);
    await page.evaluate(() => { // both within the same moment
      const field = document.querySelector('main textarea');
      field.value = 'SELECT 2';
      field.dispatchEvent(new Event('input', { bubbles: true }));
      [...document.querySelectorAll('main button')].find((b) => b.textContent.trim() === 'Export').click();
    });
    expect((await check).postDataJSON().query).toBe('SELECT 2');
  });

  test('ER diagram: relations by keyboard, routes after a quick drop, full cards after an edit with keys only', async ({ page, conn }) => {
    await go(page, `#/c/${conn}/db/${db.name}/erd`);
    const card = (name) => page.locator(`.erd-t[data-name="${name}"]`);
    await card('parent').getByRole('button').first().focus();
    await page.keyboard.press('Shift+R');
    await expect(page.locator('.erd-e').last()).toBeFocused();
    const settled = await card('kid_1').evaluate(async (el) => {
      const r = el.getBoundingClientRect();
      const fire = (type, dy) => el.dispatchEvent(new PointerEvent(type, { bubbles: true, pointerId: 7, pointerType: 'mouse', button: 0, clientX: r.left + 20, clientY: r.top + 10 + dy }));
      const lines = () => [...document.querySelectorAll('.erd-edge')].map((x) => x.getAttribute('d')).join();
      fire('pointerdown', 0);
      fire('pointermove', 40);
      fire('pointerup', 40);
      const dropped = lines();
      await new Promise((resolve) => { requestAnimationFrame(() => requestAnimationFrame(resolve)); });
      return lines() === dropped;
    });
    expect(settled).toBe(true);
    await page.getByRole('button', { name: 'Auto-arrange' }).click();

    const keysOnly = page.getByRole('button', { name: 'Keys only' });
    await keysOnly.click();
    await card('kid_1').getByRole('button').first().focus();
    await page.keyboard.press('Enter');
    await page.getByRole('menuitem', { name: 'Rename table' }).click();
    await dialog(page).getByRole('textbox').fill('kid_9');
    await page.keyboard.press('Enter');
    await expect(card('kid_9')).toBeVisible();
    await keysOnly.click();
    await expect(card('kid_9')).toContainText('d7');
    const overlapping = await page.locator('.erd-t').evaluateAll((cards) => {
      const boxes = cards.map((c) => c.getBoundingClientRect());
      return boxes.some((a, i) => boxes.slice(i + 1).some((b) => a.left < b.right && b.left < a.right && a.top < b.bottom && b.top < a.bottom));
    });
    expect(overlapping).toBe(false);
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

  test('privileges: the anonymous account opens and can be dropped', async ({ page }) => {
    const host = uniqueName('anon').replaceAll('_', '-');
    const api = await LdbApi.open('mariadb');
    try {
      await api.sql(`CREATE USER ''@'${host}'`);
      const conn = await loginApi(page, 'mariadb');
      await go(page, `#/c/${conn}/server/users`);
      const account = page.getByRole('main').getByRole('button', { name: `@${host}` });
      await account.first().click();
      await page.getByRole('main').getByRole('button', { name: 'Drop user' }).click();
      await dialog(page).getByRole('textbox').fill(`@${host}`);
      await dialog(page).getByRole('button', { name: 'Drop user' }).click();
      await expect(account).toHaveCount(0);
    } finally {
      await api.sql(`DROP USER IF EXISTS ''@'${host}'`);
      await api.close();
    }
  });

  test('privileges: a sequence is granted as a sequence, and the raw grants are those of the chosen database', async ({ page }) => {
    const pg = await LdbApi.open('pgsql');
    const [name, role] = [uniqueName(), uniqueName('ldb_e2e_role')];
    try {
      await pg.createDatabase(name);
      await pg.sql(`CREATE SEQUENCE seq_x; CREATE TABLE raw_x (id int); CREATE ROLE ${role}; GRANT SELECT ON raw_x TO ${role}`, name);
      const conn = await loginApi(page, 'pgsql');
      await go(page, `#/c/${conn}/server/users`);
      await page.getByRole('main').getByText(role, { exact: true }).first().click();
      await page.getByRole('tab', { name: /^Raw/ }).click();
      const panel = page.getByRole('tabpanel').last();
      await panel.getByRole('combobox', { name: 'Database' }).selectOption(DEMO_DB);
      await expect(panel).not.toContainText('raw_x');
      await panel.getByRole('combobox', { name: 'Database' }).selectOption(name);
      await expect(panel).toContainText('raw_x');
      await page.getByRole('tab', { name: /^Tables/ }).click();
      await panel.getByRole('table', { name: 'Sequences' }).getByRole('checkbox', { name: /^USAGE/ }).click();
      await page.getByRole('button', { name: 'Review' }).click();
      await expect(dialog(page)).toContainText('ON SEQUENCE');
    } finally {
      await pg.dropDatabase(name);
      await pg.sql(`DROP ROLE IF EXISTS ${role}`);
      await pg.close();
    }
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
