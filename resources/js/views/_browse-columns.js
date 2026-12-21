/**
 * Column visibility of the browse tab: the choice (saved in localStorage per server + database +
 * schema + table, or a ?cols= limit for this visit), its toolbar buttons and the "Columns" dialog.
 * @module views/_browse-columns
 */
import { h } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { openModal } from '../ui/modal.js';
import { t, plural, fmtNumber } from '../i18n/index.js';
import { storage } from '../store.js';
import { connections } from '../session.js';

const COLS_KEY = 'browse.hiddenColumns'; // {"driver|server|db|schema|table": [hidden column names]}
const COLS_MAX_TABLES = 200;
const COLS_SEARCH_FROM = 15;

/** Storage key of a table's choice. */
export function columnScope({ conn, db, schema, table }) {
  const meta = connections().find((c) => String(c.id) === String(conn));
  return [meta?.driver || '', meta?.server || meta?.preset || conn, db || '', schema || '', table].join('|');
}

function readHidden(scope) {
  const v = (storage.get(COLS_KEY, {}) || {})[scope];
  return Array.isArray(v) ? v.filter((x) => typeof x === 'string') : [];
}

function saveHidden(scope, hidden) {
  const all = { ...(storage.get(COLS_KEY, {}) || {}) };
  delete all[scope]; // re-insert last: the oldest tables are dropped first
  if (hidden.size) all[scope] = [...hidden];
  const keys = Object.keys(all);
  keys.slice(0, Math.max(0, keys.length - COLS_MAX_TABLES)).forEach((k) => { delete all[k]; });
  storage.set(COLS_KEY, all);
}

/**
 * Which columns are shown.
 * @param {object} o
 * @param {string} o.scope  columnScope()
 * @param {string[]|null} o.limit  ?cols= limit for this visit; replaced by the first saved choice
 * @param {() => string[]} o.names  all column names of the loaded page
 */
export function createColumnChoice({ scope, limit, names }) {
  let hidden = new Set(readHidden(scope));

  function save(next) {
    hidden = next;
    limit = null;
    saveHidden(scope, hidden);
  }
  const choice = {
    /** Visible column names for the grid (null = all). */
    visible() {
      if (limit) return limit;
      if (!hidden.size) return null;
      const shown = names().filter((n) => !hidden.has(n));
      return shown.length && shown.length < names().length ? shown : null;
    },
    /** Visible column names, spelled out. */
    shown: () => choice.visible() || names(),
    /** Number of columns hidden by the saved choice. */
    hiddenCount: () => (limit ? 0 : names().filter((c) => hidden.has(c)).length),
    isLimited: () => !!limit,
    clearLimit() { limit = null; },
    /** Save the visible set (replaces a ?cols= limit). */
    show(visible) {
      const keep = new Set(visible);
      save(new Set(names().filter((n) => !keep.has(n))));
    },
    reset() { save(new Set()); },
  };
  return choice;
}

/**
 * Toolbar buttons about columns: open the dialog, lift a ?cols= limit, and a chip that says so
 * when the rows are sorted by a hidden column (the header arrow is not visible; click removes
 * that sort).
 * @param {object} o
 * @param {ReturnType<typeof createColumnChoice>} o.choice
 * @param {() => {column: string}[]} o.order  current sort order
 * @param {() => void} o.onOpen
 * @param {() => void} o.onClearLimit
 * @param {() => void} o.onClearHiddenSort
 */
export function createColumnButtons({ choice, order, onOpen, onClearLimit, onClearHiddenSort }) {
  const hiddenCount = h('span', { class: 'badge badge-accent h-4 px-1 text-[10px]', hidden: true });
  const openBtn = h('button', { type: 'button', class: 'btn btn-sm max-sm:hidden', 'aria-haspopup': 'dialog', 'aria-label': t('browse.columns'), title: t('browse.columns'), onClick: onOpen },
    icon('eye-off'), h('span', { class: 'tb-label tb-label-low hidden 2xl:inline' }, t('browse.columns')), hiddenCount);
  const limitBtn = h('button', {
    type: 'button', class: 'btn btn-sm', hidden: !choice.isLimited(), title: t('tableSearch.showAllColumns'), 'aria-label': t('tableSearch.showAllColumns'),
    onClick: onClearLimit,
  }, icon('columns'), h('span', { class: 'tb-label tb-label-low hidden md:inline' }, t('tableSearch.showAllColumns')), icon('x', 'size-3.5'));
  const sortChipText = h('span', { class: 'hidden min-w-0 max-w-[12rem] truncate md:inline', dir: 'auto' });
  const sortChip = h('button', { type: 'button', class: 'btn btn-sm', hidden: true, onClick: onClearHiddenSort },
    icon('arrow-up-down'), sortChipText, icon('x', 'size-3.5'));

  function update() {
    const n = choice.hiddenCount();
    hiddenCount.hidden = !n;
    hiddenCount.textContent = String(n);
    const label = n ? `${t('browse.columns')} (${plural('browse.columnsHidden', n)})` : t('browse.columns');
    openBtn.title = label;
    openBtn.setAttribute('aria-label', label);
    limitBtn.hidden = !choice.isLimited();
    const vis = choice.visible();
    const hiddenSort = vis ? order().map((x) => x.column).filter((c) => !vis.includes(c)) : [];
    sortChip.hidden = !hiddenSort.length;
    if (hiddenSort.length) {
      const sortLabel = t('browse.sortedHidden', { columns: hiddenSort.join(', ') });
      sortChipText.textContent = sortLabel;
      sortChip.title = `${sortLabel} · ${t('browse.sortedHiddenClear')}`;
      sortChip.setAttribute('aria-label', sortChip.title);
    }
  }
  return { buttons: [openBtn, limitBtn, sortChip], update };
}

