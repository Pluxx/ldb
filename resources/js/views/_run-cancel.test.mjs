import { test } from 'node:test';
import assert from 'node:assert/strict';
import { newRunId } from './_run-cancel.js';

test('newRunId matches the server pattern', () => {
  assert.match(newRunId(), /^[A-Za-z0-9_-]{8,64}$/);
  assert.notEqual(newRunId(), newRunId());
});
