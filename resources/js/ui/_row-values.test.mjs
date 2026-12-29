// Run: node --test resources/js/ui/_row-values.test.mjs   (not bundled: nothing imports this file)
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { editedValue, formColumns, inputKind, valueToWrite } from './_row-values.js';

const col = (type, o = {}) => ({ name: 'c', type, full_type: type, nullable: true, default_kind: 'none', generated: null, ...o });
const write = (o) => valueToWrite({ col: col('varchar'), mode: 'duplicate', kind: 'text', entered: '', isChanged: false, ...o });

test('new rows have no field for columns the database writes', () => {
  const columns = [col('int', { name: 'a' }), col('int', { name: 'g', generated: '(a + 1)' }), col('int', { name: 'lite', generated: '' }), col('timestamp', { name: 'rv', read_only: true })];
  const names = (mode) => formColumns(columns, mode).map((c) => c.name);
  assert.deepEqual(names('insert'), ['a']);
  assert.deepEqual(names('duplicate'), ['a']);
  assert.deepEqual(names('edit'), ['a', 'g', 'lite', 'rv']);
});

test('a duplicate keeps untouched values exactly', () => {
  const withDefault = col('varchar', { default_kind: 'literal', default: 'x' });
  assert.equal(write({ original: '03:04:05.123456', entered: '03:04:05', kind: 'time' }), '03:04:05.123456');
  assert.equal(write({ original: '', col: withDefault }), '');
  assert.equal(write({ original: null, entered: null }), null);
  assert.equal(write({ original: undefined, col: withDefault }), undefined); // auto-increment, or DEFAULT of a staged row
});

test('a changed field of a duplicate is written as entered', () => {
  const withDefault = (type) => col(type, { default_kind: 'literal' });
  assert.equal(write({ original: 'a', isChanged: true, col: withDefault('varchar') }), '');
  assert.equal(write({ original: 5, isChanged: true, kind: 'number', col: withDefault('int') }), undefined);
  assert.equal(write({ original: 5, isChanged: true, kind: 'number', col: col('int') }), null);
});

test('insert leaves empty fields to the DEFAULT; edit writes changes only', () => {
  assert.equal(write({ mode: 'insert', col: col('varchar', { default_kind: 'literal' }) }), undefined);
  assert.equal(write({ mode: 'insert' }), '');
  assert.equal(write({ mode: 'edit', original: '2024-01-01 03:04:05.5', entered: '2024-01-01 03:04:05', kind: 'datetime' }), undefined);
  assert.equal(write({ mode: 'edit', original: 'a', isChanged: true }), '');
  assert.equal(write({ mode: 'bulk', original: 7, isChanged: true, kind: 'number' }), undefined);
});

test('values a picker cannot show get a text field', () => {
  const kind = (type, text) => inputKind(col(type), text).kind;
  assert.equal(kind('time', '03:04:05.123456'), 'time');
  assert.equal(kind('time', '25:01:02'), 'text');
  assert.equal(kind('datetime', '2024-01-01 03:04:05.123'), 'datetime');
  assert.equal(kind('datetimeoffset', '2024-01-01 03:04:05.1234567 +05:00'), 'text');
  assert.equal(kind('datetime', '0000-00-00 00:00:00'), 'text');
  assert.equal(kind('date', 'infinity'), 'text');
  assert.equal(kind('date', ''), 'date');
});

test('BIT(1) is a yes/no choice, a wider BIT a number', () => {
  const kind = (full) => inputKind(col('bit', { full_type: full })).kind;
  assert.deepEqual(['bit', 'bit(1)', 'bit(8)'].map(kind), ['bool', 'bool', 'number']);
});

test('a cleared field of an existing row is NULL where an empty text is no value', () => {
  const clear = (kind, type, o) => write({ mode: 'edit', original: '5', isChanged: true, kind, col: col(type, o) });
  assert.equal(clear('number', 'int'), null);
  assert.equal(clear('date', 'date'), null);
  assert.equal(clear('text', 'datetimeoffset'), null);
  for (const type of ['DATETIME', 'smalldatetime', 'interval']) assert.equal(clear('text', type), null, type);
  assert.equal(clear('number', 'int', { nullable: false }), ''); // the database says what is wrong
  assert.equal(clear('text', 'varchar'), '');
  assert.equal(clear('set', 'set'), '');
});

test('types with a time zone get a text field, the pickers would lose the offset', () => {
  for (const type of ['datetimeoffset', 'timestamptz', 'timestamp with time zone', 'timetz', 'time with time zone']) assert.equal(inputKind(col(type)).kind, 'text', type);
  assert.equal(inputKind(col('timestamp without time zone')).kind, 'datetime');
});

test('an edited number stays exactly what was typed', () => {
  assert.equal(editedValue(1, '25'), 25);
  assert.equal(editedValue(1, '-2.50'), -2.5);
  for (const text of ['9007199254740993', '0.12345678901234567', '  ', '', '0x10', '1e3', '12a', null]) assert.equal(editedValue(1, text), text);
  assert.equal(editedValue('1', '25'), '25');
});
