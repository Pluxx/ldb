import { test } from 'node:test';
import assert from 'node:assert/strict';
import { loadRecent, loadPinned, recordRecent, togglePin, withRecent, withToggledPin, isPinned, forget, MAX_RECENT, normalizeRef } from './pins.js';

const fakeStorage = (init = {}) => {
  const m = new Map(Object.entries(init));
  return { get: (k, f = null) => (m.has(k) ? m.get(k) : f), set: (k, v) => { m.set(k, v); return true; }, m };
};

test('normalizeRef rejects junk and strips extra fields', () => {
  assert.equal(normalizeRef(null), null);
  assert.equal(normalizeRef({ db: 'a' }), null);
  assert.deepEqual(normalizeRef({ db: 'a', name: 'b', rows: [1] }), { db: 'a', name: 'b' });
  assert.deepEqual(normalizeRef({ db: 'a', schema: 's', name: 'b' }), { db: 'a', schema: 's', name: 'b' });
});

test('withRecent moves to front, de-duplicates and caps', () => {
  let l = [];
  for (let i = 0; i < 20; i++) l = withRecent(l, { db: 'd', name: `t${i}` });
  assert.equal(l.length, MAX_RECENT);
  assert.equal(l[0].name, 't19');
  l = withRecent(l, { db: 'd', name: 't10' });
  assert.equal(l[0].name, 't10');
  assert.equal(l.filter((x) => x.name === 't10').length, 1);
  assert.equal(withRecent(l, { nope: 1 }), l);
});

test('recordRecent persists per server hint', () => {
  const s = fakeStorage();
  recordRecent(s, 'mysql', { db: 'a', name: 'x' });
  recordRecent(s, 'pgsql', { db: 'b', name: 'y' });
  recordRecent(s, 'mysql', { db: 'a', name: 'z' });
  assert.deepEqual(loadRecent(s, 'mysql').map((x) => x.name), ['z', 'x']);
  assert.deepEqual(loadRecent(s, 'pgsql').map((x) => x.name), ['y']);
});

test('togglePin adds then removes, same name in other schema is distinct', () => {
  const s = fakeStorage();
  assert.equal(togglePin(s, 'h', { db: 'a', name: 'x' }).pinned, true);
  assert.equal(togglePin(s, 'h', { db: 'a', schema: 'p', name: 'x' }).pinned, true);
  assert.equal(loadPinned(s, 'h').length, 2);
  assert.equal(togglePin(s, 'h', { db: 'a', name: 'x' }).pinned, false);
  assert.deepEqual(loadPinned(s, 'h'), [{ db: 'a', schema: 'p', name: 'x' }]);
  assert.equal(isPinned(loadPinned(s, 'h'), { db: 'a', schema: 'p', name: 'x' }), true);
});

test('withToggledPin caps the list, dropping the oldest', () => {
  let l = [];
  for (let i = 0; i < 5; i++) l = withToggledPin(l, { db: 'd', name: `t${i}` }, 3);
  assert.deepEqual(l.map((x) => x.name), ['t2', 't3', 't4']);
});

test('corrupt storage yields empty lists; forget removes from both', () => {
  const s = fakeStorage({ 'recent.h': 'oops', 'pins.h': [{ db: 1 }, { db: 'a', name: 'x' }, { db: 'a', name: 'x' }] });
  assert.deepEqual(loadRecent(s, 'h'), []);
  assert.equal(loadPinned(s, 'h').length, 1);
  recordRecent(s, 'h', { db: 'a', name: 'x' });
  forget(s, 'h', { db: 'a', name: 'x' });
  assert.deepEqual(loadRecent(s, 'h'), []);
  assert.deepEqual(loadPinned(s, 'h'), []);
});
