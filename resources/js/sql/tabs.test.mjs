import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mergeTabs, migrateSharedTabs, readTabs, tabsKey } from './tabs.js';

const tab = (id, sql = id) => ({ id, title: id, sql, db: null, schema: null });
const texts = (tabs) => tabs.map((x) => `${x.id}=${x.sql}`);
const copy = (tabs) => structuredClone(tabs);

test('readTabs: an id used twice is replaced, texts and unique ids stay', () => {
  const tabs = readTabs({ tabs: [tab('q-1', 'a'), tab('q-2', 'b'), tab('q-2', 'c'), null] });
  assert.deepEqual(tabs.map((x) => x.sql), ['a', 'b', 'c']);
  assert.deepEqual(tabs.slice(0, 2).map((x) => x.id), ['q-1', 'q-2']);
  assert.equal(new Set(tabs.map((x) => x.id)).size, 3);
  assert.deepEqual(readTabs('broken'), []);
});

test('mergeTabs: both windows keep what they opened, changed and closed', () => {
  const base = [tab('a'), tab('b'), tab('c'), tab('d')];
  const mine = [tab('a', 'here'), tab('b'), tab('d'), tab('new-here')]; // closed c
  const stored = [tab('a'), tab('b', 'there'), tab('c'), tab('new-there')]; // closed d
  const shown = mine[1];
  const merged = mergeTabs(base, mine, stored);
  assert.deepEqual(texts(merged), ['a=here', 'b=there', 'new-here=new-here', 'new-there=new-there']);
  assert.equal(merged[1], shown);
});

test('mergeTabs: a tab closed elsewhere stays when it was edited or is shown here', () => {
  const base = [tab('a'), tab('b'), tab('c')];
  const mine = copy(base);
  mine[0].sql = 'typed here';
  assert.deepEqual(texts(mergeTabs(base, mine, [tab('c')], 'b')), ['a=typed here', 'b=b', 'c=c']);
});

test('mergeTabs: a closed tab that is opened again (undo) returns in the other window', () => {
  const closed = [tab('a')];
  assert.deepEqual(texts(mergeTabs(closed, copy(closed), [tab('a'), tab('b')])), ['a=a', 'b=b']);
});

test('tabsKey: SQLite files of the same name in different folders do not share tabs', () => {
  const [a, b] = ['1f', '2e'].map((id) => tabsKey({ driver: 'sqlite', server: 'app.sqlite', file_id: id }));
  assert.notEqual(a, b);
});

test('migrateSharedTabs: every connected server without a list gets the old one, once', () => {
  const data = new Map([['sql.tabs', { tabs: [tab('q-1')] }], ['sql.tabs.mysql:b', { tabs: [tab('own')] }]]);
  const storage = { get: (k, f) => data.get(k) ?? f, set: (k, v) => !!data.set(k, v), remove: (k) => data.delete(k) };
  const keys = ['a', 'b'].map((server) => tabsKey({ driver: 'mysql', server }));
  migrateSharedTabs(storage, keys);
  assert.equal(data.has('sql.tabs'), false);
  assert.equal(data.get(keys[0]).tabs[0].id, 'q-1');
  assert.equal(data.get(keys[1]).tabs[0].id, 'own');
});

test('migrateSharedTabs: nothing is removed when the browser refuses to store', () => {
  const removed = [];
  migrateSharedTabs({ get: (k) => (k === 'sql.tabs' ? { tabs: [] } : null), set: () => false, remove: (k) => removed.push(k) }, ['sql.tabs.x:y']);
  assert.deepEqual(removed, []);
});
