// Run: node --test resources/js/ui/theme.test.mjs   (not bundled: nothing imports this file)
import { test } from 'node:test';
import assert from 'node:assert/strict';

/** Browser parts the module uses; a fade changes the page only once the test starts it. */
const dataset = {};
const fades = [];
const media = { matches: false, addEventListener() {} };
globalThis.window = { matchMedia: () => media };
globalThis.document = {
  documentElement: { dataset, getAttribute: () => null },
  startViewTransition(update) {
    fades.push(update);
    return { ready: Promise.resolve(), finished: new Promise(() => {}) };
  },
};
const { initTheme, setTheme } = await import('./theme.js');

test('the last choice wins while a fade has not started yet', () => {
  setTheme('light');
  initTheme();
  setTheme('dark');
  setTheme('light');
  fades.forEach((update) => update());
  assert.equal(dataset.theme, 'light');
});
