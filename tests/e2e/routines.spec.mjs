// Routine and trigger editor: header and form follow the type and the table, scripts of existing objects, Ctrl+S.
import { test, expect, testDatabase, loginApi, go, dialog, clipboardText } from './fixtures.mjs';

const db = testDatabase(test, {
  preset: 'mysql',
  setupSql: `
    CREATE TABLE one (id INT); CREATE TABLE two (id INT);
    CREATE TRIGGER first_one BEFORE INSERT ON one FOR EACH ROW SET NEW.id = 1;
    CREATE PROCEDURE p_old() SELECT 1;`,
});
const main = (page) => page.getByRole('main');

test.describe('routine editor @desktop-only', () => {
  test('the heading follows the type; Ctrl+S does nothing behind a dialog and opens one review', async ({ page }) => {
    const conn = await loginApi(page, 'mysql');
    await go(page, `#/c/${conn}/db/${db.name}/routine?new=procedure`);
    await main(page).getByLabel('Name', { exact: true }).fill('p_new');
    await main(page).getByLabel('Type', { exact: true }).selectOption('FUNCTION');
    await expect(main(page).getByRole('heading', { level: 1 })).toContainText('New function');

    await go(page, `#/c/${conn}/db/${db.name}/routine/p_old?type=procedure`);
    await dialog(page).getByRole('button', { name: 'Discard' }).click();
    await expect(main(page).getByRole('heading', { level: 1 })).toContainText('p_old');
    await main(page).getByRole('button', { name: 'Drop' }).click();
    await expect(dialog(page)).toBeVisible();
    const saves = [];
    page.on('request', (r) => { if (r.url().includes('routine.save')) saves.push(r.url()); });
    await page.keyboard.press('Control+s');
    await dialog(page).getByRole('button', { name: 'Cancel' }).click();
    await expect(page.locator('dialog[open]')).toHaveCount(0);
    expect(saves).toHaveLength(0);
    await page.keyboard.press('Control+s');
    await page.keyboard.press('Control+s');
    await expect(dialog(page)).toContainText('CREATE');
    expect(saves).toHaveLength(1);
  });

  test('Copy as SQL of an existing procedure replaces it', async ({ page }) => {
    const conn = await loginApi(page, 'mysql');
    await go(page, `#/c/${conn}/db/${db.name}/routine/p_old?type=procedure`);
    await main(page).getByRole('button', { name: 'Copy as SQL' }).click();
    await expect.poll(() => clipboardText(page)).toMatch(/DROP PROCEDURE[^]*CREATE/);
  });

  test('trigger: another table offers its own triggers for the order', async ({ page }) => {
    const conn = await loginApi(page, 'mysql');
    await go(page, `#/c/${conn}/db/${db.name}/trigger?new=1`);
    const table = main(page).getByLabel('Table', { exact: true });
    await table.selectOption('one');
    await main(page).getByRole('combobox').filter({ has: page.locator('option[value="first_one"]') }).selectOption('first_one');
    await table.focus();
    await table.selectOption('two');
    await expect(main(page).locator('option[value="first_one"]')).toHaveCount(0);
    await expect(table).toBeFocused();
  });
});
