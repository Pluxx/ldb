import { test } from 'node:test';
import assert from 'node:assert/strict';
import { api, getCsrf, onAuthRequired, renewConnection, setCsrf, setTransport, uploadForm } from './api.js';

const refuse = (code) => ({ status: 403, body: { ok: false, error: { code, message: code } } });

/** Server whose session was renewed by another tab. @returns {string[]} the received actions */
function serveRenewedSession(refusal, status) {
  const calls = [];
  setCsrf('old');
  setTransport(async (action) => {
    const token = getCsrf();
    calls.push(action);
    if (action === 'auth.status') return { status: 200, body: { ok: true, data: { csrf: 'new', authenticated: true, ...status } } };
    return token === 'new' ? { status: 200, body: { ok: true, data: { action } } } : refuse(refusal);
  });
  return calls;
}

test('an upload refused again after another tab logged in asks for a login', async (context) => { // first: needs the default transport
  let uploads = 0;
  let expired = 0;
  context.after(() => { delete globalThis.XMLHttpRequest; });
  context.mock.method(globalThis, 'fetch', async () => Response.json({ ok: true, data: { csrf: 'new', authenticated: true } }));
  globalThis.XMLHttpRequest = class {
    upload = {};
    open() {}
    setRequestHeader() {}
    send() {
      uploads++;
      this.status = 401;
      this.responseText = JSON.stringify(refuse('auth_required').body);
      this.onload();
    }
  };
  onAuthRequired(() => { expired++; });
  await assert.rejects(uploadForm('import.upload', { conn: 'gone' }), { code: 'auth_required' });
  assert.deepEqual([uploads, expired], [2, 1]);
});

test('after a login in another tab, refused requests fetch the token once and are sent again', async () => {
  for (const code of ['csrf', 'auth_required']) {
    const calls = serveRenewedSession(code);
    assert.deepEqual(await Promise.all([api('a'), api('b')]), [{ action: 'a' }, { action: 'b' }]);
    assert.deepEqual(calls, ['a', 'b', 'auth.status', 'a', 'b']);
  }
});

test('an expired session and a lasting refusal are reported, other errors are not repeated', async () => {
  let expired = 0;
  onAuthRequired(() => { expired++; });
  const calls = serveRenewedSession('auth_required', { authenticated: false });
  await assert.rejects(api('a'), { code: 'auth_required' });
  assert.deepEqual([calls, expired], [['a', 'auth.status'], 1]);

  let sent = 0;
  setTransport(async (action) => (action === 'auth.status' ? { status: 200, body: { ok: true, data: { csrf: 'x' } } } : (sent++, refuse('csrf'))));
  await assert.rejects(api('a'), { code: 'csrf' });
  assert.equal(sent, 2);

  sent = 0;
  setTransport(async () => { sent++; return refuse('db_error'); });
  await assert.rejects(api('a'), { code: 'db_error' });
  assert.equal(sent, 1);
});

test('after logging in again, a comparison names the new connections as well', async () => {
  let sent;
  setTransport(async (action, params) => { sent = params; return { status: 200, body: { ok: true, data: {} } }; });
  renewConnection('c1', 'c2');
  const params = { conn: 'c1', source: { conn: 'other', db: 'a' }, target: { conn: 'c1', db: 'b' } };
  await api('diff.apply', params);
  assert.deepEqual(sent, { conn: 'c2', source: { conn: 'other', db: 'a' }, target: { conn: 'c2', db: 'b' } });
  assert.equal(params.target.conn, 'c1');
});
