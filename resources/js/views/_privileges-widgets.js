/**
 * Building blocks of the privileges editor tabs.
 * @module views/_privileges-widgets
 */
import { h, cls, uid } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { toastError } from '../ui/toast.js';
import { t } from '../i18n/index.js';
import { getDatabases } from '../data.js';
import { roleKey, roleLabel } from './_privileges-model.js';

const GROUPS = ['data', 'structure', 'admin'];
const SYSTEM_DB = /^(information_schema|mysql|performance_schema|sys|master|model|msdb|tempdb)$/i;

/**
 * What the tabs see of the editor. Controls carry data-fk, by which redraw() restores the focus.
 * @typedef {object} PrivilegeEditor
 * @property {import('./_privileges-model.js').PrivilegeModel} model
 * @property {boolean} readOnly
 * @property {() => Promise<void>} redraw  re-render the active tab and the pending bar
 * @property {() => void} changed          a change was staged by a control that needs no re-render
 */

export function section(title, ...children) {
  return h('section', { class: 'space-y-3' }, h('h3', { class: 'text-[13px] font-semibold' }, title), ...children);
}

/** Grouped checkbox list (fieldset/legend per group, "select all" per group) editing a set of names. */
export function groupedChecks({ model, readOnly, redraw }, privs, set) {
  const toggle = (name, on) => { if (on) set.add(name); else set.delete(name); };

  const privilegeRow = (p) => {
    const id = uid('pv');
    const d = model.describe(p.name);
    const descId = d ? `${id}-d` : null;
    return h('div', { class: 'flex min-h-8 items-start gap-2' },
      h('input', { id, type: 'checkbox', class: 'checkbox mt-0.5', checked: set.has(p.name), disabled: readOnly, 'aria-describedby': descId, dataset: { fk: `g|${p.name}` },
        onChange: (e) => { toggle(p.name, e.target.checked); redraw(); } }),
      h('label', { for: id, class: 'min-w-0 cursor-pointer' },
        h('span', { class: 'font-mono text-[12.5px] font-medium', dir: 'ltr' }, p.name),
        d ? h('span', { id: descId, class: 'block text-[12px] leading-snug text-muted' }, d) : null));
  };

  return h('div', { class: 'grid gap-4 xl:grid-cols-3' }, GROUPS.map((g) => {
    const list = privs.filter((p) => p.group === g);
    if (!list.length) return null;
    const n = list.filter((p) => set.has(p.name)).length;
    const allId = uid('all');
    const all = h('input', { id: allId, type: 'checkbox', class: 'checkbox', checked: n === list.length, indeterminate: n > 0 && n < list.length, disabled: readOnly, dataset: { fk: `ga|${g}` },
      onChange: (e) => { list.forEach((p) => toggle(p.name, e.target.checked)); redraw(); } });
    return h('fieldset', { class: 'card min-w-0 p-3' },
      h('legend', { class: 'px-1 text-[13px] font-semibold' }, t(`privs.group.${g}`)),
      h('label', { class: 'mb-2 flex items-center gap-2 border-b border-border pb-2 text-[12.5px] text-muted', for: allId }, all, t('privs.selectAllGroup', { group: t(`privs.group.${g}`) })),
      h('div', { class: 'space-y-1' }, list.map(privilegeRow)));
  }));
}

/**
 * Control for one privilege on one object: a checkbox, or a GRANT/DENY select when the server
 * supports DENY (SQL Server).
 * @param {PrivilegeEditor} editor
 * @param {{key: string, label: string}} object
 * @param {string} priv
 * @param {string|null} [tooltip]  of the select
 */
function privilegeCell({ model, readOnly, redraw }, { key, label: object }, priv, tooltip = null) {
  const value = model.privsOf(key).get(priv);
  const stage = (v) => { model.setPriv(key, priv, v); redraw(); };
  const label = t('privs.cell', { priv, object });
  const dataset = { fk: `${key}|${priv}` };
  if (model.features.deny) {
    return h('select', { class: 'select h-7 min-h-0 w-auto px-1 text-[11.5px]', 'aria-label': label, title: tooltip, disabled: readOnly, dataset,
      onChange: (e) => stage(e.target.value || null) },
      [['', '—'], ['G', 'GRANT'], ['D', 'DENY']].map(([v, l]) => h('option', { value: v, selected: (value || '') === v }, l)));
  }
  return h('input', { type: 'checkbox', class: 'checkbox', checked: value !== undefined, disabled: readOnly, 'aria-label': label, title: label, dataset, onChange: (e) => stage(e.target.checked ? 'G' : null) });
}

