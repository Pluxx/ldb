/**
 * Privileges editor: the Overview tab (account facts, security options, limits, PostgreSQL role
 * attributes, default privileges, account actions).
 * @module views/_privileges-overview
 */
import { h, cls, uid } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { t, plural } from '../i18n/index.js';
import { slug, attrLabel } from './_privileges-model.js';
import { section } from './_privileges-widgets.js';

/** @typedef {import('./_privileges-widgets.js').PrivilegeEditor} PrivilegeEditor */

const SSL_MODES = ['NONE', 'SSL', 'X509'];

/**
 * @param {PrivilegeEditor} editor
 * @param {{rename: () => void, clone: () => void, drop?: () => void}} actions
 */
export function overviewTab(editor, actions) {
  const { model, readOnly } = editor;
  const { state, dbState, features: F } = model;
  const isRole = state.account?.is_role;
  const parts = [accountFacts(model)];
  if (state.driver === 'mysql' && !(state.flavor === 'mariadb' && isRole)) {
    parts.push(accountSecurity(editor));
    if (F.limits?.length) parts.push(accountLimits(editor));
  }
  if (state.driver === 'pgsql') parts.push(roleAttributes(editor));
  if (state.driver === 'sqlsrv') {
    parts.push(section(t('privs.overview.security'), lockCheckbox(editor, t('privs.overview.disabled'))));
    if (state.server_permissions?.length) {
      parts.push(section(t('privs.overview.serverPermissions'), h('ul', { class: 'flex flex-wrap gap-1' },
        state.server_permissions.map((p) => h('li', { class: cls('badge font-mono', p.state === 'DENY' && 'badge-danger') }, `${p.state} ${p.permission}`)))));
    }
  }
  if (dbState.default_privileges?.length) {
    parts.push(section(`${t('privs.overview.defaultPrivileges')} · ${dbState.current_database}`, h('ul', { class: 'space-y-1 text-[12.5px]' },
      dbState.default_privileges.map((d) => h('li', { class: 'font-mono', dir: 'ltr' }, `${d.owner}${d.schema ? ` / ${d.schema}` : ''}: ${d.object_type} — ${d.privileges.join(', ')}`)))));
  }
  if (!readOnly) {
    parts.push(section(t('privs.overview.actions'), h('div', { class: 'flex flex-wrap gap-2' },
      F.rename ? h('button', { type: 'button', class: 'btn btn-sm', onClick: () => actions.rename() }, icon('pencil'), t('privs.rename.button')) : null,
      F.clone ? h('button', { type: 'button', class: 'btn btn-sm', onClick: () => actions.clone() }, icon('copy-plus'), t('privs.clone.button')) : null,
      actions.drop ? h('button', { type: 'button', class: 'btn btn-sm text-danger', onClick: () => actions.drop() }, icon('trash'), isRole ? t('privs.dropRole') : t('admin.user.drop')) : null)));
  }
  return h('div', { class: 'max-w-3xl space-y-6' }, ...parts);
}

/** SQL Server: the login's user in the database the state was read from. */
function databaseUser({ db_users: users, current_database: db }) {
  return users?.[db] ? `${users[db]} (${db})` : t('privs.db.noUserIn', { db });
}

function accountFacts({ state, dbState, account }) {
  const a = state.account || {};
  let lifetime = null;
  if (a.password_lifetime === 0) lifetime = t('privs.expire.never');
  else if (a.password_lifetime !== null && a.password_lifetime !== undefined) lifetime = plural('privs.days', a.password_lifetime);
  const facts = [
    [t('admin.user.user'), account.user === '' ? t('admin.user.anonymous') : account.user],
    [t('admin.user.host'), account.host],
    [t('privs.overview.type'), a.type || (a.is_role ? t('privs.badge.role') : t('privs.badge.user'))],
    [t('privs.overview.plugin'), a.plugin],
    [t('privs.overview.passwordChanged'), a.password_last_changed],
    [t('privs.overview.passwordLifetime'), lifetime],
    [t('privs.overview.defaultDb'), a.default_database],
    [t('privs.overview.created'), a.created],
    [t('privs.overview.dbUser'), state.driver === 'sqlsrv' ? databaseUser(dbState) : null],
  ];
  return section(t('privs.overview.account'), h('dl', { class: 'grid gap-x-4 gap-y-1.5 text-[13px] sm:grid-cols-[max-content_1fr]' },
    facts.filter(([, v]) => v !== null && v !== undefined && v !== '').flatMap(([k, v]) => [h('dt', { class: 'text-muted' }, k), h('dd', { class: 'min-w-0 break-words font-mono text-[12.5px]', dir: 'auto' }, String(v))])));
}

function lockCheckbox({ model, readOnly, changed }, label) {
  const id = uid('lk');
  const { account } = model.want;
  return h('label', { class: 'flex items-center gap-2 text-[13px]', for: id },
    h('input', { id, type: 'checkbox', class: 'checkbox', checked: account.locked, disabled: readOnly, onChange: (e) => { account.locked = e.target.checked; changed(); } }),
    label);
}

