/**
 * Server administration, tab Users: dialogs for grants, new accounts and roles, passwords.
 * @module views/_admin-user-dialogs
 */
import { h, copyText, uid } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { formDialog, formSubmission, openModal } from '../ui/modal.js';
import { copyWithToast, toast } from '../ui/toast.js';
import { skeleton, errorState, callout } from '../ui/feedback.js';
import { t } from '../i18n/index.js';
import { api } from '../api.js';
import { getDatabases } from '../data.js';
import { highlightSql } from '../sql/highlight.js';
import { grantSql } from './_admin-grant-presets.js';

export const accountName = (u) => (u.host === null || u.host === undefined ? u.user : `${u.user}@${u.host}`);

/** Cryptographically random password. */
function generatePassword(len = 20) {
  const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789-_.!@#%+=';
  const buf = new Uint32Array(len);
  crypto.getRandomValues(buf);
  return Array.from(buf, (n) => chars[n % chars.length]).join('');
}

/** Password input with buttons to reveal it and to generate one. */
function passwordField(id) {
  const input = h('input', { id, type: 'password', class: 'input font-mono', dir: 'ltr', autocomplete: 'new-password', spellcheck: 'false' });
  const reveal = h('button', {
    type: 'button', class: 'btn btn-icon shrink-0', 'aria-label': t('login.showPassword'), title: t('login.showPassword'), 'aria-pressed': 'false',
    onClick: () => { const show = input.type === 'password'; input.type = show ? 'text' : 'password'; reveal.setAttribute('aria-pressed', String(show)); reveal.replaceChildren(icon(show ? 'eye-off' : 'eye')); },
  }, icon('eye'));
  const gen = h('button', {
    type: 'button', class: 'btn shrink-0', title: t('admin.user.generate'),
    onClick: () => { input.value = generatePassword(); input.dispatchEvent(new Event('input')); input.type = 'text'; reveal.setAttribute('aria-pressed', 'true'); reveal.replaceChildren(icon('eye-off')); copyText(input.value).then((ok) => ok && toast.info(t('admin.user.generatedCopied'))); },
  }, icon('wand'), h('span', { class: 'max-sm:sr-only' }, t('admin.user.generate')));
  return { input, el: h('div', { class: 'flex gap-2' }, input, reveal, gen) };
}

export async function showGrants(conn, u) {
  const pre = h('pre', { class: 'max-h-[60dvh] overflow-auto rounded-lg border border-border bg-surface-2 p-3 font-mono text-[12.5px] leading-relaxed whitespace-pre-wrap break-words', dir: 'ltr', tabindex: '0' }, skeleton({ rows: 3 }));
  let text = '';
  const m = openModal({
    title: t('admin.user.grantsFor', { name: accountName(u) }), size: 'lg', body: pre,
    actions: [
      h('button', { type: 'button', class: 'btn btn-ghost', onClick: () => copyWithToast(text) }, icon('copy'), t('common.copy')),
      h('button', { type: 'button', class: 'btn btn-primary', onClick: () => m.close() }, t('common.close')),
    ],
  });
  try {
    const grants = await api('server.userGrants', { conn, user: u.user, host: u.host ?? undefined });
    text = grants.map((g) => (/;\s*$/.test(g) ? g : `${g};`)).join('\n');
    pre.replaceChildren(highlightSql(text || '-- '));
  } catch (e) {
    pre.replaceChildren(errorState(e));
  }
}

export function changePassword(conn, u) {
  const id = uid('pw');
  const pw = passwordField(id);
  const err = h('div', { class: 'mt-3', hidden: true });
  const save = h('button', { type: 'button', class: 'btn btn-primary', onClick: () => {
    if (!pw.input.value) { pw.input.focus(); return; }
    submission.send(async () => {
      await api('server.userSave', { conn, user: u.user, host: u.host ?? undefined, password: pw.input.value, grants: [], is_new: false });
      toast.success(t('admin.user.passwordChanged', { name: accountName(u) }));
      return true;
    });
  } }, t('common.save'));
  const m = openModal({
    title: t('admin.user.changePasswordFor', { name: accountName(u) }), size: 'md',
    body: [h('label', { class: 'label', for: id }, t('login.password')), pw.el, err],
    actions: [h('button', { type: 'button', class: 'btn', onClick: () => m.close() }, t('common.cancel')), save],
    initialFocus: pw.input,
  });
  const submission = formSubmission(m, err, save, (e) => callout('danger', e.message));
}

