/**
 * Privileges editor: the Databases, Tables & columns and Roles tabs.
 * @module views/_privileges-objects
 */
import { h, uid } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { emptyState, errorState, callout } from '../ui/feedback.js';
import { t } from '../i18n/index.js';
import { getDatabases } from '../data.js';
import { objKey, dbKey, roleKey, parseRoleKey } from './_privileges-model.js';
import { section, privilegeMatrix, roleChecks, databasePicker } from './_privileges-widgets.js';

/** @typedef {import('./_privileges-widgets.js').PrivilegeEditor} PrivilegeEditor */

const MAX_ROWS = 200;

/* ------------------------------------------------------------------ databases */

/** @param {PrivilegeEditor} editor */
export async function databasesTab(editor) {
  const { driver } = editor.model.state;
  if (driver === 'sqlsrv') return singleDatabase(editor);
  const rows = driver === 'pgsql' ? serverDatabaseRows(editor.model) : grantedDatabaseRows(editor.model);
  return h('div', { class: 'space-y-4' },
    h('p', { class: 'text-[13px] text-muted' }, driver === 'pgsql' ? t('privs.db.helpPg') : t('privs.db.help')),
    driver === 'mysql' && !editor.readOnly ? await addDatabaseForm(editor) : null,
    rows.length ? privilegeMatrix(editor, rows, editor.model.state.catalog.database || [], t('privs.tab.databases')) : emptyState({ icon: 'database', title: t('privs.db.none') }));
}

/** SQL Server: privileges and roles belong to the login's user in one database at a time. */
async function singleDatabase(editor) {
  const { model, readOnly, redraw } = editor;
  const picker = await databasePicker(editor);
  await model.ensureDb(model.db);
  const { db } = model;
  const parts = [picker];
  if (!model.hasDbUser(db)) {
    parts.push(callout('info', h('div', { class: 'flex flex-wrap items-center gap-2' }, t('privs.db.noUserIn', { db }),
      readOnly ? null : h('button', { type: 'button', class: 'btn btn-sm', onClick: () => { model.createDbUser.add(model.db); redraw(); } }, icon('plus'), t('privs.db.createUser')))));
  } else {
    parts.push(
      privilegeMatrix(editor, [{ key: objKey('database', db), label: db }], model.state.catalog.database || [], t('privs.tab.databases')),
      databaseRoles(editor, db));
  }
  return h('div', { class: 'space-y-4' }, ...parts);
}

function databaseRoles(editor, db) {
  const { model } = editor;
  return roleChecks(editor, t('privs.roles.dbRoles', { db }), model.state.db_roles?.[db]?.available || [], model.dbRolesOf(db));
}

/** PostgreSQL: all databases of the server. */
function serverDatabaseRows(model) {
  return (model.state.databases || []).map((d) => ({
    key: objKey('database', d.db), label: d.db,
    sub: d.is_owner ? t('privs.owner') : (d.public?.length ? `PUBLIC: ${d.public.join(', ')}` : null),
  }));
}

/** MySQL / MariaDB: databases and patterns with grants, or added by the user. */
function grantedDatabaseRows(model) {
  return [...model.want.objs.keys()].filter((k) => JSON.parse(k)[0] === 'database').sort().map((key) => {
    const [, db, , , flag] = JSON.parse(key);
    return { key, label: `${db}.*`, short: db, ...(flag === 'p' ? { badge: { text: t('privs.patternBadge'), hint: t('privs.patternHint') } } : {}) };
  });
}

