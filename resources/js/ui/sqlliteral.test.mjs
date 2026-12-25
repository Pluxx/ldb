// Run: node --test resources/js/ui/sqlliteral.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { dialectOf, quoteIdent, firstRowsSql, sqlLiteral, inList, insertSql, updateSql, whereSql } from './sqlliteral.js';

test('dialectOf prefers the driver id and falls back to the quote', () => {
  assert.equal(dialectOf('sqlsrv'), 'sqlsrv');
  assert.equal(dialectOf(undefined, '`'), 'mysql');
  assert.equal(dialectOf(undefined, '"'), 'pgsql');
  assert.equal(dialectOf(null), 'mysql');
});

test('identifiers double their quote character', () => {
  assert.equal(quoteIdent('a`b', 'mysql'), '`a``b`');
  assert.equal(quoteIdent('a"b', 'pgsql'), '"a""b"');
  assert.equal(quoteIdent('x', 'sqlsrv'), '"x"');
});

test('first rows: LIMIT, or TOP on SQL Server', () => {
  assert.equal(firstRowsSql('a`b', 'mysql'), 'SELECT *\nFROM `a``b`\nLIMIT 100;');
  assert.equal(firstRowsSql('t', 'sqlsrv'), 'SELECT TOP 100 *\nFROM "t";');
  assert.equal(firstRowsSql('t', 'pgsql', '"a" ~* \'x\''), 'SELECT *\nFROM "t"\nWHERE "a" ~* \'x\'\nLIMIT 100;');
});

test('string literals per dialect', () => {
  assert.equal(sqlLiteral("a'b", 'pgsql'), "'a''b'");
  // PostgreSQL: a backslash makes it an E'' string (backslashes doubled), which reads the same
  // whether standard_conforming_strings is on or off.
  assert.equal(sqlLiteral('a\\b', 'pgsql'), "E'a\\\\b'");
  assert.equal(sqlLiteral('a\\b', 'mysql'), "'a\\\\b'");
  assert.equal(sqlLiteral("it's", 'mysql'), "'it''s'");
  assert.equal(sqlLiteral('a\0b', 'mysql'), "'a\\0b'");
  assert.equal(sqlLiteral('a\\b', 'sqlite'), "'a\\b'");
  assert.equal(sqlLiteral('plain', 'sqlsrv'), "'plain'");
  assert.equal(sqlLiteral('Grüße', 'sqlsrv'), "N'Grüße'");
  assert.equal(sqlLiteral('Grüße', 'pgsql'), "'Grüße'");
});

test('numbers, booleans, NULL, JSON and binary', () => {
  assert.equal(sqlLiteral(null, 'mysql'), 'NULL');
  assert.equal(sqlLiteral(undefined, 'mysql'), 'NULL');
  assert.equal(sqlLiteral(42, 'mysql'), '42');
  assert.equal(sqlLiteral(-1.5, 'pgsql'), '-1.5');
  assert.equal(sqlLiteral(true, 'pgsql'), 'TRUE');
  assert.equal(sqlLiteral(false, 'mysql'), '0');
  assert.equal(sqlLiteral({ a: "x'" }, 'pgsql'), `'{"a":"x''"}'`);
  assert.equal(sqlLiteral({ $binary: true, length: 4 }, 'mysql'), 'NULL');
  // numeric column: big integers / decimals arrive as strings and stay unquoted
  assert.equal(sqlLiteral('9007199254740993', 'mysql', { numeric: true }), '9007199254740993');
  assert.equal(sqlLiteral('12.50', 'pgsql', { numeric: true }), '12.50');
  assert.equal(sqlLiteral('12.50', 'pgsql'), "'12.50'");
  assert.equal(sqlLiteral('NaN', 'pgsql', { numeric: true }), "'NaN'");
  assert.equal(sqlLiteral('1; DROP', 'mysql', { numeric: true }), "'1; DROP'");
});

test('IN list: NULLs omitted, deduplicated, order kept', () => {
  assert.equal(inList([1, 2, "a'b", null, 2, 'a\'b', 1], 'pgsql'), "IN (1, 2, 'a''b')");
  assert.equal(inList(['3', '1', '3'], 'mysql', { numeric: true }), 'IN (3, 1)');
  assert.equal(inList([null, undefined, { $binary: true }], 'mysql'), null);
  assert.equal(inList([], 'mysql'), null);
  assert.equal(inList(['ü'], 'sqlsrv'), "IN (N'ü')");
});

test('multi-row INSERT', () => {
  const cols = [{ name: 'id', numeric: true }, { name: 'name' }];
  assert.equal(
    insertSql({ table: 't', columns: cols, rows: [[1, 'a'], ['2', null]], dialect: 'mysql' }),
    "INSERT INTO `t` (`id`, `name`) VALUES\n  (1, 'a'),\n  (2, NULL);",
  );
  assert.equal(
    insertSql({ table: 'my"t', columns: cols, rows: [[1, "o'k"]], dialect: 'pgsql' }),
    'INSERT INTO "my""t" ("id", "name") VALUES\n  (1, \'o\'\'k\');',
  );
});

