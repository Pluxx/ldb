import { test } from 'node:test';
import assert from 'node:assert/strict';

globalThis.document = { documentElement: { getAttribute: () => null } }; // the store reads the default theme
const { setTransport } = await import('../api.js');
const { TreeData, treeKey } = await import('./_tree-data.js');

const ok = (data) => ({ status: 200, body: { ok: true, data } });
const settled = () => new Promise((resolve) => { setImmediate(resolve); });

test('names with the separator keep their rows apart and are loaded again', async () => {
  assert.notEqual(treeKey('sc', 'a|b', 'c'), treeKey('sc', 'a', 'b|c'));
  const loaded = [];
  setTransport(async (action, { db }) => {
    if (action === 'db.objects') loaded.push(db);
    return ok(action === 'server.overview' ? { capabilities: {} } : []);
  });
  const data = new TreeData(() => {});
  await data.connect('pipes');
  data.reveal('a|b%7C');
  await settled();
  assert.deepEqual(loaded, ['a|b%7C']);
  data.refresh('a|b%7C');
  assert.equal(data.stale.size, 0, 'marked and requested again');
  assert.equal(data.expanded.size, 1);
});

test('of overlapping database lists the newest wins, also when an older one fails later', async () => {
  const answers = [];
  setTransport((action) => (action === 'db.list' ? new Promise((resolve, reject) => { answers.push({ resolve, reject }); }) : Promise.resolve(ok({ capabilities: {} }))));
  const data = new TreeData(() => {});
  await data.connect('overlap');
  const loads = [data.loadDatabases(true), data.loadDatabases(true)];
  answers[1].resolve(ok([{ name: 'new' }]));
  await settled();
  answers[0].reject(new Error('late'));
  await Promise.all(loads);
  assert.deepEqual(data.databases, [{ name: 'new' }]);
  await data.loadDatabases(false);
  assert.equal(answers.length, 2, 'the newer list stays cached');
});