/** MySQL / MariaDB: add a database (or a name pattern) to the matrix. */
async function addDatabaseForm({ model, redraw }) {
  const dbs = await getDatabases(model.conn).catch(() => []);
  const id = uid('adb'); const listId = uid('dbl');
  const input = h('input', { id, class: 'input max-w-xs font-mono', dir: 'ltr', list: listId, placeholder: t('privs.db.addPlaceholder'), autocomplete: 'off', spellcheck: 'false' });
  const add = () => {
    const v = input.value.trim();
    if (!v) { input.focus(); return; }
    // a name that is not an existing database but has wildcards/escapes is a pattern, used as typed
    model.addObject(dbKey(v, !dbs.some((d) => d.name === v) && /[\\_%]/.test(v)));
    redraw();
  };
  input.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); add(); } });
  return h('div', { class: 'flex flex-wrap items-end gap-2' },
    h('div', {}, h('label', { class: 'label', for: id }, t('privs.db.add')), input,
      h('datalist', { id: listId }, dbs.map((d) => h('option', { value: d.name })))),
    h('button', { type: 'button', class: 'btn', onClick: add }, icon('plus'), t('privs.db.addButton')),
    h('p', { class: 'help basis-full' }, t('privs.db.wildcardHelp')));
}

/* ------------------------------------------------------------------ tables & columns */

const qualified = (schema, name) => (schema ? `${schema}.${name}` : name);

/** Tables known to the server + tables only present in grants (e.g. dropped tables). */
function tablesOf(model, db, objects) {
  const list = [...(objects.tables || [])];
  (model.state.tables || []).filter((r) => r.db === db).forEach((r) => {
    const schema = r.schema ?? null;
    if (!list.some((x) => x.name === r.table && (x.schema ?? null) === schema)) list.push({ name: r.table, schema, kind: r.kind || 'table', columns: [] });
  });
  return list;
}

/**
 * Tables & columns tab; keeps the filter and the expanded tables between redraws.
 * @param {PrivilegeEditor} editor
 * @param {HTMLElement} content  the tab panel
 * @returns {() => Promise<HTMLElement>}
 */
export function createTablesTab(editor, content) {
  const { model, redraw } = editor;
  const expanded = new Set(); // table keys
  let filter = '';
  let filterTimer = 0;

  function onFilter(e) {
    filter = e.target.value;
    clearTimeout(filterTimer);
    filterTimer = setTimeout(() => redraw().then(() => {
      const f = content.querySelector('[data-fk="tfilter"]');
      if (f && document.activeElement === f) f.setSelectionRange(f.value.length, f.value.length);
    }), 200);
  }

  function tableRow(db, x) {
    const schema = x.schema ?? null;
    const key = objKey('table', db, schema, x.name);
    const label = schema ? `${schema}.${x.name}` : `${db}.${x.name}`;
    const row = { key, label, short: schema && schema !== 'public' && schema !== 'dbo' ? `${schema}.${x.name}` : x.name, sub: x.kind === 'view' ? t('privs.tables.view') : null };
    if (x.kind !== 'sequence' && x.columns?.length) {
      const open = expanded.has(key);
      row.expand = {
        open, label: open ? t('privs.tables.hideColumns', { table: x.name }) : t('privs.tables.showColumns', { table: x.name }),
        toggle: () => { if (open) expanded.delete(key); else expanded.add(key); redraw(); },
      };
      if (open) row.columns = x.columns.map((c) => ({ key: objKey('column', db, schema, x.name, c), label: `${label}.${c}`, short: c }));
    }
    return row;
  }

  function tablesSection(db, tables) {
    const rows = tables.slice(0, MAX_ROWS).map((x) => tableRow(db, x));
    return section(t('privs.tables.tables'),
      h('p', { class: 'text-[12.5px] text-muted' }, t('privs.tables.help')),
      rows.length ? privilegeMatrix(editor, rows, model.state.catalog.table || [], t('privs.tables.tables')) : emptyState({ icon: 'table', title: filter ? t('sidebar.noMatches') : t('privs.tables.none') }),
      tables.length > MAX_ROWS ? h('p', { class: 'help' }, t('privs.tables.truncated', { shown: MAX_ROWS, total: tables.length })) : null);
  }

  return async () => {
    const picker = await databasePicker(editor, () => { filter = ''; expanded.clear(); });
    if (!model.db) return emptyState({ icon: 'database', title: t('privs.db.none') });
    let objects;
    try {
      await model.ensureDb(model.db);
      objects = await model.objectsOf(model.db);
    } catch (e) { // keep the picker: another database may work
      return h('div', { class: 'space-y-4' }, picker, errorState(e, { onRetry: redraw }));
    }
    const { db, features, state } = model;
    const { catalog } = state;
    const parts = [picker,
      h('input', { type: 'search', class: 'input max-w-xs', placeholder: t('privs.tables.filter'), value: filter, 'aria-label': t('privs.tables.filter'), dataset: { fk: 'tfilter' }, onInput: onFilter })];

    if (features.schemas && (catalog.schema || []).length) {
      const rows = (objects.schemas || []).map((s) => ({ key: objKey('schema', db, s), label: s }));
      if (rows.length) parts.push(section(t('privs.tables.schemas'), privilegeMatrix(editor, rows, catalog.schema, t('privs.tables.schemas'))));
    }

    const f = filter.toLowerCase();
    const matching = tablesOf(model, db, objects).filter((x) => !f || qualified(x.schema, x.name).toLowerCase().includes(f));
    parts.push(tablesSection(db, matching.filter((x) => x.kind !== 'sequence')));
    const sequences = matching.filter((x) => x.kind === 'sequence');
    if (sequences.length && catalog.sequence) {
      const rows = sequences.slice(0, MAX_ROWS).map((x) => tableRow(db, x));
      parts.push(section(t('privs.tables.sequences'), privilegeMatrix(editor, rows, catalog.sequence, t('privs.tables.sequences'))));
    }

    const routines = (state.routines || []).filter((r) => !r.db || r.db === db);
    if (routines.length) {
      parts.push(section(t('privs.tables.routines'), h('ul', { class: 'space-y-1 text-[12.5px]' },
        routines.map((r) => h('li', { class: 'font-mono', dir: 'ltr' }, [`${r.kind} ${qualified(r.schema, r.name)}: ${r.privileges.join(', ')}`, r.denied?.length ? `DENY ${r.denied.join(', ')}` : ''].filter(Boolean).join(' · '))))));
    }
    return h('div', { class: 'space-y-4' }, ...parts);
  };
}

