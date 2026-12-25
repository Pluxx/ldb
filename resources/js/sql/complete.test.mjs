import { test } from 'node:test';
import assert from 'node:assert/strict';
import { suggest } from './complete.js';

const comp = {
  tables: {
    users: ['id', 'name', 'user_email', 'order'], orders: ['id', 'user_id', 'total'], untouched: ['x'], 'odd name': ['a b'], Mixed: ['Col'],
  },
  functions: ['COUNT', 'COALESCE'],
  keywords: ['SELECT', 'SET', 'SCHEMA', 'FROM', 'WHERE', 'UNION', 'UPDATE', 'AS', 'ASC', 'AND', 'ORDER BY', 'GROUP BY', 'SAVEPOINT'],
  scopes: ['shop', 'public'],
};
/** `|` marks the caret. */
const at = (s, o) => suggest(s.replace('|', ''), s.indexOf('|'), comp, { quote: '`', dialect: 'mysql', ...o });
const texts = (s, o) => (at(s, o)?.items || []).map((x) => x.text);
/** Text after accepting the first suggestion. */
const accept = (s, o) => {
  const r = at(s, o);
  const sql = s.replace('|', '');
  const it = r.items[0];
  const out = sql.slice(0, r.start) + it.insert;
  return `${out.slice(0, out.length - it.back)}|${out.slice(out.length - it.back)}${sql.slice(r.end)}`;
};

test('statement start: common keywords first', () => {
  assert.equal(texts('s|')[0], 'SELECT');
  assert.equal(texts('SELECT 1; s|')[0], 'SELECT');
});

test('tables after FROM / JOIN / INTO / comma, columns elsewhere', () => {
  assert.equal(texts('SELECT * FROM u|')[0], 'users');
  assert.equal(texts('SELECT * FROM users u JOIN o|')[0], 'orders');
  assert.equal(texts('SELECT * FROM users u, o|')[0], 'orders');
  assert.equal(texts('INSERT INTO o|')[0], 'orders');
  assert.equal(texts('SELECT n| FROM users')[0], 'name');
  assert.equal(texts('SELECT * FROM orders WHERE t|')[0], 'total');
  assert.equal(texts('INSERT INTO orders (t|)')[0], 'total');
  assert.equal(texts('SELECT EXTRACT(YEAR FROM t|) FROM orders')[0], 'total');
});

test('qualified names: alias, table, schema.table and the current schema', () => {
  assert.deepEqual(texts('SELECT u.| FROM users AS u'), ['id', 'name', 'user_email', 'order']);
  assert.deepEqual(texts('SELECT o.| FROM shop.orders o'), ['id', 'user_id', 'total']);
  assert.deepEqual(texts('SELECT * FROM users u, orders x WHERE x.t|'), ['total']);
  assert.deepEqual(texts('SELECT shop.orders.t|'), ['total']);
  assert.equal(texts('SELECT * FROM shop.o|')[0], 'orders');
  assert.equal(at('SELECT nope.|'), null);
  assert.deepEqual(texts('SELECT `odd name`.| FROM `odd name`'), ['a b']);
});

test('only the statement under the caret counts', () => {
  assert.equal(at('SELECT * FROM users u; SELECT u.| FROM t2 u'), null);
  assert.ok(!texts('SELECT * FROM orders; SELECT to| FROM users').includes('total'));
});

test('a column shared by several tables is offered qualified; aliases and CTEs are offered', () => {
  assert.deepEqual(texts('SELECT i| FROM users u JOIN orders o ON 1').slice(0, 2), ['u.id', 'o.id']);
  assert.ok(texts('SELECT * FROM users usr WHERE us|').includes('usr'));
  assert.equal(texts('WITH recent AS (SELECT 1) SELECT * FROM re|')[0], 'recent');
  assert.equal(texts('WITH recent (a, b) AS (SELECT 1) SELECT * FROM re|')[0], 'recent');
});

test('matches inside names after the prefix matches', () => {
  assert.deepEqual(texts('SELECT email| FROM users'), ['user_email']);
  assert.equal(texts('SELECT us| FROM orders')[0], 'user_id');
});

test('nothing in strings, comments, numbers and variables', () => {
  for (const s of ["SELECT 'u|", "SELECT 'a\nu|'", 'SELECT "u|"', '-- u|', 'SELECT 1 /* a\nu|', '# u|', 'SELECT 1u|', 'SELECT @u|', 'SELECT u|ser']) assert.equal(at(s), null, s);
  assert.ok(at("SELECT '--', n| FROM users"));
  assert.ok(at("SELECT 'it''s', n| FROM users"));
});

