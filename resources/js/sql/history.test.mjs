import { test } from 'node:test';
import assert from 'node:assert/strict';
import { normalizeSql, summarizeRows, makeEntry, percentile, runStats, groupHistory } from './history.js';

test('normalizeSql collapses whitespace and case but keeps literals distinct', () => {
  assert.equal(normalizeSql('  SELECT *\n FROM  t ;'), 'select * from t');
  assert.notEqual(normalizeSql("select 'A'"), normalizeSql("select 'B'"));
  assert.notEqual(normalizeSql("select 'A'"), normalizeSql("select 'a'"));
  for (const [a, b] of [["SELECT 'a\\' B'", "SELECT 'a\\' b'"], ['SELECT $$A$$', 'SELECT $$a$$'], ["/* don't */ SELECT 'A'", "/* don't */ SELECT 'a'"]]) {
    assert.notEqual(normalizeSql(a), normalizeSql(b));
  }
  assert.equal(normalizeSql("SELECT  'it''s  A'"), "select 'it''s  A'");
});

test('summarizeRows prefers returned rows, else affected, else null', () => {
  assert.deepEqual(summarizeRows([{ is_result_set: true, rows: [1, 2] }, { affected: 5 }]), { rows: 2, kind: 'returned' });
  assert.deepEqual(summarizeRows([{ affected: 3 }, { affected: 4 }]), { rows: 7, kind: 'affected' });
  assert.equal(summarizeRows([{ error: 'x' }]), null);
  assert.equal(summarizeRows(undefined), null);
});

test('summarizeRows counts further result sets of a statement (CALL with several SELECTs)', () => {
  const call = { is_result_set: true, rows: [1], more_results: [{ is_result_set: true, rows: [1, 2] }, { is_result_set: false, affected: 0 }] };
  assert.deepEqual(summarizeRows([call]), { rows: 3, kind: 'returned' });
  assert.deepEqual(summarizeRows([{ is_result_set: false, affected: 1, more_results: [{ is_result_set: false, affected: 2 }] }]), { rows: 3, kind: 'affected' });
});

test('makeEntry stores timing, rows and timestamp', () => {
  const e = makeEntry({ sql: 'select 1', db: 'a', ok: true, ms: 12.6, items: [{ is_result_set: true, rows: [1] }], now: 5 });
  assert.deepEqual(e, { sql: 'select 1', db: 'a', ok: true, ms: 13, at: 5, rows: 1, kind: 'returned' });
  assert.equal('rows' in makeEntry({ sql: 'x', ok: false, ms: 1, items: [] }), false);
});

test('percentile uses nearest rank', () => {
  assert.equal(percentile([], 95), null);
  assert.equal(percentile([5], 95), 5);
  const v = Array.from({ length: 20 }, (_, i) => i + 1);
  assert.equal(percentile(v, 95), 19);
  assert.equal(percentile([3, 1, 2], 50), 2);
});

test('runStats skips failed and untimed runs for avg/p95', () => {
  const s = runStats([{ ms: 10, ok: true }, { ms: 30 }, { ms: 999, ok: false }, {}]);
  assert.equal(s.runs, 4);
  assert.equal(s.timed, 2);
  assert.equal(s.avg, 20);
  assert.equal(s.p95, 30);
  assert.deepEqual(runStats([]), { runs: 0, timed: 0, avg: null, p95: null });
});

test('groupHistory merges equivalent statements, newest represents the group, old entries work', () => {
  const list = [
    { sql: 'SELECT  1', db: 'a', ok: true, ms: 10, at: 3 },
    { sql: 'select 2', db: 'a', ok: true, ms: 5, at: 2 },
    { sql: 'select 1', db: 'a', ok: true, ms: 30, at: 1 },
    { sql: 'select 1', db: 'b', ok: true, ms: 1, at: 0 },
    null,
  ];
  const g = groupHistory(list);
  assert.equal(g.length, 3);
  assert.equal(g[0].entry.at, 3);
  assert.equal(g[0].stats.runs, 2);
  assert.equal(g[0].stats.avg, 20);
  assert.equal(g[1].stats.runs, 1);
});