/** MySQL / MariaDB: lock, TLS requirement and password expiry. */
function accountSecurity(editor) {
  const { model, readOnly, changed } = editor;
  const { account } = model.want;
  // features.lock / .password_expire are false on servers without these ALTER USER options (MariaDB < 10.4).
  const { lock, password_expire: passwordExpire } = model.features;
  const sslId = uid('ssl');
  return section(t('privs.overview.security'),
    lock ? lockCheckbox(editor, t('privs.overview.locked')) : null,
    h('div', { class: 'flex flex-wrap gap-3' },
      h('div', { class: 'min-w-0 flex-1 basis-48' }, h('label', { class: 'label', for: sslId }, t('privs.overview.requireSsl')),
        h('select', { id: sslId, class: 'select', disabled: readOnly, onChange: (e) => { account.require_ssl = e.target.value; changed(); } },
          SSL_MODES.concat(SSL_MODES.includes(account.require_ssl) ? [] : [account.require_ssl]).map((v) => h('option', { value: v, selected: v === account.require_ssl }, t(`privs.ssl.${slug(v)}`))))),
      passwordExpire ? passwordExpiry(editor) : null));
}

function passwordExpiry({ model, readOnly, changed }) {
  const { account } = model.want;
  const id = uid('ex');
  const days = h('input', { id: uid('dy'), type: 'number', min: '1', max: '65535', class: 'input w-24 shrink-0', value: account.expire_days, disabled: readOnly || account.expire !== 'interval', 'aria-label': t('privs.expire.days'),
    onInput: (e) => { account.expire_days = e.target.value; changed(); } });
  return h('div', { class: 'min-w-0 flex-1 basis-72' }, h('label', { class: 'label', for: id }, t('privs.overview.passwordExpire')),
    h('div', { class: 'flex gap-2' },
      h('select', { id, class: 'select min-w-0 flex-1', disabled: readOnly, onChange: (e) => { account.expire = e.target.value; days.disabled = readOnly || account.expire !== 'interval'; changed(); } },
        ['keep', 'now', 'never', 'default', 'interval'].map((v) => h('option', { value: v, selected: v === account.expire }, t(`privs.expire.${v}`)))),
      days));
}

function accountLimits({ model, readOnly, changed }) {
  const { limits } = model.want.account;
  return section(t('privs.overview.limits'), h('div', { class: 'grid gap-3 sm:grid-cols-2' }, model.features.limits.map((k) => {
    const id = uid('lim');
    return h('div', { class: 'min-w-0' }, h('label', { class: 'label', for: id }, t(`privs.limit.${k}`)),
      h('input', { id, type: 'number', min: '0', step: k === 'max_statement_time' ? 'any' : '1', class: 'input', value: String(limits[k] ?? 0), disabled: readOnly, 'aria-describedby': `${id}-h`,
        onInput: (e) => { limits[k] = e.target.value; changed(); } }),
      h('p', { id: `${id}-h`, class: 'help' }, t('privs.limit.zero')));
  })));
}

/** PostgreSQL role attributes (SUPERUSER, CREATEDB, …, connection limit, valid until). */
function roleAttributes({ model, readOnly, changed }) {
  const { attrs } = model.want;
  const flags = (model.features.attributes || []).filter((k) => !['connection_limit', 'valid_until'].includes(k));
  const limitId = uid('cl'); const untilId = uid('vu');
  return h('fieldset', { class: 'card space-y-2 p-3' }, h('legend', { class: 'px-1 text-[13px] font-semibold' }, t('privs.overview.attributes')),
    h('div', { class: 'grid gap-1 sm:grid-cols-2' }, flags.map((k) => {
      const id = uid('at');
      return h('div', { class: 'flex items-start gap-2' },
        h('input', { id, type: 'checkbox', class: 'checkbox mt-0.5', checked: !!attrs[k], disabled: readOnly, 'aria-describedby': `${id}-d`, onChange: (e) => { attrs[k] = e.target.checked; changed(); } }),
        h('label', { for: id }, h('span', { class: 'font-mono text-[12.5px] font-medium', dir: 'ltr' }, k.toUpperCase()),
          h('span', { id: `${id}-d`, class: 'block text-xs text-muted' }, t(`privs.attrDesc.${k}`))));
    })),
    h('div', { class: 'grid gap-3 pt-2 sm:grid-cols-2' },
      h('div', {}, h('label', { class: 'label', for: limitId }, attrLabel('connection_limit')),
        h('input', { id: limitId, type: 'number', min: '-1', class: 'input', value: String(attrs.connection_limit ?? -1), disabled: readOnly, 'aria-describedby': `${limitId}-h`, onInput: (e) => { attrs.connection_limit = e.target.value; changed(); } }),
        h('p', { id: `${limitId}-h`, class: 'help' }, t('privs.attr.connectionLimitHelp'))),
      h('div', {}, h('label', { class: 'label', for: untilId }, attrLabel('valid_until')),
        h('input', { id: untilId, class: 'input font-mono', dir: 'ltr', placeholder: 'YYYY-MM-DD HH:MM', value: attrs.valid_until || '', disabled: readOnly, 'aria-describedby': `${untilId}-h`, onInput: (e) => { attrs.valid_until = e.target.value.trim(); changed(); } }),
        h('p', { id: `${untilId}-h`, class: 'help' }, t('privs.attr.validUntilHelp')))));
}
