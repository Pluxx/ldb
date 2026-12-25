// Run: node --test resources/js/ui/selstats.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { columnKind, selectionStats, formatNumber } from './selstats.js';

test('columnKind from the type, else from the values', () => {
  assert.equal(columnKind('int(11)'), 'number');
  assert.equal(columnKind('decimal(10,2)'), 'number');
  assert.equal(columnKind('double precision'), 'number');
  assert.equal(columnKind('datetime'), 'date');
  assert.equal(columnKind('timestamp with time zone'), 'date');
  assert.equal(columnKind('date'), 'date');
  assert.equal(columnKind('interval'), 'text');
  assert.equal(columnKind('longlong'), 'number'); // result sets of MySQL
  assert.equal(columnKind('longtext'), 'text');
  assert.equal(columnKind('varchar(20)'), 'text');
  assert.equal(columnKind('bit(1)'), 'text');
  assert.equal(columnKind('longlong'), 'number');
  assert.equal(columnKind('newdecimal'), 'number');
  assert.equal(columnKind('int8'), 'number');
  assert.equal(columnKind('longtext'), 'text');
  assert.equal(columnKind('timestamptz'), 'date');
  assert.equal(columnKind('boolean'), 'text');
  assert.equal(columnKind(undefined, [1, null, 2.5]), 'number');
  assert.equal(columnKind('', ['2024-01-02', '2024-01-03 10:00:00']), 'date');
  assert.equal(columnKind(null, ['a', 1]), 'text');
  assert.equal(columnKind(null, [null]), 'text');
});

test('numeric stats are exact for decimal strings', () => {
  const s = selectionStats(['0.1', '0.2', null, '10'], 'number');
  assert.equal(s.count, 4);
  assert.equal(s.nonNull, 3);
  assert.equal(s.numeric, 3);
  assert.equal(s.sum, '10.3');
  assert.ok(Math.abs(s.avg - 10.3 / 3) < 1e-12);
  assert.equal(s.min, '0.1');
  assert.equal(s.max, '10');
});

test('numeric stats: big integers, negatives, mixed numbers', () => {
  const s = selectionStats(['9007199254740993', '1', -3], 'number');
  assert.equal(s.sum, '9007199254740991');
  assert.equal(s.min, -3);
  assert.equal(s.max, '9007199254740993');
  const neg = selectionStats(['-0.5', '0.25'], 'number');
  assert.equal(neg.sum, '-0.25');
  const zero = selectionStats(['-0.5', '0.5'], 'number');
  assert.equal(zero.sum, '0');
});

test('numeric stats fall back to floats and skip non-numbers', () => {
  const s = selectionStats([1e-7, 2, 'NaN', ''], 'number');
  assert.equal(s.nonNull, 4);
  assert.equal(s.numeric, 2);
  assert.equal(typeof s.sum, 'number');
  assert.equal(s.min, 1e-7);
  const none = selectionStats(['x', null], 'number');
  assert.equal(none.numeric, 0);
  assert.equal(none.sum, undefined);
});

test('date stats: min / max only', () => {
  const s = selectionStats(['2024-03-01 10:00:00', null, '2023-12-31 23:59:59', '2024-03-01 09:00:00'], 'date');
  assert.equal(s.min, '2023-12-31 23:59:59');
  assert.equal(s.max, '2024-03-01 10:00:00');
  assert.equal(s.sum, undefined);
  assert.equal(s.nonNull, 3);
});

test('text stats: counts only', () => {
  const s = selectionStats(['a', null, 'b', undefined], 'text');
  assert.deepEqual(s, { kind: 'text', count: 4, nonNull: 2 });
  assert.deepEqual(selectionStats([], 'number'), { kind: 'number', count: 0, nonNull: 0, numeric: 0 });
});

test('formatNumber uses the locale and keeps exact decimals', () => {
  assert.equal(formatNumber(1234.5, 'en'), '1,234.5');
  assert.equal(formatNumber('1234.5', 'de'), '1.234,5');
  assert.equal(formatNumber('12345678901234567890', 'en', 0), '12,345,678,901,234,567,890');
  assert.equal(formatNumber('abc', 'en'), 'abc');
});