/**
 * @typedef {object} MatrixRow
 * @property {string} key      object key
 * @property {string} label
 * @property {string} [short]  visible label
 * @property {string|null} [sub]
 * @property {{text: string, hint: string}} [badge]
 * @property {{open: boolean, toggle: () => void, label: string}} [expand]
 * @property {Array<{key: string, label: string, short: string}>} [columns]  sub-rows for the columns of a table
 */

/**
 * Matrix: rows = objects, columns = privileges.
 * @param {PrivilegeEditor} editor
 * @param {MatrixRow[]} rows
 * @param {Array<{name: string}>} privs
 * @param {string} caption
 */
export function privilegeMatrix(editor, rows, privs, caption) {
  const { model, readOnly, redraw } = editor;
  const names = privs.map((p) => p.name);
  const columnPrivs = (model.state.catalog.column || []).map((p) => p.name);

  const rowAll = (row) => {
    const m = model.privsOf(row.key);
    const n = names.filter((p) => m.has(p)).length;
    return h('input', { type: 'checkbox', class: 'checkbox', checked: n === names.length, indeterminate: n > 0 && n < names.length, disabled: readOnly, dataset: { fk: `${row.key}|*` },
      'aria-label': t('privs.rowAll', { object: row.label }), title: t('privs.rowAll', { object: row.label }),
      onChange: (e) => { names.forEach((p) => model.setPriv(row.key, p, e.target.checked ? 'G' : null)); redraw(); } });
  };
  const expandButton = ({ key, expand }) => h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon size-7 min-h-0 min-w-0 shrink-0', 'aria-expanded': String(expand.open), 'aria-label': expand.label, dataset: { fk: `${key}|exp` }, title: expand.label, onClick: () => expand.toggle() },
    icon(expand.open ? 'chevron-down' : 'chevron-right'));
  const objectRow = (row) => h('tr', { class: cls(model.objectChanged(row.key) && 'bg-accent/5') },
    h('th', { scope: 'row', class: 'sticky start-0 z-[1] bg-surface px-2 py-1 text-start font-normal' },
      h('div', { class: 'flex min-w-0 max-w-[16rem] items-center gap-1.5' },
        row.expand ? expandButton(row) : null,
        rowAll(row),
        h('span', { class: 'truncate font-mono text-[12.5px]', dir: 'ltr', title: row.label }, row.short || row.label),
        row.badge ? h('span', { class: 'badge shrink-0', title: row.badge.hint }, row.badge.text) : null,
        row.sub ? h('span', { class: 'badge shrink-0 max-sm:hidden', title: row.sub }, row.sub) : null)),
    names.map((p) => h('td', { class: 'px-1 py-1 text-center' }, privilegeCell(editor, row, p, t('privs.cell', { priv: p, object: row.label })))));
  // only column-level privileges are enabled in column rows
  const columnRow = (col) => h('tr', { class: 'bg-surface-2/40' },
    h('th', { scope: 'row', class: 'sticky start-0 z-[1] bg-surface-2 px-2 py-1 text-start font-normal' },
      h('span', { class: 'block max-w-[16rem] truncate ps-9 font-mono text-[12px] text-muted', dir: 'ltr', title: col.label }, col.short)),
    names.map((p) => h('td', { class: 'px-1 py-1 text-center' }, columnPrivs.includes(p) ? privilegeCell(editor, col, p) : null)));

  return h('div', { class: 'card overflow-auto', dataset: { sk: caption } },
    h('table', { class: 'w-max min-w-full border-separate border-spacing-0 text-[12.5px]' },
      h('caption', { class: 'sr-only' }, caption),
      h('thead', {}, h('tr', {},
        h('th', { scope: 'col', class: 'sticky start-0 top-0 z-[2] border-b border-border bg-surface-2 px-2 py-1.5 text-start text-[12px] font-medium text-muted' }, t('privs.object')),
        names.map((p) => h('th', { scope: 'col', class: 'sticky top-0 z-[1] border-b border-border bg-surface-2 px-1.5 py-1.5 text-center font-mono text-[10.5px] font-medium whitespace-nowrap text-muted', title: model.describe(p) || p, dir: 'ltr' }, p)))),
      h('tbody', { class: '[&_td]:border-b [&_td]:border-border [&_th]:border-b [&_th]:border-border' },
        rows.flatMap((row) => [objectRow(row), ...(row.columns || []).map(columnRow)]))));
}