test('identifiers are quoted when needed, open quotes are completed once', () => {
  assert.equal(accept('SELECT * FROM od|'), 'SELECT * FROM `odd name`|');
  assert.equal(accept('SELECT * FROM `od|`'), 'SELECT * FROM `odd name`|');
  assert.equal(accept('SELECT * FROM `us|`'), 'SELECT * FROM `users`|');
  assert.equal(accept('SELECT u.o| FROM users u'), 'SELECT u.`order`| FROM users u');
  assert.equal(accept('SELECT * FROM mi|', { dialect: 'pgsql', quote: '"' }), 'SELECT * FROM "Mixed"|');
  assert.equal(accept('SELECT * FROM "us|"', { dialect: 'pgsql', quote: '"' }), 'SELECT * FROM "users"|');
  assert.equal(accept('SELECT * FROM [us|]', { dialect: 'sqlsrv', quote: '"' }), 'SELECT * FROM [users]|');
});

test('functions get parentheses unless they are there', () => {
  assert.equal(accept('SELECT cou|'), 'SELECT COUNT(|)');
  assert.equal(accept('SELECT cou|(*)'), 'SELECT COUNT|(*)');
});

test('second words of phrases', () => {
  assert.equal(texts('SELECT * FROM users ORDER b|')[0], 'BY');
  assert.equal(texts('SELECT * FROM users wh|')[0], 'WHERE');
  assert.equal(texts('SELECT name f| FROM users')[0], 'FROM');
});

test('passive: Enter must not replace a finished word or a new alias', () => {
  assert.equal(at('SELECT * FROM users u|').passive, true);
  assert.equal(at('SELECT name AS s|').passive, true);
  assert.equal(at('SELECT * FROM users ORDER BY id as|').passive, true); // AS / ASC
  assert.equal(at('SELECT * FROM users whe|').passive, false);
  assert.equal(at('SELECT na| FROM users').passive, false);
  assert.equal(at('CREATE TABLE u|').passive, true);
});

test('typed space offers tables only where a table must follow', () => {
  assert.equal(at('SELECT * FROM |', { space: true }).passive, true);
  assert.equal(at('SELECT |', { space: true }), null);
  assert.equal(at('SELECT * FROM users |', { space: true }), null);
});

test('on demand: without prefix, and inside a word replaces the whole word', () => {
  assert.ok(texts('SELECT | FROM users', { force: true }).includes('name'));
  assert.equal(accept('SELECT na|m FROM users', { force: true }), 'SELECT name| FROM users');
});

test('works before the schema is loaded', () => {
  assert.equal(suggest('sel', 3, null, {}).items[0].text, 'SELECT');
});

test('after ON: conditions from the foreign keys', () => {
  const relations = [
    { table: 'orders', columns: ['user_id'], ref_table: 'users', ref_columns: ['id'] },
    { table: 'users', columns: ['name', 'id'], ref_table: 'users', ref_columns: ['user_email', 'order'] },
    { table: 'untouched', columns: ['x'], ref_table: 'users', ref_columns: [null] },
  ];
  const joins = (s, o) => (suggest(s.replace('|', ''), s.indexOf('|'), { ...comp, relations }, { quote: '`', dialect: 'mysql', ...o })?.items || [])
    .filter((x) => x.kind === 'join').map((x) => x.insert);
  assert.deepEqual(joins('SELECT * FROM users u JOIN orders o ON |', { space: true }), ['o.user_id = u.id']);
  assert.deepEqual(joins('SELECT * FROM orders JOIN Users ON u|'), ['users.id = orders.user_id']);
  assert.deepEqual(joins('SELECT * FROM users a JOIN users b ON |', { space: true }),
    ['b.name = a.user_email AND b.id = a.`order`', 'b.user_email = a.name AND b.`order` = a.id']);
  assert.deepEqual(joins('SELECT * FROM users U JOIN orders "O" ON |', { space: true, dialect: 'pgsql', quote: '"' }), ['"O".user_id = U.id']);
  assert.deepEqual(joins('SELECT * FROM users u JOIN (SELECT * FROM orders) x ON |', { space: true }), []);
  assert.deepEqual(joins('SELECT * FROM users u UNION SELECT 1 FROM untouched t JOIN orders o ON |', { space: true }), []);
  assert.deepEqual(joins('SELECT * FROM t WHERE id IN (SELECT 1 FROM users u JOIN orders o ON |)', { space: true }), ['o.user_id = u.id']);
  assert.deepEqual(joins('SELECT * FROM users u JOIN untouched t ON |', { space: true }), []);
  assert.deepEqual(joins('CREATE INDEX i ON |', { space: true }), []);
});

test('SQL Server: temporary tables, backslashes and GO batches', () => {
  const sqlsrv = { dialect: 'sqlsrv', quote: '[' };
  assert.ok(texts('SELECT * FROM #temp JOIN us|', sqlsrv).includes('users'));
  assert.ok(texts("SELECT 'C:\\' FROM us|", sqlsrv).includes('users'));
  assert.deepEqual(texts('SELECT * FROM users u;\nSELECT * FROM orders o WHERE u.|\nGO', sqlsrv), []);
});
