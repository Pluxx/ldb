import { test } from 'node:test';
import assert from 'node:assert/strict';
import { bodyLine } from './_routine-error.js';

const body = 'BEGIN\n  SELECT 1;\n  SELEC 2;\nEND';

test('the error line counts from the start of the body', () => {
  const mysql = `CREATE PROCEDURE p(\n  IN a INT\n)\nSQL SECURITY DEFINER\n${body}`;
  assert.equal(bodyLine("near 'SELEC 2;' at line 7", mysql, body), 3);
  const pg = `CREATE FUNCTION f()\nRETURNS int\nAS $$\n${body}\n$$`;
  assert.equal(bodyLine('ERROR:  syntax error\nLINE 6:   SELEC 2;\n          ^', pg, `${body}\n`), 3);
});

test('no body line for errors before the body, other statements and messages without a line', () => {
  const sql = `CREATE PROCEDURE p(\n  IN a INTT\n)\n${body}`;
  assert.equal(bodyLine("near 'INTT' at line 2", sql, body), null);
  assert.equal(bodyLine("near 'x' at line 1", 'DROP PROCEDURE p', body), null);
  assert.equal(bodyLine('Access denied', sql, body), null);
});
