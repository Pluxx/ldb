import { test } from 'node:test';
import assert from 'node:assert/strict';
import { dayKey, daysBetween, historyKey, normalize, addSnapshot, shrink, series, growth, record, sparkPoints, MAX_DAYS } from './_insights-growth.js';

const day = (offset) => {
  const d = new Date(Date.UTC(2026, 0, 1) + offset * 86400000);
  return d.toISOString().slice(0, 10);
};
const tbl = (name, rows, bytes) => ({ name, rows, bytes });

test('dayKey / daysBetween / historyKey', () => {
  assert.equal(dayKey(new Date(2026, 1, 3, 23, 59)), '2026-02-03');
  assert.equal(daysBetween('2026-02-27', '2026-03-02'), 3);
  assert.equal(daysBetween('2026-03-29', '2026-03-30'), 1); // DST does not matter
  assert.equal(historyKey('db1:3306', 'shop'), 'insights.growth.db1:3306|shop');
  assert.equal(historyKey('pg', 'app', 'public'), 'insights.growth.pg|app@public');
});

test('normalize drops garbage', () => {
  assert.deepEqual(normalize(null), { v: 1, names: [], days: [] });
  assert.deepEqual(normalize({ v: 2 }), { v: 1, names: [], days: [] });
  const h = normalize({ v: 1, names: ['a'], days: [{ d: '2026-01-02', r: [1], b: [2] }, { d: 'bad', r: [], b: [] }, { d: '2026-01-01', r: [3], b: [4] }] });
  assert.deepEqual(h.days.map((x) => x.d), ['2026-01-01', '2026-01-02']);
});

test('addSnapshot adds, replaces the same day and encodes compactly', () => {
  let h = addSnapshot(null, day(0), [tbl('a', 10, 1000), tbl('b', 1, 100)]);
  h = addSnapshot(h, day(1), [tbl('a', 20, 2000), tbl('c', 5, 500)]);
  h = addSnapshot(h, day(1), [tbl('a', 25, 2500), tbl('c', 5, 500)]); // same day → replaced
  assert.equal(h.days.length, 2);
  assert.deepEqual(series(h, 'a'), [{ d: day(0), rows: 10, bytes: 1000 }, { d: day(1), rows: 25, bytes: 2500 }]);
  assert.deepEqual(series(h, 'b'), [{ d: day(0), rows: 1, bytes: 100 }]);
  assert.deepEqual(series(h, 'nope'), []);
  // round trip through JSON (localStorage)
  assert.deepEqual(series(JSON.parse(JSON.stringify(h)), 'c'), [{ d: day(1), rows: 5, bytes: 500 }]);
});

test('addSnapshot prunes days older than the cap and unused names', () => {
  let h = null;
  for (let i = 0; i < 100; i++) h = addSnapshot(h, day(i), [tbl(i < 50 ? 'old' : 'new', i, i * 10)]);
  assert.equal(h.days.length, MAX_DAYS);
  assert.equal(h.days[0].d, day(10));
  h = addSnapshot(h, day(200), [tbl('new', 1, 1)]);
  assert.equal(h.days.length, 1, 'a long gap drops everything older than 90 days');
  assert.deepEqual(h.names, ['new']);
});

test('addSnapshot keeps the largest tables only', () => {
  const tables = Array.from({ length: 10 }, (_, i) => tbl(`t${i}`, i, i * 100));
  const h = addSnapshot(null, day(0), tables, { maxTables: 3 });
  assert.deepEqual([...h.names].sort(), ['t7', 't8', 't9']);
});

test('growth over 7 and 30 days', () => {
  let h = null;
  h = addSnapshot(h, day(0), [tbl('a', 100, 1000)]);
  h = addSnapshot(h, day(25), [tbl('a', 150, 1500)]);
  h = addSnapshot(h, day(28), [tbl('a', 180, 1800)]);
  h = addSnapshot(h, day(30), [tbl('a', 200, 2000)]);
  const pts = series(h, 'a');
  const g7 = growth(pts, 7);
  assert.equal(g7.from, day(25));
  assert.ok(Math.abs(g7.pct - 33.333) < 0.01);
  assert.equal(g7.span, 5);
  assert.equal(growth(pts, 30).pct, 100);
  assert.equal(growth(pts, 30, 'rows').pct, 100);
  assert.equal(growth(pts.slice(0, 1), 7), null, 'needs two snapshots');
  assert.equal(growth([{ d: day(0), bytes: 0 }, { d: day(1), bytes: 10 }], 7), null, 'base 0');
  assert.equal(growth([{ d: day(0), bytes: 10 }, { d: day(9), bytes: 20 }], 7), null, 'nothing inside the window');
});

test('record stores, shrinks on quota errors and never throws', () => {
  const mem = new Map();
  const ok = { get: (k, fb) => (mem.has(k) ? JSON.parse(mem.get(k)) : fb), set: (k, v) => { mem.set(k, JSON.stringify(v)); return true; } };
  record(ok, 'k', day(0), [tbl('a', 1, 10)]);
  record(ok, 'k', day(1), [tbl('a', 2, 20)]);
  assert.equal(ok.get('k').days.length, 2);

  let calls = 0;
  const tight = { get: ok.get, set: (k, v) => { calls++; if (v.days.length > 1) return false; mem.set(k, JSON.stringify(v)); return true; } };
  const h = record(tight, 'k', day(2), [tbl('a', 3, 30)]);
  assert.equal(h.days.length, 1);
  assert.equal(h.days[0].d, day(2), 'the newest day survives');
  assert.ok(calls >= 2);

  const broken = { get: () => { throw new Error('x'); }, set: () => { throw new Error('quota'); } };
  assert.throws(() => record(broken, 'k', day(0), []), /x/, 'get errors are the caller\'s wrapper\'s job');
  const throwingSet = { get: () => null, set: () => { throw new Error('quota'); } };
  assert.doesNotThrow(() => record(throwingSet, 'k', day(0), [tbl('a', 1, 1)]));
});

test('shrink keeps the newest half', () => {
  let h = null;
  for (let i = 0; i < 6; i++) h = addSnapshot(h, day(i), [tbl('a', i, i)]);
  assert.deepEqual(shrink(h).days.map((x) => x.d), [day(3), day(4), day(5)]);
  assert.deepEqual(shrink(addSnapshot(null, day(0), [tbl('a', 1, 1)])).days, []);
});

test('sparkPoints', () => {
  assert.equal(sparkPoints([1], 60, 20), '');
  assert.equal(sparkPoints([0, 10], 10, 10, 0), '0.0,10.0 10.0,0.0');
  assert.equal(sparkPoints([5, 5, 5], 10, 10, 0), '0.0,5.0 5.0,5.0 10.0,5.0');
});