/**
 * Checklist of all columns; every change is applied (and saved) right away.
 * @param {object} o
 * @param {string} o.table
 * @param {{name: string, type?: string, primary?: boolean}[]} o.columns
 * @param {ReturnType<typeof createColumnChoice>} o.choice
 * @param {() => void} o.onChange  the choice changed: redraw
 */
export function openColumnsDialog({ table, columns, choice, onChange }) {
  const shown = new Set(choice.shown());
  const boxes = [];
  const count = h('p', { class: 'text-xs text-muted tabular-nums', 'aria-live': 'polite' });
  const sync = () => {
    const checked = boxes.filter((b) => b.input.checked);
    checked.forEach((b) => { b.input.disabled = checked.length === 1; }); // keep at least one column
    boxes.filter((b) => !b.input.checked).forEach((b) => { b.input.disabled = false; });
    count.textContent = t('browse.columnsShown', { n: fmtNumber(checked.length), total: fmtNumber(columns.length) });
  };
  const commit = () => {
    choice.show(boxes.filter((b) => b.input.checked).map((b) => b.name));
    onChange();
    sync();
  };
  const list = h('ul', { class: 'grid gap-0.5', 'aria-label': t('browse.columns') }, columns.map((c) => {
    const input = h('input', { type: 'checkbox', class: 'checkbox', checked: shown.has(c.name), onChange: commit });
    const li = h('li', {}, h('label', { class: 'flex min-h-9 cursor-pointer items-center gap-2.5 rounded-md px-2 py-1 hover:bg-surface-2' },
      input,
      c.primary ? icon('key-round', 'size-3 shrink-0 text-warning') : null,
      h('span', { class: 'min-w-0 flex-1 truncate text-[13px]', dir: 'auto' }, c.name),
      c.type ? h('span', { class: 'max-w-[40%] shrink-0 truncate font-mono text-[11px] text-subtle', dir: 'ltr' }, String(c.type).toLowerCase()) : null));
    boxes.push({ name: c.name, input, li });
    return li;
  }));
  const filterIn = columns.length > COLS_SEARCH_FROM ? h('input', {
    type: 'search', class: 'input input-sm w-full', placeholder: t('browse.columnsSearch'), 'aria-label': t('browse.columnsSearch'), dir: 'auto',
    onInput: () => {
      const q = filterIn.value.trim().toLowerCase();
      boxes.forEach((b) => { b.li.hidden = !!q && !b.name.toLowerCase().includes(q); });
    },
  }) : null;
  const showAll = h('button', { type: 'button', class: 'btn btn-sm', onClick: () => { boxes.forEach((b) => { if (!b.li.hidden) b.input.checked = true; }); commit(); } }, icon('eye'), t('browse.columnsShowAll'));
  const reset = h('button', { type: 'button', class: 'btn btn-sm btn-ghost me-auto', title: t('browse.columnsResetHint'), onClick: () => {
    choice.reset();
    onChange();
    boxes.forEach((b) => { b.input.checked = true; });
    sync();
  } }, icon('history'), t('browse.columnsReset'));
  let m;
  const done = h('button', { type: 'button', class: 'btn btn-primary btn-sm', onClick: () => m.close() }, t('browse.columnsDone'));
  m = openModal({
    title: t('browse.columnsTitle', { table }),
    size: 'sm',
    body: h('div', { class: 'grid gap-3' }, filterIn, count, list),
    actions: [reset, showAll, done],
    initialFocus: filterIn || boxes.find((b) => b.input.checked)?.input,
  });
  sync();
}
