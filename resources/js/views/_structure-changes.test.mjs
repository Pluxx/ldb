import { test } from 'node:test';
import assert from 'node:assert/strict';
import { followColumns } from './_staged-keys.js';
import { blankColumn, colToDef, profile } from './_column-definition.js';

globalThis.document = { documentElement: { getAttribute: () => null } }; // for the store behind the texts, which are not used here
const { createStructureChanges } = await import('./_structure-changes.js');

const P = profile('mysql', {});
const columns = ['a', 'b', 'c'].map((name) => ({ name, type: 'int' }));
const [a, b, c] = columns;
const rename = (col, name) => ({ ...colToDef(col), name });

test('staged keys and positions follow renamed columns', () => {
  const added = blankColumn(P, { name: 'x', _position: 'after:b' });
  const changes = createStructureChanges(P, () => [added]);
  changes.addIndex.push({ name: 'i', columns: ['b(5)', 'x'] });
  changes.addFk.push({ name: 'f', columns: ['x'], ref_table: 't', ref_columns: ['a'] }, { name: 'g', columns: ['c'], ref_table: 'u', ref_columns: ['a'] });
  assert.deepEqual(changes.settle(columns, 't'), []);

  changes.setColumn(b, rename(b, 'b2'));
  changes.setColumn(a, rename(a, 'b')); // the old name of another column
  added.name = 'y';
  assert.deepEqual(changes.settle(columns, 't'), []);
  const spec = changes.toSpec();
  assert.deepEqual(spec.add_index[0].columns, ['b2(5)', 'y']);
  assert.deepEqual(spec.add_fk.map((fk) => [fk.columns, fk.ref_columns]), [[['y'], ['b']], [['c'], ['a']]]);
  assert.equal(spec.add[0].after, 'b2');
});

test('a dropped column takes its staged keys along and hands its position on', () => {
  const added = blankColumn(P, { name: 'x', _position: 'after:b' });
  const changes = createStructureChanges(P, () => [added]);
  const index = { name: 'i', columns: ['a', 'b'] };
  changes.addIndex.push(index);
  changes.settle(columns, 't');
  changes.moveColumn(a, 'after:c');
  changes.drop.add('b');
  assert.deepEqual(changes.settle(columns, 't'), [index]);
  assert.equal(added._position, 'after:a');
  changes.drop.add('c');
  changes.settle(columns, 't');
  assert.equal(changes.modify.get('a')._position, 'first', 'not after itself');
  assert.equal(changes.toSpec().add_index, undefined);
});

test('foreign keys that wait after a partial apply are bound to the new columns', () => {
  const changes = createStructureChanges(P, () => []);
  changes.setColumn(c, rename(c, 'c2'));
  changes.addFk.push({ name: 'f', columns: ['c2'], ref_table: 'u', ref_columns: ['id'] });
  changes.settle(columns, 't');
  assert.equal(changes.unstage(1), true);
  assert.deepEqual(changes.settle([a, b, { name: 'c2', type: 'int' }], 't'), []);
  assert.deepEqual(changes.toSpec().add_fk[0].columns, ['c2']);
});

test('a foreign key of a new table to itself follows the name of the table', () => {
  const fks = [{ columns: ['p'], ref_table: 'table', ref_columns: ['id'] }];
  const cols = [{ id: '1', name: 'id' }, { id: '2', name: 'p' }];
  followColumns(fks, cols, 'table');
  followColumns(fks, cols, 'tree');
  assert.equal(fks[0].ref_table, 'tree');
});
