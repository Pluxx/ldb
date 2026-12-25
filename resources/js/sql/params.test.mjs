import { test } from 'node:test';
import assert from 'node:assert/strict';
import { findParams, fillParams } from './params.js';

const names = (sql, dialect = 'mysql') => findParams(sql, dialect).map((p) => p.name);

test('variables are found once, in order of appearance', () => {
  assert.deepEqual(names('SELECT * FROM t WHERE a = :a AND b IN (:b,:c) OR a > :a'), ['a', 'b', 'c']);
});

test('strings, identifiers, comments and other uses of ":" are left alone', () => {
  assert.deepEqual(names("SELECT ':a', \"\\\":b\", 'it''s :c', 'x\\' :d', `:e` -- :f\n, 1 # :g\n /* :h */"), []);
  assert.deepEqual(names("SELECT x::text, 'a\\', :ok, E'\\' :b', $$ :c $$, $f$ :d $$ $f$, arr[1:n], arr[:n], \":e\"", 'pgsql'), ['ok']);
  assert.deepEqual(names('SELECT ARRAY[:a, :b], ARRAY[[:c]], (x)[:d], "y"[:e]', 'pgsql'), ['a', 'b', 'c']);
  assert.deepEqual(names('SELECT [:a], ":b" /* :c */', 'sqlsrv'), []);
  assert.deepEqual(names('/* a /* b */ :a */ :b /* :c', 'pgsql'), ['b']);
  assert.deepEqual(names('/* a /* b */ :a', 'mysql'), ['a']);
  assert.deepEqual(names('SET @x := 1; lbl:LOOP'), []);
  assert.deepEqual(names("SELECT 'open :a"), []);
});

test('a variable in LIMIT / OFFSET / TOP is a number', () => {
  const numeric = (sql, dialect) => findParams(sql, dialect).map((p) => p.numeric);
  assert.deepEqual(numeric('SELECT :a FROM t LIMIT :b OFFSET :c'), [false, true, true]);
  assert.deepEqual(numeric('SELECT * FROM t LIMIT :b, :c'), [true, true]);
  assert.deepEqual(numeric('SELECT TOP (:n) * FROM t WHERE a = :a', 'sqlsrv'), [true, false]);
});

test('values are put in literally', () => {
  const fill = (sql, values) => fillParams(sql, 'mysql', new Map(Object.entries(values)));
  assert.equal(fill("a = :a AND b = ':a' AND c = :a", { a: "'$& :b'" }), "a = '$& :b' AND b = ':a' AND c = '$& :b'");
  assert.equal(fill('SELECT 1-:n', { n: '-5' }), 'SELECT 1-(-5)');
  assert.equal(fill('LIMIT :n', { n: '-5' }), 'LIMIT -5');
});

test('PostgreSQL: E strings with a doubled quote, comments nested three deep', () => {
  assert.deepEqual(names("SELECT E'it''s \\' :x', :y", 'pgsql'), ['y']);
  assert.deepEqual(names('/* a /* b /* c */ */ :x */ :y', 'pgsql'), ['y']);
  assert.equal(fillParams('/* /* :a */ */ :a + :b', 'sqlsrv', new Map([['a', '1'], ['b', "N'x'"]])), "/* /* :a */ */ 1 + N'x'");
});