/** @param {() => void} onCreated  after the account was saved */
export async function createUser({ conn, driver }, onCreated) {
  const isPg = driver === 'pgsql';
  const hasHost = driver === 'mysql'; // accounts are user@host
  const dbs = await getDatabases(conn).catch(() => []);
  const ids = { user: uid('nu'), host: uid('nh'), pw: uid('np'), preset: uid('npr'), db: uid('ndb'), grants: uid('ng') };
  const userIn = h('input', { id: ids.user, class: 'input font-mono', dir: 'ltr', autocomplete: 'off', spellcheck: 'false', onInput: () => sync() });
  const hostIn = h('input', { id: ids.host, class: 'input font-mono', dir: 'ltr', value: '%', spellcheck: 'false', onInput: () => sync() });
  const pw = passwordField(ids.pw);
  const presetSel = h('select', { id: ids.preset, class: 'select', onChange: () => sync() },
    [['', t('admin.user.preset.none')], ['all', t('admin.user.preset.all')], ['read', t('admin.user.preset.read')]].map(([v, l]) => h('option', { value: v }, l)));
  const dbSel = h('select', { id: ids.db, class: 'select', onChange: () => sync() }, dbs.map((d) => h('option', { value: d.name }, d.name)));
  const grantsTa = h('textarea', { id: ids.grants, class: 'textarea font-mono text-[12.5px]', rows: 3, dir: 'ltr', spellcheck: 'false', placeholder: 'GRANT … ;' });
  let touched = false;
  grantsTa.addEventListener('input', () => { touched = true; });
  const dbField = h('div', { class: 'min-w-0 flex-1' }, h('label', { class: 'label', for: ids.db }, t('admin.user.onDatabase')), dbSel);
  const noPassword = driver === 'mysql' ? callout('warning', t('admin.user.noPassword')) : null;
  pw.input.addEventListener('input', () => sync());
  function sync() {
    if (noPassword) noPassword.hidden = pw.input.value !== '';
    dbField.hidden = !presetSel.value;
    if (!touched) grantsTa.value = grantSql(driver, presetSel.value, userIn.value.trim() || 'user', hostIn.value.trim(), dbSel.value).join('\n');
  }
  sync();
  const err = h('div', { hidden: true });
  const save = h('button', { type: 'button', class: 'btn btn-primary', onClick: () => {
    const user = userIn.value.trim();
    if (!user) { userIn.setAttribute('aria-invalid', 'true'); userIn.focus(); return; }
    if (!touched) grantsTa.value = grantSql(driver, presetSel.value, user, hostIn.value.trim(), dbSel.value).join('\n');
    const grants = grantsTa.value.split('\n').map((s) => s.trim().replace(/;+$/, '')).filter(Boolean);
    submission.send(async () => {
      await api('server.userSave', { conn, user, host: !hasHost ? undefined : (hostIn.value.trim() || '%'), password: pw.input.value || undefined, grants, is_new: true, db: hasHost ? undefined : (presetSel.value && dbSel.value) || undefined });
      toast.success(t('admin.user.created', { name: user }));
      onCreated();
      return true;
    });
  } }, t('common.create'));
  const lbl = (id, text) => h('label', { class: 'label', for: id }, text);
  const m = openModal({
    title: isPg ? t('admin.user.createRole') : t('admin.user.create'), size: 'lg',
    body: h('div', { class: 'space-y-4' },
      h('div', { class: 'flex flex-wrap gap-3' },
        h('div', { class: 'min-w-0 flex-1 basis-48' }, lbl(ids.user, t('admin.user.user')), userIn),
        !hasHost ? null : h('div', { class: 'min-w-0 flex-1 basis-32' }, lbl(ids.host, t('admin.user.host')), hostIn, h('p', { class: 'help' }, t('admin.user.hostHelp')))),
      h('div', {}, lbl(ids.pw, t('login.password')), pw.el, noPassword),
      h('div', { class: 'flex flex-wrap gap-3' },
        h('div', { class: 'min-w-0 flex-1 basis-48' }, lbl(ids.preset, t('admin.user.privileges')), presetSel),
        dbField),
      h('div', {}, lbl(ids.grants, t('admin.user.grantSql')), grantsTa, h('p', { class: 'help' }, isPg ? t('admin.user.grantHelpPg') : t('admin.user.grantHelp'))),
      err),
    actions: [h('button', { type: 'button', class: 'btn', onClick: () => m.close() }, t('common.cancel')), save],
    initialFocus: userIn,
  });
  const submission = formSubmission(m, err, save, (e) => callout('danger',
    h('div', {}, e.message, e.sql ? h('pre', { class: 'mt-1 font-mono text-xs', dir: 'ltr' }, e.sql) : null)));
}

/**
 * MySQL roles have a host part, MariaDB's and PostgreSQL's do not.
 * @returns {Promise<{user: string, host?: string}|null>}
 */
export async function createRole({ conn, driver, mariadb }) {
  const fields = [{ name: 'name', label: t('privs.role.name'), mono: true, required: true }];
  const mysqlHost = driver === 'mysql' && !mariadb;
  if (mysqlHost) fields.push({ name: 'host', label: t('admin.user.host'), value: '%', mono: true, required: true });
  const v = await formDialog({
    title: t('privs.role.createTitle'), description: driver === 'pgsql' ? t('privs.role.helpPg') : t('privs.role.help'), fields, submitLabel: t('common.create'), size: 'sm',
    onSubmit: async (vals) => { await api('server.roleCreate', { conn, name: vals.name.trim(), host: mysqlHost ? vals.host.trim() || '%' : undefined }); return vals; },
  });
  if (!v) return null;
  toast.success(t('privs.role.created', { name: v.name }));
  return { user: v.name.trim(), host: mysqlHost ? v.host.trim() || '%' : undefined };
}
