import { test } from 'node:test';
import assert from 'node:assert/strict';
import { grantSql } from './_admin-grant-presets.js';

test('MySQL: the database name is no pattern that matches other databases', () => {
  assert.deepEqual(grantSql('mysql', 'read', 'u', '%', 'my_db'), ["GRANT SELECT, SHOW VIEW ON `my\\_db`.* TO 'u'@'%';"]);
});

test('PostgreSQL: all privileges include the objects, not only the database', () => {
  const sql = grantSql('pgsql', 'all', 'u', null, 'shop').join('\n');
  assert.match(sql, /ON DATABASE "shop"/);
  assert.match(sql, /ON ALL TABLES IN SCHEMA public TO "u"/);
});
