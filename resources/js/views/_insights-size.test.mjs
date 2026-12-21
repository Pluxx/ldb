import { test } from 'node:test';
import assert from 'node:assert/strict';
import { breakdown, segments } from './_insights-size.js';

const t = (name, data, index, free, rows = 1) => ({ name, type: 'table', rows, data_size: data, index_size: index, free_size: free });

test('breakdown sorts by total, computes shares and totals, ignores views', () => {
  const b = breakdown([t('small', 10, 0, null), t('big', 600, 300, 100, 5), { name: 'v', type: 'view', data_size: null }, t('mid', 200, 50, 0)], 20);
  assert.deepEqual(b.items.map((x) => x.name), ['big', 'mid', 'small']);
  assert.equal(b.totals.total, 1260);
  assert.equal(b.totals.count, 3);
  assert.equal(b.totals.rows, 7);
  assert.equal(b.items[0].total, 1000);
  assert.ok(Math.abs(b.items[0].share - (1000 / 1260) * 100) < 1e-9);
  assert.equal(b.others, null);
  assert.equal(b.max, 1000);
  assert.equal(b.hasFree, true);
  assert.equal(b.hasSizes, true);
});

test('breakdown folds everything after the top N into others', () => {
  const list = Array.from({ length: 25 }, (_, i) => t(`t${String(i).padStart(2, '0')}`, (25 - i) * 10, 0, null));
  const b = breakdown(list, 20);
  assert.equal(b.items.length, 20);
  assert.equal(b.others.count, 5);
  assert.equal(b.others.total, 50 + 40 + 30 + 20 + 10);
  assert.equal(b.hasFree, false);
  // one table more than N: shown instead of a lone "others" row
  assert.equal(breakdown(list.slice(0, 21), 20).items.length, 21);
  assert.equal(breakdown(list.slice(0, 21), 20).others, null);
});

test('breakdown without sizes', () => {
  const b = breakdown([{ name: 'a', type: 'table', rows: null, data_size: null, index_size: null }]);
  assert.equal(b.hasSizes, false);
  assert.equal(b.items[0].share, 0);
  assert.equal(b.items[0].rows, null);
  assert.deepEqual(segments(b.items[0], b.max), { data: 0, index: 0, free: 0 });
});

test('segments are relative to the largest bar', () => {
  assert.deepEqual(segments({ data: 50, index: 25, free: 25 }, 200), { data: 25, index: 12.5, free: 12.5 });
});