/* ------------------------------------------------------------------ roles */

/** @param {PrivilegeEditor} editor */
export async function rolesTab(editor) {
  const { model } = editor;
  return h('div', { class: 'space-y-4' }, ...(model.features.server_roles ? await serverAndDatabaseRoles(editor) : accountRoles(editor)));
}

/** SQL Server: fixed server roles + the roles of the user in one database. */
async function serverAndDatabaseRoles(editor) {
  const { model } = editor;
  const serverRoles = roleChecks(editor, t('privs.roles.serverRoles'), model.state.roles?.available || [], model.want.roles);
  const picker = await databasePicker(editor);
  await model.ensureDb(model.db);
  const { db } = model;
  return [serverRoles, picker, model.hasDbUser(db) ? databaseRoles(editor, db) : callout('info', t('privs.db.noUserIn', { db }))];
}

function accountRoles(editor) {
  const { model } = editor;
  const { state, want } = model;
  const available = state.roles?.available || [];
  const defaults = model.features.default_roles ? want.defaults : null;
  const parts = [
    h('p', { class: 'text-[13px] text-muted' }, state.driver === 'pgsql' ? t('privs.roles.helpPg') : t('privs.roles.help')),
    roleChecks(editor, t('privs.roles.granted'), available.filter((r) => !r.predefined), want.roles, defaults),
  ];
  const builtin = available.filter((r) => r.predefined);
  if (builtin.length) parts.push(roleChecks(editor, t('privs.roles.predefined'), builtin, want.roles));
  // granted roles that are not in the available list (e.g. MySQL accounts granted as roles)
  const extra = [...want.roles].map(parseRoleKey).filter((r) => !available.some((a) => roleKey(a) === roleKey(r)));
  if (extra.length) parts.push(roleChecks(editor, t('privs.roles.other'), extra, want.roles, defaults));
  if (state.roles?.members?.length) {
    parts.push(section(t('privs.roles.members'), h('ul', { class: 'flex flex-wrap gap-1' }, state.roles.members.map((m) => h('li', { class: 'badge font-mono' }, m)))));
  }
  return parts;
}