test('SQL Server INSERT is split every 1000 rows', () => {
  const rows = Array.from({ length: 2001 }, (_, i) => [i]);
  const sql = insertSql({ table: 't', columns: [{ name: 'id', numeric: true }], rows, dialect: 'sqlsrv' });
  const stmts = sql.split(';\n');
  assert.equal(stmts.length, 3);
  assert.equal((sql.match(/INSERT INTO/g) || []).length, 3);
  assert.ok(sql.endsWith('  (2000);'));
  const one = insertSql({ table: 't', columns: [{ name: 'id', numeric: true }], rows, dialect: 'pgsql' });
  assert.equal((one.match(/INSERT INTO/g) || []).length, 1);
});

test('hostile values cannot end the literal early (PostgreSQL with either backslash setting)', () => {
  const evil = "x\\'); DROP TABLE t; --";
  const lit = sqlLiteral(evil, 'pgsql');
  assert.equal(lit, "E'x\\\\''); DROP TABLE t; --'");
  // Read the literal back like PostgreSQL does for E'' strings: \\ -> \, '' -> ', a lone ' ends it.
  let i = 2;
  let out = '';
  for (; i < lit.length; i++) {
    const c = lit[i];
    if (c === '\\') { out += lit[++i]; continue; }
    if (c === "'") { if (lit[i + 1] === "'") { out += "'"; i++; continue; } break; }
    out += c;
  }
  assert.equal(i, lit.length - 1, 'the literal ends at the last character');
  assert.equal(out, evil);
  // No backslash: plain standard string, unchanged.
  assert.equal(sqlLiteral("it's", 'pgsql'), "'it''s'");
});

test('UPDATE and WHERE address rows by their primary key', () => {
  const columns = [{ name: 'id', numeric: true, primary: true }, { name: 'name' }, { name: 'pic' }, { name: 'sum', generated: true }];
  const rows = [['1', "O'Neil", { $binary: 3 }], ['2', null, null], [undefined, 'new', null]];
  assert.equal(updateSql({ table: 't', columns, rows, dialect: 'mysql' }),
    "UPDATE `t` SET `name` = 'O''Neil' WHERE `id` = 1;\nUPDATE `t` SET `name` = NULL, `pic` = NULL WHERE `id` = 2;");
  assert.equal(whereSql({ columns, rows, dialect: 'pgsql' }), 'WHERE "id" IN (1, 2)');
  assert.equal(whereSql({ columns, rows: rows.slice(0, 1), dialect: 'pgsql' }), 'WHERE "id" = 1');
  assert.equal(whereSql({ columns, rows: rows.slice(2), dialect: 'pgsql' }), '');
  const two = [{ name: 'a', numeric: true, primary: true }, { name: 'b', primary: true }];
  assert.equal(whereSql({ columns: two, rows: [[1, 'x'], [2, 'y']], dialect: 'sqlite' }), `WHERE ("a" = 1 AND "b" = 'x')\n   OR ("a" = 2 AND "b" = 'y')`);
  assert.equal(updateSql({ table: 't', columns: two, rows: [[1, 'x']], dialect: 'sqlite' }), '');
});

test('INSERT: computed columns are left out, identity values are kept', () => {
  const columns = [{ name: 'id', numeric: true, generated: true }, { name: 'sum', generated: true, readOnly: true }, { name: 'a' }];
  const sql = (dialect) => insertSql({ table: 't', columns, rows: [[7, 'x', 'b']], dialect });
  assert.equal(sql('mysql'), "INSERT INTO `t` (`id`, `a`) VALUES\n  (7, 'b');");
  assert.equal(sql('pgsql'), 'INSERT INTO "t" ("id", "a") OVERRIDING SYSTEM VALUE VALUES\n  (7, \'b\');');
  assert.equal(sql('sqlsrv'), 'SET IDENTITY_INSERT "t" ON;\nINSERT INTO "t" ("id", "a") VALUES\n  (7, \'b\');\nSET IDENTITY_INSERT "t" OFF;');
});

test('INSERT of staged rows leaves columns at their DEFAULT out', () => {
  const columns = [{ name: 'a', numeric: true }, { name: 'b' }];
  const sql = (dialect) => insertSql({ table: 't', columns, rows: [[1, undefined], [2, 'x'], [3, undefined], [undefined, undefined]], dialect });
  assert.equal(sql('sqlite'), `INSERT INTO "t" ("a") VALUES\n  (1),\n  (3);\nINSERT INTO "t" ("a", "b") VALUES\n  (2, 'x');\nINSERT INTO "t" DEFAULT VALUES;`);
  assert.match(sql('mysql'), /INSERT INTO `t` \(\) VALUES \(\);$/);
});
