import { test } from 'node:test';
import assert from 'node:assert/strict';
import { shouldAutoProfile, barPercent, relativeWidths, levelTone, bucketEdges, fractionDigits, dateSpanNeedsTime, newRunId, AUTO_PROFILE_MAX_ROWS } from './_table-stats-math.js';

test('shouldAutoProfile: small base tables only', () => {
  assert.equal(shouldAutoProfile({ rows: { estimate: 50, exact: 50 }, size: { data: 16384, index: 0 } }), true);
  assert.equal(shouldAutoProfile({ rows: { estimate: 0, exact: null }, size: { data: 8192 } }), true);
  assert.equal(shouldAutoProfile({ rows: { estimate: AUTO_PROFILE_MAX_ROWS, exact: null }, size: {} }), false);
  assert.equal(shouldAutoProfile({ rows: { estimate: 1e6, exact: 5 }, size: {} }), true, 'exact count wins');
  assert.equal(shouldAutoProfile({ rows: { estimate: null, exact: null }, size: {} }), false, 'unknown = large');
  assert.equal(shouldAutoProfile({ rows: { estimate: 0 }, size: { data: 512 * 1024 * 1024 } }), false, 'big but never analyzed');
  assert.equal(shouldAutoProfile({ is_view: true }), false);
  assert.equal(shouldAutoProfile(null), false);
});

test('barPercent keeps tiny shares visible and clamps', () => {
  assert.equal(barPercent(0), 0);
  assert.equal(barPercent(null), 0);
  assert.equal(barPercent(0.0001), 1);
  assert.equal(barPercent(0.5), 50);
  assert.equal(barPercent(1.2), 100);
  assert.equal(barPercent(NaN), 0);
});

test('relativeWidths scales to the largest value', () => {
  assert.deepEqual(relativeWidths([10, 5, 0]), [100, 50, 0]);
  assert.deepEqual(relativeWidths([1000, 1]), [100, 1]);
  assert.deepEqual(relativeWidths([0, 0]), [0, 0]);
  assert.deepEqual(relativeWidths([]), []);
});

test('levelTone', () => {
  assert.equal(levelTone('danger'), 'danger');
  assert.equal(levelTone('warning'), 'warning');
  assert.equal(levelTone('ok'), 'success');
});

test('bucket edges for numbers and dates', () => {
  assert.deepEqual(bucketEdges({ from: 30, to: 39 }, 'number', 10), { from: 30, to: 39 });
  assert.deepEqual(bucketEdges({ from: 0.123456789, to: 0.2234 }, 'number', 0.1), { from: 0.12, to: 0.22 });
  const d = bucketEdges({ from: 0, to: 86400 }, 'date', 86400);
  assert.equal(d.from.toISOString(), '1970-01-01T00:00:00.000Z');
  assert.equal(d.to.toISOString(), '1970-01-02T00:00:00.000Z');
  assert.equal(fractionDigits(10), 0);
  assert.equal(fractionDigits(2.5), 1);
  assert.equal(fractionDigits(0.001), 4);
  assert.equal(fractionDigits(0), 0);
});

test('dateSpanNeedsTime', () => {
  assert.equal(dateSpanNeedsTime([{ from: 0, to: 3600 }, { from: 3600, to: 7200 }]), true);
  assert.equal(dateSpanNeedsTime([{ from: 0, to: 86400 * 30 }]), false);
  assert.equal(dateSpanNeedsTime([]), false);
});

test('newRunId matches the server pattern', () => {
  assert.match(newRunId(), /^[A-Za-z0-9_-]{8,64}$/);
  assert.notEqual(newRunId(), newRunId());
});
