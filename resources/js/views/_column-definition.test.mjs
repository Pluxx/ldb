import { test } from 'node:test';
import assert from 'node:assert/strict';
import { colToDef, toDefinition, typeLabel, profile } from './_column-definition.js';

const column = (patch) => ({ name: 'c', type: 'int', length: null, unsigned: false, nullable: false, default_kind: 'none', default: null, auto_increment: false, comment: null, collation: null, extra: null, generated: null, ...patch });

test('attributes the form hides stay while the type stays', () => {
  for (const [driver, type, length] of [['mysql', 'tinyint', '1'], ['mysql', 'float', '7,3'], ['mysql', 'double', '12,4'], ['pgsql', 'interval', '2'], ['sqlite', 'NAME', '9']]) {
    const P = profile(driver);
    const d = { ...colToDef(column({ type, length, collation: 'x' })), comment: 'new' };
    assert.equal(toDefinition(d, P).length, length, type);
    assert.equal(toDefinition(d, P).collation, 'x');
    assert.equal(typeLabel(d, P), `${type}(${length})`);
    const other = toDefinition({ ...d, type: 'bigint', length: '' }, P);
    assert.deepEqual([other.length, other.collation], [null, null]);
  }
});
