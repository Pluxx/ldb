/**
 * Dialog after the session has expired while the page holds unsaved input: logs in to the same
 * server as the same user, so that the page can stay and its changes can still be saved.
 * @module views/_login-again
 */
import { h } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { formDialog, openModal } from '../ui/modal.js';
import { toast } from '../ui/toast.js';
import { t } from '../i18n/index.js';
import { api, renewConnection } from '../api.js';
import { storage } from '../store.js';
import { setAuth } from '../session.js';
import { href } from '../router.js';
import { swapConn } from '../share.js';
import { createCodeStep } from './_login-code-step.js';

/** Path of an SQLite file, to be checked by the user: the server only names the file, the login page remembers the last path. */
function sqliteFile({ server }) {
  const { file } = storage.get('login.last', {}) || {};
  return file && file.split(/[\\/]/).pop() === server ? file : server;
}

/** auth.login parameters of a connection, all but the password. */
function loginOf(connection) {
  const { driver, preset, host, server, user, database, label, read_only } = connection;
  const common = { driver, preset: preset || undefined, label: label || undefined, read_only: read_only || undefined };
  if (driver === 'sqlite') return common;
  const port = server?.startsWith(`${host}:`) ? Number(server.slice(host.length + 1)) : undefined;
  return { ...common, host, port, user, database: database || undefined };
}

/** Unsaved changes must not end up in another SQLite file of the same name. @throws {Error} */
async function refuseOtherFile(res, connection) {
  const opened = res.connections?.find((c) => String(c.id) === String(res.conn));
  if (!connection.file_id || opened?.file_id === connection.file_id) return;
  setAuth(await api('auth.logout', { conn: res.conn }));
  throw new Error(t('auth.otherFile'));
}

/** The server refuses everything until the second factor is set up: in another tab, as this page must stay. */
async function enrollInNewTab(conn) {
  const link = h('a', { class: 'btn btn-primary', href: href.security(conn), target: '_blank', rel: 'noopener' }, icon('key-round'), t('twofa.enable'));
  const m = openModal({
    title: t('twofa.heading'),
    description: `${t('twofa.enrollRequired')} ${t('auth.enrollNewTab')}`,
    size: 'sm',
    actions: [h('button', { type: 'button', class: 'btn', onClick: () => m.close() }, t('common.close')), link],
    initialFocus: link,
  });
  await m.closed;
  setAuth(await api('auth.status'));
}

/** @returns {Promise<object|null>} auth.verify2fa answer, null: cancelled */
async function askCode() {
  let message;
  const step = createCodeStep({
    onVerified: (res) => m.close(res),
    onBack: (reason) => { message = reason; m.close(null); },
  });
  const m = openModal({ title: t('login.title'), size: 'sm', body: step.el });
  step.focus();
  const res = await m.closed;
  if (message) toast.error(message);
  return res || null;
}

/**
 * @param {string} conn  id the page uses
 * @param {object} connection  meta of the expired connection
 */
export async function loginAgain(conn, connection) {
  const login = loginOf(connection);
  let res = await formDialog({
    title: t('login.title'),
    description: t('auth.loginAgain', { name: connection.label || connection.server }),
    fields: [
      ...(connection.driver === 'sqlite' ? [{ name: 'file', label: t('login.sqliteFile'), mono: true, required: true, value: sqliteFile(connection) }] : []),
      { name: 'password', label: t('login.password'), type: 'password', autocomplete: 'current-password' },
    ],
    submitLabel: t('login.connect'),
    size: 'sm',
    onSubmit: async (values) => {
      const answer = await api('auth.login', { ...login, ...values }, { silentAuth: true });
      if (answer.conn) await refuseOtherFile(answer, connection);
      return answer;
    },
  });
  if (res?.twofa_required) {
    setAuth(res);
    res = await askCode();
    if (res) await refuseOtherFile(res, connection);
  }
  if (!res) { // stays on the page; the next request asks again
    toast.warning(t('auth.sessionExpired'));
    return;
  }
  setAuth(res);
  renewConnection(conn, res.conn);
  const here = swapConn(location.hash, res.conn);
  if (here) history.replaceState(history.state, '', here); // for a reload
  if (res.twofa_enroll) await enrollInNewTab(res.conn);
  toast.success(t('auth.loggedInAgain'));
}
