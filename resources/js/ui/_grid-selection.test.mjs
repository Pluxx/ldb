import test from 'node:test';
import assert from 'node:assert/strict';
import { RowSelection } from './_grid-selection.js';

const selection = (n) => new RowSelection({ rows: Array.from({ length: n }, () => []), order: Array.from({ length: n }, (_, i) => i) });

test('Shift extends from the last toggled row', () => {
  const s = selection(6);
  s.toggle(1, false);
  s.toggle(4, true);
  assert.deepEqual(s.list(), [1, 2, 3, 4]);
});

test('Shift without an anchor selects the row and starts a range there', () => {
  const s = selection(6);
  s.toggle(2, true);
  assert.deepEqual(s.list(), [2]);
  s.toggle(0, true);
  assert.deepEqual(s.list(), [0, 1, 2]);
});

test('ranges follow the displayed order', () => {
  const s = selection(4);
  s.model.order = [3, 1, 0, 2];
  s.toggle(0, false);
  s.toggle(2, true);
  assert.deepEqual(s.list(), [0, 1, 3]);
});