/**
 * Role list with checkboxes.
 * @param {PrivilegeEditor} editor
 * @param {string} title
 * @param {object[]} available
 * @param {Set<string>} granted    role keys, changed in place
 * @param {Set<string>|null} [defaults]  role keys active by default (MySQL / MariaDB), changed in place
 */
export function roleChecks({ model, readOnly, redraw, changed }, title, available, granted, defaults = null) {
  if (!available.length) return section(title, h('p', { class: 'text-[13px] text-muted' }, t('privs.roles.noneAvailable')));
  const single = model.features.default_roles === 'single';
  const legendId = uid('rl');
  const radioName = uid('dr');
  const update = () => { changed(); redraw(); };

  const defaultToggle = (k, label) => h('label', { class: 'flex items-center gap-1.5 text-[12px] text-muted' },
    h('input', { type: single ? 'radio' : 'checkbox', name: single ? radioName : null, class: 'checkbox', checked: defaults.has(k), disabled: readOnly || !granted.has(k), dataset: { fk: `rd|${k}` },
      'aria-label': t('privs.roles.defaultFor', { role: label }),
      onChange: (e) => { if (single) defaults.clear(); if (e.target.checked) defaults.add(k); else defaults.delete(k); update(); } }),
    t('privs.roles.default'));

  return h('fieldset', { class: 'card p-3', 'aria-labelledby': legendId },
    h('legend', { id: legendId, class: 'px-1 text-[13px] font-semibold' }, title),
    h('ul', { class: 'divide-y divide-border' }, available.map((r) => {
      const k = roleKey(r);
      const id = uid('ro');
      const label = roleLabel(r);
      return h('li', { class: 'flex min-h-10 flex-wrap items-center gap-2 py-1' },
        h('input', { id, type: 'checkbox', class: 'checkbox', checked: granted.has(k), disabled: readOnly, dataset: { fk: `r|${title}|${k}` },
          onChange: (e) => { if (e.target.checked) granted.add(k); else { granted.delete(k); defaults?.delete(k); } update(); } }),
        h('label', { for: id, class: 'min-w-0 flex-1 truncate font-mono text-[12.5px]', dir: 'ltr' }, label),
        r.predefined ? h('span', { class: 'badge' }, t('privs.roles.builtin')) : null,
        defaults ? defaultToggle(k, label) : null);
    })),
    defaults && single ? h('button', { type: 'button', class: 'btn btn-ghost btn-sm mt-2', disabled: readOnly || !defaults.size, onClick: () => { defaults.clear(); update(); } }, t('privs.roles.noDefault')) : null);
}

/**
 * Select for the database whose objects are edited (model.db); picks a default when none is set.
 * @param {PrivilegeEditor} editor
 * @param {() => void} [onSwitch]  another database was picked and is loaded
 */
export async function databasePicker({ model, redraw }, onSwitch) {
  const id = uid('db');
  const dbs = await getDatabases(model.conn).catch(() => []);
  const names = dbs.map((d) => d.name);
  if (model.db === null && names.length) {
    const current = model.state.current_database;
    model.db = names.includes(current) ? current : (names.find((n) => !SYSTEM_DB.test(n)) || names[0]);
  }
  const sel = h('select', { id, class: 'select max-w-xs', onChange: async () => {
    const db = sel.value;
    try {
      await model.ensureDb(db);
    } catch (e) {
      if (sel.value === db) { sel.value = model.db; toastError(e); }
      return;
    }
    if (sel.value !== db) return; // another one was picked meanwhile
    model.db = db;
    onSwitch?.();
    redraw();
  } }, names.map((n) => h('option', { value: n, selected: n === model.db }, n)));
  return h('div', { class: 'flex flex-wrap items-center gap-2' }, h('label', { class: 'label mb-0', for: id }, t('privs.pickDatabase')), sel);
}
