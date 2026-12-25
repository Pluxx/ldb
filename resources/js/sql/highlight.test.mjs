import { test } from 'node:test';
import assert from 'node:assert/strict';
import { tokenize } from './highlight.js';

const types = (sql, dialect) => tokenize(sql, dialect).filter((x) => x.type !== 'ws').map((x) => `${x.type}:${x.text}`);

test('comments, escapes and names per dialect', () => {
  assert.deepEqual(types('#temp a', 'sqlsrv'), ['word:#temp', 'word:a']);
  assert.deepEqual(types('#temp a', 'mysql'), ['cmt:#temp a']);
  assert.deepEqual(types("a #>> '{b}'", 'pgsql'), ['word:a', 'op:#', 'op:>', 'op:>', "str:'{b}'"]);
  assert.deepEqual(types("'C:\\' x", 'sqlsrv'), ["str:'C:\\'", 'word:x']);
  assert.deepEqual(types("'a\\'b' x", 'mysql'), ["str:'a\\'b'", 'word:x']);
  assert.deepEqual(types("E'a\\'b' x", 'pgsql'), ['word:E', "str:'a\\'b'", 'word:x']);
  assert.deepEqual(types('/* /* */ */ x', 'pgsql'), ['cmt:/* /* */ */', 'word:x']);
  assert.deepEqual(types('a[i]', 'pgsql'), ['word:a', 'op:[', 'word:i', 'op:]']);
});
