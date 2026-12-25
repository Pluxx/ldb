/**
 * Rows of the sidebar tree and the keyboard navigation between them (roving tabindex).
 * @module layout/_tree-rows
 */
import { h, cls } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { t, fmtNumber } from '../i18n/index.js';

/** Indentation of the text rows (loading, error, empty) below a row of this level. */
const textIndent = (level) => ({ paddingInlineStart: `${0.4 + level * 0.85 + 1.25}rem` });

/**
 * One row with its (already rendered) children.
 * @param {object} o
 * @param {'db'|'schema'|'group'|'table'|'view'|'relation'|'routine'|'trigger'|'event'} o.kind
 * @param {string} o.label
 * @param {string} o.icon
 * @param {number} o.level  1 = top
 * @param {string} o.db
 * @param {string} [o.schema]
 * @param {string} [o.name]  object name
 * @param {string} [o.key]   identifies expandable rows and overloads
 * @param {string} [o.title]
 * @param {number} [o.count]
 * @param {string} [o.href]  a link; else the row toggles
 * @param {boolean} [o.current]
 * @param {boolean} [o.expandable]
 * @param {boolean} [o.open]
 * @param {boolean} [o.animate]  just opened / closed by the user
 * @param {() => void} [o.onToggle]
 * @param {HTMLElement[]|null} [o.children]
 */
export function treeRow(o) {
  const attrs = {
    class: cls('tree-row', o.current && 'is-current'),
    role: 'treeitem',
    tabindex: '-1',
    'aria-expanded': o.expandable ? String(!!o.open) : null,
    'aria-current': o.current ? 'page' : null,
    'aria-level': String(o.level),
    'data-tree-row': '1',
    'data-kind': o.kind,
    'data-db': o.db,
    'data-schema': o.schema ?? '',
    'data-name': o.name ?? '',
    'data-key': o.key ?? '',
    style: { paddingInlineStart: `${0.4 + (o.level - 1) * 0.85}rem` },
    title: o.title,
  };
  const chevron = o.expandable
    ? h('span', {
      class: 'hit-24 inline-flex size-4 items-center justify-center rounded-sm hover:bg-surface-3',
      'data-toggle': '1',
      onClick: (e) => { e.preventDefault(); e.stopPropagation(); o.onToggle(); },
    }, icon(o.open ? 'chevron-down' : 'chevron-right', 'size-3.5'))
    : h('span', { class: 'inline-block size-4' });
  const content = [
    chevron,
    icon(o.icon),
    h('span', { class: 'min-w-0 flex-1 truncate', dir: 'auto' }, o.label),
    o.count !== undefined && o.count !== null ? h('span', { class: 'tree-count ms-1 text-xs tabular-nums' }, fmtNumber(o.count)) : null,
  ];
  const row = o.href
    ? h('a', { ...attrs, href: o.href }, content)
    : h('button', { ...attrs, type: 'button', onClick: o.onToggle }, content);
  return h('li', { role: 'none', class: o.expandable ? (o.animate ? 'tree-toggled' : null) : o.current ? null : 'tree-leaf' }, row, o.children && o.open ? h('ul', { role: 'group', class: 'flex flex-col gap-px' }, o.children) : null);
}

/** Stand-in for children that are loading or failed to load. */
export function statusRow(state, level, retry) {
  if (state instanceof Error) {
    return h('li', { role: 'none', class: 'flex items-center gap-2 py-1 text-xs text-danger', style: textIndent(level) },
      h('span', { class: 'truncate', title: state.message }, t('sidebar.loadError')),
      h('button', { type: 'button', class: 'underline', onClick: retry }, t('common.retry')));
  }
  return h('li', { role: 'none', class: 'py-1 text-xs text-muted', style: textIndent(level) }, h('span', { class: 'skeleton inline-block h-3 w-24 align-middle' }));
}

export const noObjectsRow = (level) => h('li', { role: 'none', class: 'py-1 text-xs text-muted', style: textIndent(level) }, t('sidebar.noObjects'));

/** Identity of a row across re-renders. */
export const rowId = (x) => `${x.dataset.kind}|${x.dataset.db}|${x.dataset.schema}|${x.dataset.name}|${x.dataset.key}`;
/** Visible rows in display order. */
export const rowsOf = (tree) => [...tree.querySelectorAll('[data-tree-row]')];

/**
 * Arrows, Home / End and Space in the tree (left / right mirrored in RTL).
 * @param {HTMLElement} tree
 * @param {() => void} onLeaveTop  ArrowUp on the first row
 */
export function bindTreeKeys(tree, onLeaveTop) {
  tree.addEventListener('keydown', (e) => {
    const cur = e.target.closest('[data-tree-row]');
    if (!cur) return;
    const rows = rowsOf(tree);
    const i = rows.indexOf(cur);
    const rtl = document.documentElement.dir === 'rtl';
    const expandKey = rtl ? 'ArrowLeft' : 'ArrowRight';
    const collapseKey = rtl ? 'ArrowRight' : 'ArrowLeft';
    const expanded = cur.getAttribute('aria-expanded'); // null: not expandable
    const toggle = () => cur.querySelector('[data-toggle]')?.click();
    const focus = (row) => { if (!row) return; rows.forEach((r) => { r.tabIndex = -1; }); row.tabIndex = 0; row.focus(); };
    if (e.key === 'ArrowDown') { e.preventDefault(); focus(rows[i + 1]); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); if (i === 0) onLeaveTop(); else focus(rows[i - 1]); }
    else if (e.key === 'Home') { e.preventDefault(); focus(rows[0]); }
    else if (e.key === 'End') { e.preventDefault(); focus(rows[rows.length - 1]); }
    else if (e.key === expandKey) {
      e.preventDefault();
      if (expanded === 'false') toggle();
      else if (expanded === 'true') focus(rows[i + 1]);
    } else if (e.key === collapseKey) {
      e.preventDefault();
      if (expanded === 'true') toggle();
      else focus(cur.parentElement?.parentElement?.closest('li')?.querySelector('[data-tree-row]')); // parent
    } else if (e.key === ' ' && expanded !== null) {
      e.preventDefault();
      toggle();
    }
  });
}
