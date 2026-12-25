/**
 * Virtualized data grid for result sets and table browsing.
 *
 * - sticky header and sticky key column (first primary-key column is moved to the front)
 * - row virtualization (fixed row height; scrolling keeps the rows that stay visible and only adds /
 *   removes rows at the edges), horizontal scroll on narrow screens
 * - column resize (pointer drag, RTL aware), sort by header click (Shift+click = multi sort)
 * - typed cell rendering: NULL badge, end-aligned numbers, JSON viewer, binary badge,
 *   long-text truncation with an expand button, dir="auto" cells, FK links
 * - inline edit: double-click / Enter / F2, Enter or Tab commits, Esc cancels, blur commits
 * - row selection: checkboxes, Shift-range, Space, Ctrl/Cmd+A
 * - copy: Ctrl/Cmd+C, context menu (cell, rows as TSV / JSON / multi-row SQL INSERT, a column's
 *   values as an `IN (…)` list; literals per dialect, see ui/sqlliteral.js)
 * - header context menu (copy the column as IN list + caller items, e.g. "Hide column")
 * - selection statistics bar: with 2+ selected rows, count / non-null / sum / avg / min / max of
 *   the active column over the selected (loaded) rows (ui/selstats.js)
 * - record view: one row vertically with previous / next (ui/recordview.js)
 * - keyboard navigation (arrows, Home/End, PageUp/PageDown, Ctrl+Home/End) with a roving tabindex
 *   (one tab stop; header row = row -1, checkbox column = column -1), empty and loading states
 * - pending-change states (rowLabel/cellLabel) are exposed as visually hidden text, not only colour
 *
 * This file renders the rows and wires pointer, focus, keyboard and menus; data, selection, header,
 * cell values, copying and the statistics bar are in ui/_grid-*.js.
 * @module ui/datagrid
 */
import { h, cls, uid, modKey } from './dom.js';
import { bindContextMenu } from './menu.js';
import { toast, toastError } from './toast.js';
import { spinner, emptyState } from './feedback.js';
import { t } from '../i18n/index.js';
import { dialectOf } from './sqlliteral.js';
import { openRecordView } from './recordview.js';
import { GridModel } from './_grid-model.js';
import { RowSelection } from './_grid-selection.js';
import { createGridHeader } from './_grid-header.js';
import { createStatsBar } from './_grid-stats.js';
import { createGridCopy } from './_grid-copy.js';
import { canView, createCellInput, fillCell, isBinary, isJsonColumn, openValue, sameAsEdited } from './_grid-cells.js';

const OVERSCAN = 12;

/**
 * @typedef {object} GridColumn
 * @property {string} name
 * @property {string} [type]
 * @property {boolean} [nullable]
 * @property {boolean} [primary]
 * @property {{table: string, column: string}|null} [fk]
 */

/**
 * @typedef {object} DataGrid
 * @property {HTMLElement} el
 * @property {(d: {columns?: GridColumn[], rows: any[][], sort?: {column:string,dir:'ASC'|'DESC'}[], visible?: string[]|null, scrollTop?: number}) => void} setData
 *   `scrollTop` moves the rows to an offset (0 = back to the first row, e.g. another page)
 *   `visible` limits the displayed columns by name (null shows all; omit to keep the current choice)
 * @property {(loading: boolean) => void} setLoading
 * @property {() => number[]} getSelection       selected data-row indexes
 * @property {() => any[][]} getSelectedRows
 * @property {() => void} clearSelection
 * @property {(i: number) => any[]} getRow
 * @property {(i: number, row: any[]) => void} updateRow
 * @property {() => void} redraw                 re-render visible rows (row/cell classes changed)
 * @property {(indexes: number[]) => void} setSelection
 * @property {() => GridColumn[]} getColumns
 * @property {() => void} focus
 * @property {() => {row: number|null, col: number|null}} getActive  data row / data column of the active cell
 * @property {() => boolean} isEditing           an inline editor is open
 * @property {(di?: number) => void} openRecord  record view of a data row (default: the active row)
 * @property {(text: string|null) => void} setEmptyMessage  empty-state text (null = default)
 * @property {() => void} destroy
 */

/**
 * Create a data grid.
 * @param {object} o
 * @param {GridColumn[]} o.columns
 * @param {any[][]} [o.rows]
 * @param {boolean} [o.selectable=true]  checkbox column
 * @param {boolean|((col: GridColumn) => boolean)} [o.editable=false]
 * @param {{column: string, dir: 'ASC'|'DESC'}[]} [o.sort]
 * @param {(sort: {column: string, dir: 'ASC'|'DESC'}[]) => void} [o.onSort]  server-side sort; omit for local sort
 * @param {(rowIndex: number, colIndex: number, value: string|null, originalRow: any[]) => Promise<void>} [o.onEdit]
 *   persist a cell edit; `originalRow` holds the values before the edit (use it for the key). Throw to reject.
 * @param {(col: GridColumn, value: any, rowIndex: number) => void} [o.onFkClick]
 * @param {(indexes: number[]) => void} [o.onSelectionChange]
 * @param {(rowIndex: number) => void} [o.onRowOpen]  Enter on a non-editable grid
 * @param {(indexes: number[]) => void} [o.onDeleteKey]
 * @param {(indexes: number[], colIndex: number) => import('./menu.js').MenuItem[]} [o.rowMenu]  extra context-menu items
 * @param {(rowIndex: number) => string|null} [o.rowClass]  extra <tr> classes (e.g. pending-change state)
 * @param {(rowIndex: number, colIndex: number) => string|null} [o.cellClass]  extra <td> classes
 * @param {(rowIndex: number) => string|null} [o.rowLabel]  screen-reader text for a row state (e.g. "deleted")
 * @param {(rowIndex: number, colIndex: number) => string|null} [o.cellLabel]  screen-reader text for a cell state
 * @param {(rowIndex: number, colIndex: number) => boolean} [o.onCellEscape]  Esc on the active cell
 *   (not editing); return true when handled (e.g. a pending edit was reverted)
 * @param {string} [o.tableName]  used by "Copy as SQL INSERT"
 * @param {string} [o.quote='`']  identifier quote for SQL copy (used to guess the dialect without o.dialect)
 * @param {'mysql'|'pgsql'|'sqlite'|'sqlsrv'} [o.dialect]  SQL literal dialect for copy actions
 * @param {(colIndex: number) => import('./menu.js').MenuItem[]} [o.headerMenu]  extra header context-menu items
 * @param {boolean} [o.stats=true]  selection statistics bar (selectable grids)
 * @param {object} [o.record]  record view options
 * @param {string} [o.record.title]  dialog title (default: tableName)
 * @param {(rowIndex: number) => boolean} [o.record.canEdit]  show "Edit" for the row
 * @param {(rowIndex: number) => void} [o.record.onEdit]  "Edit" action (the dialog closes first)
 * @param {{can: (dir: 1|-1) => boolean, blocked?: () => string|null, go: (dir: 1|-1) => Promise<boolean>}} [o.record.pageNav]
 *   paged data: previous / next at the ends load the neighbouring page (`go` resolves true when shown)
 * @param {string} [o.emptyMessage]
 * @param {string} [o.ariaLabel]
 * @param {string} [o.className]
 * @returns {DataGrid}
 */
export function createDataGrid(o) {
  const gid = uid('dg');
  const selectable = o.selectable !== false;
  const dialect = dialectOf(o.dialect, o.quote);
  const statsOn = selectable && o.stats !== false;
  const model = new GridModel({ selectable, localSort: !o.onSort, sort: o.sort });
  const selection = new RowSelection(model);
  const copy = createGridCopy(model, { table: o.tableName, dialect });
  let active = { r: 0, c: 0 }; // display position; r = -1 header row, c = -1 checkbox column
  let editing = null;          // open inline editor
  let RH = 32;                 // row height (px), calibrated on real rows
  let rendered = [-1, -1];     // display rows in <tbody>: [first, last)
  let initialized = false;

  /** Absolute row offset of the first data row (browse passes the page offset). */
  const rowOffset = () => Math.max(0, Number(typeof o.rowOffset === 'function' ? o.rowOffset() : o.rowOffset) || 0);
  const header = createGridHeader(model, {
    selectAll(checked) {
      if (checked) selection.selectAll(); else selection.clear();
      selectionChanged();
    },
    sort: toggleSort,
    resize: syncTableWidth,
  });
  const tbody = h('tbody');
  const hint = h('span', { id: `${gid}-hint`, class: 'sr-only' }, t('a11y.gridHint'));
  const table = h('table', { class: 'dg-table', role: 'grid', 'aria-label': o.ariaLabel, 'aria-describedby': hint.id, 'aria-multiselectable': selectable ? 'true' : null }, header.colgroup, h('thead', {}, header.row), tbody);
  // The scroll box is only a tab stop while the active cell is not rendered (virtualized away / no rows).
  const scroll = h('div', { class: 'dg-scroll min-h-0 flex-1', tabindex: '0' }, table, hint);
  const overlay = h('div', { class: 'pointer-events-none absolute inset-x-0 bottom-0 top-9 flex items-start justify-center', hidden: true });
  const stats = createStatsBar();
  const el = h('div', { class: cls('relative flex min-h-0 flex-col bg-surface', o.className), 'data-testid': 'datagrid' }, scroll, stats.el, overlay);

  const isRtl = () => document.documentElement.dir === 'rtl';
  const canEdit = (ci) => {
    if (!o.onEdit) return false;
    if (typeof o.editable === 'function') return o.editable(model.columns[ci]);
    return !!o.editable;
  };
  /** Data behind a display position. */
  const cellAt = (r, dc) => {
    const di = model.order[r];
    const ci = model.display[dc];
    return { di, ci, col: model.columns[ci], value: model.rows[di][ci] };
  };

  /* ------------------------------------------------------------ data */
  function setData(d) {
    commitEdit(false);
    const { newColumns, relayout } = model.update(d);
    if (newColumns) selection.clear();
    if (relayout) active = { r: 0, c: 0 };
    selection.trim();
    selection.anchor = null; // a display position of the rows before
    active.r = Math.min(active.r, Math.max(0, model.rows.length - 1));
    renderHead();
    rendered = [-1, -1];
    renderBody(true);
    if (d.scrollTop !== undefined && scroll.scrollTop !== d.scrollTop) { scroll.scrollTop = d.scrollTop; renderBody(); }
    updateOverlay();
    if (initialized) emitSelection(); else header.syncSelectAll(selection.size);
    updateStats();
  }

  function toggleSort(name, multi) {
    model.cycleSort(name, multi);
    if (o.onSort) o.onSort([...model.sort]);
    else { model.sortRows(); selection.anchor = null; renderHead(); renderBody(true); }
  }

  /* ------------------------------------------------------------ header */
  function renderHead() {
    const hadFocus = header.row.contains(document.activeElement);
    header.render();
    syncTableWidth();
    table.setAttribute('aria-colcount', String(model.display.length + model.leadCols));
    header.syncSelectAll(selection.size);
    syncTabStop(hadFocus);
  }

  function syncTableWidth() {
    table.style.width = `${model.totalWidth()}px`;
  }

  /* ------------------------------------------------------------ body */
  function renderBody(force = false) {
    if (editing) return;
    const hadFocus = tbody.contains(document.activeElement);
    const total = model.order.length;
    const viewH = scroll.clientHeight || 600;
    const top = Math.min(scroll.scrollTop, Math.max(0, total * RH - viewH)); // fewer rows than before: the browser scrolls up only afterwards
    const first = Math.max(0, Math.floor(top / RH) - OVERSCAN);
    const last = Math.min(total, Math.ceil((top + viewH) / RH) + OVERSCAN);
    if (!force && first === rendered[0] && last === rendered[1]) return;
    const [from, to] = rendered;
    rendered = [first, last];
    if (!force && first < to && last > from) {
      shiftRows(from, to);
    } else {
      rebuildRows();
      if (calibrateRowHeight()) { renderBody(true); if (hadFocus) focusActive(); return; }
    }
    syncTabStop(hadFocus);
  }

  /** Scrolled from the rows [from, to) to `rendered`: reuse the rows that stay. */
  function shiftRows(from, to) {
    const [first, last] = rendered;
    const topSpacer = tbody.firstChild;
    const bottomSpacer = tbody.lastChild;
    for (let r = from; r < Math.min(first, to); r++) topSpacer.nextSibling.remove();
    for (let r = to; r > Math.max(last, from); r--) bottomSpacer.previousSibling.remove();
    const above = topSpacer.nextSibling;
    for (let r = first; r < from; r++) tbody.insertBefore(renderRow(r), above);
    for (let r = Math.max(to, first); r < last; r++) tbody.insertBefore(renderRow(r), bottomSpacer);
    topSpacer.firstChild.style.height = `${first * RH}px`;
    bottomSpacer.firstChild.style.height = `${(model.order.length - last) * RH}px`;
  }

  function rebuildRows() {
    const [first, last] = rendered;
    const total = model.order.length;
    const span = model.display.length + model.leadCols;
    const frag = document.createDocumentFragment();
    frag.appendChild(spacer(first * RH, span));
    for (let r = first; r < last; r++) frag.appendChild(renderRow(r));
    frag.appendChild(spacer((total - last) * RH, span));
    tbody.replaceChildren(frag);
    const off = rowOffset();
    const tot = o.rowTotal?.();
    table.setAttribute('aria-rowcount', String((Number.isFinite(tot) ? tot : off + total) + 1));
  }

  /** Measure the row height once real rows exist (touch devices use taller rows). True when it changed. */
  function calibrateRowHeight() {
    if (rendered[0] >= rendered[1]) return false;
    const real = tbody.children[1].getBoundingClientRect().height;
    if (real <= 0 || Math.abs(real - RH) <= 0.5) return false;
    RH = real;
    return true;
  }

  function spacer(height, span) {
    return h('tr', { 'aria-hidden': 'true' }, h('td', { colspan: String(span), style: { height: `${height}px`, padding: '0', border: '0' } }));
  }

  function renderRow(r) {
    const di = model.order[r];
    const tr = h('tr', { role: 'row', class: o.rowClass?.(di) || null, 'aria-rowindex': String(rowOffset() + r + 2), 'aria-selected': selectable ? String(selection.has(di)) : null, 'data-r': String(r) });
    const rowState = o.rowLabel?.(di) || null;
    if (selectable) tr.appendChild(renderCheckCell(r, di, rowState));
    model.display.forEach((ci, dc) => tr.appendChild(renderCell(r, dc, di, ci, rowState)));
    return tr;
  }

  function renderCheckCell(r, di, rowState) {
    const label = t('grid.selectRow', { n: r + 1 });
    const isActive = active.r === r && active.c === -1;
    return h('td', { class: 'dg-sticky', style: { insetInlineStart: '0px', padding: '0' }, role: 'gridcell', 'aria-colindex': '1' },
      h('div', { class: 'flex h-full items-center justify-center' },
        h('input', { type: 'checkbox', class: 'checkbox', checked: selection.has(di), tabindex: isActive ? '0' : '-1', 'aria-label': rowState ? `${label}, ${rowState}` : label, 'data-check': '1' })));
  }

  function renderCell(r, dc, di, ci, rowState) {
    const v = model.rows[di][ci];
    const c = model.columns[ci];
    const numeric = model.numeric[ci];
    const isActive = active.r === r && active.c === dc;
    const td = h('td', {
      role: 'gridcell',
      id: `${gid}-${r}-${dc}`,
      tabindex: isActive ? '0' : '-1',
      'aria-colindex': String(dc + 1 + model.leadCols),
      'data-c': String(dc),
      'data-col': c.name, // test hook (E2E)
      dir: 'auto',
      class: cls(
        numeric && v !== null && typeof v !== 'object' && 'dg-num',
        (isJsonColumn(c) || numeric) && 'dg-mono',
        dc === 0 && 'dg-sticky dg-sticky-last',
        isActive && 'dg-active',
        o.cellClass?.(di, ci),
      ),
      style: dc === 0 ? { insetInlineStart: `${model.leadWidth}px` } : null,
      'aria-readonly': canEdit(ci) ? null : 'true',
    });
    fillCell(td, v, c, !!o.onFkClick);
    const state = [dc === 0 ? rowState : null, o.cellLabel?.(di, ci)].filter(Boolean).join(', ');
    if (state) td.appendChild(h('span', { class: 'sr-only' }, ` (${state})`));
    return td;
  }

  function cellEl(r, dc) {
    return document.getElementById(`${gid}-${r}-${dc}`);
  }
  /** Focusable element of a grid position: header (r = -1) button / select-all, row checkbox (c = -1) or cell. */
  function focusEl(r, c) {
    if (r < 0) return header.row.querySelector(`[data-hc="${c}"]`);
    if (c < 0) return tbody.querySelector(`tr[data-r="${r}"] input[data-check]`);
    return cellEl(r, c);
  }
  /** Roving tabindex: only the active position is tabbable; the scroll box stands in when it isn't rendered. */
  let tabStop = null;
  function syncTabStop(refocus) {
    const cur = focusEl(active.r, active.c);
    if (tabStop !== cur) tabStop?.setAttribute('tabindex', '-1');
    tabStop = cur;
    if (cur) cur.setAttribute('tabindex', '0');
    scroll.setAttribute('tabindex', cur ? '-1' : '0');
    if (refocus && document.activeElement !== (cur || scroll)) (cur || scroll).focus({ preventScroll: true });
  }
  function focusActive() { syncTabStop(true); }

  /* ------------------------------------------------------------ selection */
  function emitSelection() {
    header.syncSelectAll(selection.size);
    updateStats();
    o.onSelectionChange?.(selection.list());
  }
  /** Show the selection on the rendered rows without rebuilding them. */
  function syncSelection() {
    for (const tr of tbody.children) {
      if (tr.dataset.r === undefined) continue;
      const on = selection.has(model.order[tr.dataset.r]);
      tr.setAttribute('aria-selected', String(on));
      const cb = tr.querySelector('input[data-check]');
      if (cb) cb.checked = on;
    }
  }
  function selectionChanged() {
    syncSelection();
    emitSelection();
  }
  function toggleRow(r, shift) {
    selection.toggle(r, shift);
    selectionChanged();
  }

  /** Statistics of the selected rows in the active cell's column (first column from the checkbox). */
  function updateStats() {
    if (!statsOn) return;
    const { display, columns, rows } = model;
    const ci = display.length ? display[Math.max(0, Math.min(display.length - 1, active.c))] : -1;
    if (selection.size < 2 || !columns[ci]) { stats.hide(); return; }
    stats.show(ci, columns[ci], selection.list().map((i) => rows[i]?.[ci]));
  }

  /* ------------------------------------------------------------ active cell */
  function setActive(r, c, { scrollTo = true } = {}) {
    if (!model.display.length) return;
    const focused = scroll.contains(document.activeElement) && !editing;
    r = Math.max(-1, Math.min(model.order.length - 1, r));
    c = Math.max(selectable ? -1 : 0, Math.min(model.display.length - 1, c));
    cellEl(active.r, active.c)?.classList.remove('dg-active');
    const colChanged = c !== active.c;
    active = { r, c };
    if (scrollTo) scrollIntoView(r, c);
    renderBody();
    cellEl(r, c)?.classList.add('dg-active');
    syncTabStop(focused);
    if (colChanged) updateStats();
  }
  function scrollIntoView(r, c) {
    const { widths, display } = model;
    const headH = header.row.getBoundingClientRect().height || RH;
    const y = r * RH;
    const viewH = scroll.clientHeight - headH;
    if (r >= 0) {
      if (y < scroll.scrollTop) scroll.scrollTop = y;
      else if (y + RH > scroll.scrollTop + viewH) scroll.scrollTop = y + RH - viewH;
    }
    if (c <= 0) return;
    const stickyW = model.leadWidth + widths[display[0]];
    let x = stickyW;
    for (let k = 1; k < c; k++) x += widths[display[k]];
    const w = widths[display[c]];
    const viewW = scroll.clientWidth;
    const rtl = isRtl();
    const cur = rtl ? -scroll.scrollLeft : scroll.scrollLeft; // RTL scrollLeft is negative in modern browsers
    let next = cur;
    if (x - stickyW < cur) next = x - stickyW;
    else if (x + w > cur + viewW) next = x + w - viewW;
    if (next !== cur) scroll.scrollLeft = rtl ? -next : next;
  }

  /* ------------------------------------------------------------ editing */
  function startEdit(r, dc) {
    if (editing || r < 0 || dc < 0) return;
    const { di, ci, col, value } = cellAt(r, dc);
    if (!canEdit(ci)) {
      if (o.onRowOpen) o.onRowOpen(di);
      return;
    }
    if (isBinary(value)) { toast.info(t('grid.binaryNotEditable')); return; }
    setActive(r, dc);
    const td = cellEl(r, dc);
    if (!td) return;
    const input = createCellInput(value, col, { cancel: cancelEdit, commit: commitEdit });
    td.classList.add('dg-editing');
    td.replaceChildren(input);
    editing = { r, dc, di, ci, input, td, original: value, top: scroll.scrollTop, left: scroll.scrollLeft };
    input.focus({ preventScroll: true });
    input.select();
  }

  function cancelEdit() {
    if (!editing) return;
    const { r, dc } = editing;
    editing = null;
    renderBody(true);
    setActive(r, dc, { scrollTo: false });
    focusActive();
  }

  async function commitEdit(refocus, move) {
    if (!editing) return;
    const ed = editing;
    editing = null;
    const val = ed.input.value;
    renderBody(true);
    if (refocus) {
      focusActive();
      if (move === 'down') setActive(ed.r + 1, ed.dc);
      else if (move === 'next') setActive(ed.r, ed.dc + 1);
      else if (move === 'prev') setActive(ed.r, ed.dc - 1);
      else setActive(ed.r, ed.dc);
    }
    if (sameAsEdited(ed.original, val)) return;
    await saveValue(ed.di, ed.ci, val);
  }

  async function saveValue(di, ci, val) {
    const row = model.rows[di];
    const snapshot = [...row];
    const prev = row[ci];
    const next = typeof prev === 'number' && val !== null && val !== '' && !Number.isNaN(Number(val)) ? Number(val) : val;
    row[ci] = next;
    renderBody(true);
    updateStats();
    const td = cellEl(model.order.indexOf(di), model.display.indexOf(ci));
    td?.classList.add('dg-dirty');
    try {
      await o.onEdit(di, ci, val, snapshot);
      td?.classList.remove('dg-dirty');
    } catch (e) {
      // on the row itself: the grid may show other rows by now, or the cell was edited again
      if (row[ci] === next) row[ci] = prev;
      renderBody(true);
      updateStats();
      toastError(e, t('grid.saveFailed'));
    }
  }

  /* ------------------------------------------------------------ record view */
  /** Record view of a data row; previous / next follow the displayed order. */
  function openRecord(di) {
    const { rows, order } = model;
    if (!rows.length) return;
    let r = di === undefined ? Math.max(0, active.r) : order.indexOf(di);
    if (r < 0) r = 0;
    const rec = o.record || {};
    openRecordView({
      title: rec.title || o.tableName || t('grid.record'),
      columns: model.columns,
      count: () => model.order.length,
      index: r,
      offset: rowOffset,
      total: () => (o.rowTotal ? o.rowTotal() : model.order.length),
      // browse: previous / next continue on the neighbouring page (the caller loads it)
      pageNav: rec.pageNav ? {
        can: rec.pageNav.can,
        blocked: rec.pageNav.blocked,
        go: async (dir) => ((await rec.pageNav.go(dir)) ? (dir > 0 ? 0 : model.order.length - 1) : null),
      } : undefined,
      getRow: (k) => model.rows[model.order[k]],
      onFkClick: o.onFkClick ? (col, value, k) => o.onFkClick(col, value, model.order[k]) : undefined,
      canEdit: rec.onEdit ? (k) => (rec.canEdit ? rec.canEdit(model.order[k]) : true) : undefined,
      onEdit: rec.onEdit ? (k) => rec.onEdit(model.order[k]) : undefined,
      onIndex: (k) => { if (k !== active.r) setActive(k, Math.max(0, active.c), { scrollTo: true }); },
    });
  }

  /* ------------------------------------------------------------ pointer and focus */
  scroll.addEventListener('scroll', () => {
    // a late scroll event from bringing the cell into view (RTL) must not close the fresh editor
    if (editing && (Math.abs(scroll.scrollTop - editing.top) > 1 || Math.abs(scroll.scrollLeft - editing.left) > 1)) commitEdit(false);
    renderBody();
  }, { passive: true });

  tbody.addEventListener('click', (e) => {
    const tr = e.target.closest('tr[data-r]');
    if (!tr) return;
    const r = Number(tr.dataset.r);
    if (e.target.closest('[data-check]')) { setActive(r, -1, { scrollTo: false }); toggleRow(r, e.shiftKey); return; }
    const td = e.target.closest('td[data-c]');
    if (!td || editing?.td === td) return;
    const dc = Number(td.dataset.c);
    if (e.target.closest('[data-fk]')) { const { di, col, value } = cellAt(r, dc); o.onFkClick?.(col, value, di); return; }
    if (e.target.closest('[data-expand]')) { const { col, value } = cellAt(r, dc); openValue(value, col); return; }
    if (e.shiftKey && selectable) {
      selection.clear();
      selection.addRange(selection.anchor ?? Math.max(0, active.r), r);
      selectionChanged();
    } else if (modKey(e) && selectable) {
      toggleRow(r, false);
    } else {
      selection.anchor = r;
    }
    setActive(r, dc, { scrollTo: false });
    focusActive();
  });

  // keep the roving position in sync with real focus (clicks, header buttons, checkboxes)
  table.addEventListener('focusin', (e) => {
    const x = e.target;
    let r;
    let c;
    if (x.dataset?.hc !== undefined) { r = -1; c = Number(x.dataset.hc); }
    else if (x.matches?.('input[data-check]')) { r = Number(x.closest('tr').dataset.r); c = -1; }
    else if (x.matches?.('td[data-c]')) { r = Number(x.closest('tr').dataset.r); c = Number(x.dataset.c); }
    else return;
    if (r === active.r && c === active.c) return;
    cellEl(active.r, active.c)?.classList.remove('dg-active');
    const colChanged = c !== active.c;
    active = { r, c };
    cellEl(r, c)?.classList.add('dg-active');
    syncTabStop(false);
    if (colChanged) updateStats();
  });

  tbody.addEventListener('dblclick', (e) => {
    const td = e.target.closest('td[data-c]');
    const tr = e.target.closest('tr[data-r]');
    if (!td || !tr || e.target.closest('button,input,textarea')) return;
    startEdit(Number(tr.dataset.r), Number(td.dataset.c));
  });

  /* ------------------------------------------------------------ keyboard */
  /** Position a navigation key leads to (setActive clamps it), or null for other keys. */
  function keyTarget(e) {
    const { r, c } = active;
    const ahead = isRtl() ? -1 : 1;
    const pageRows = () => Math.max(1, Math.floor(scroll.clientHeight / RH) - 2);
    switch (e.key) {
      case 'ArrowDown': return [r + 1, c];
      case 'ArrowUp': return [r - 1, c];
      case 'ArrowRight': return [r, c + ahead];
      case 'ArrowLeft': return [r, c - ahead];
      case 'Home': return [modKey(e) ? 0 : r, 0];
      case 'End': return [modKey(e) ? model.order.length - 1 : r, model.display.length - 1];
      case 'PageDown': return [Math.max(0, r + pageRows()), c];
      case 'PageUp': return [Math.max(0, r - pageRows()), c];
      default: return null;
    }
  }

  /** Shift+Up / Down: the selection becomes the range from the anchor to the new row. */
  function extendSelection(nr) {
    if (!selectable || active.r < 0 || nr < 0) return;
    if (selection.anchor === null) selection.anchor = active.r;
    selection.clear();
    selection.addRange(selection.anchor, Math.max(0, Math.min(model.order.length - 1, nr)));
    emitSelection();
    syncSelection();
  }

  function copyShortcut(e) {
    if (window.getSelection()?.toString()) return; // the browser copies the marked text
    e.preventDefault();
    if (selection.size) copy.rows(selection.list(), 'tsv');
    else copy.value(cellAt(active.r, active.c).value);
  }

  scroll.addEventListener('keydown', (e) => {
    if (editing || e.target.closest('.dg-editor')) return;
    // header buttons / checkboxes keep their native Enter / Space
    if ((e.key === 'Enter' || e.key === ' ') && /^(BUTTON|INPUT)$/.test(e.target.tagName)) return;
    const target = keyTarget(e);
    if (target) {
      e.preventDefault();
      if (e.shiftKey && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) extendSelection(target[0]);
      setActive(target[0], target[1]);
      return;
    }
    const { r, c } = active;
    const onRow = model.order.length > 0 && r >= 0;
    const onCell = onRow && c >= 0;
    switch (e.key) {
      case 'Enter':
      case 'F2': e.preventDefault(); if (onRow) startEdit(r, c); break;
      case ' ':
        if (selectable && onRow) { e.preventDefault(); toggleRow(r, e.shiftKey); }
        break;
      case 'Escape':
        if (onCell && o.onCellEscape?.(model.order[r], model.display[c])) { e.preventDefault(); break; }
        if (selection.size) { e.preventDefault(); selection.clear(); selectionChanged(); }
        break;
      case 'Delete':
        if (o.onDeleteKey && onRow) { e.preventDefault(); o.onDeleteKey(selection.targets(r)); }
        break;
      case 'a':
      case 'A':
        if (modKey(e) && selectable) { e.preventDefault(); selection.selectAll(); selectionChanged(); }
        break;
      case 'c':
      case 'C':
        if (modKey(e) && onCell) copyShortcut(e);
        break;
      default:
    }
  });

  /* ------------------------------------------------------------ context menus */
  function cellMenu(r, dc) {
    const { di, ci, col, value } = cellAt(r, dc);
    const idx = selection.targets(r);
    const items = [
      { label: t('grid.copyCell'), icon: 'copy', onSelect: () => copy.value(value) },
      { label: idx.length > 1 ? t('grid.copyRowsTsv', { n: idx.length }) : t('grid.copyRowTsv'), icon: 'table-2', onSelect: () => copy.rows(idx, 'tsv') },
      { label: t('grid.copyJson'), icon: 'braces', onSelect: () => copy.rows(idx, 'json') },
      { label: t('grid.copySql'), icon: 'code', onSelect: () => copy.rows(idx, 'sql') },
      { label: t('grid.copyInList', { column: col.name }), icon: 'list-filter', dir: 'auto', onSelect: () => copy.inList(ci, idx) },
      { separator: true },
      { label: t('grid.viewValue'), icon: 'maximize', disabled: !canView(value), onSelect: () => { const cur = cellAt(r, dc); openValue(cur.value, cur.col); } },
      { label: t('grid.viewRecord'), icon: 'file-text', onSelect: () => openRecord(di) },
    ];
    if (col.fk && o.onFkClick && value !== null) items.push({ label: t('grid.followFk', { table: col.fk.table }), icon: 'arrow-right', onSelect: () => o.onFkClick(col, value, di) });
    if (canEdit(ci)) {
      items.push({ label: t('grid.editCell', { column: col.name }), icon: 'pencil', onSelect: () => startEdit(model.order.indexOf(di), dc) });
      if (col.nullable !== false && value !== null) items.push({ label: t('grid.setNull'), icon: 'eraser', onSelect: () => saveValue(di, ci, null) });
    }
    return withExtra(items, o.rowMenu?.(idx, ci, value));
  }

  /** The column's values as an IN list (selected rows, else all loaded rows) + caller items. */
  function headerMenu(ci) {
    const idx = selection.size ? selection.list() : model.rows.map((_, i) => i);
    return withExtra([
      { header: [model.columns[ci].name, model.columns[ci].comment].filter(Boolean).join(': '), dir: 'auto' },
      { label: selection.size ? t('grid.copyInListSelected') : t('grid.copyInListAll'), icon: 'list-filter', disabled: !model.rows.length, onSelect: () => copy.inList(ci, idx) },
      { label: t('grid.fitWidth'), icon: 'unfold-horizontal', onSelect: () => header.fit(ci) },
    ], o.headerMenu?.(ci));
  }

  const withExtra = (items, extra) => (extra?.length ? [...items, { separator: true }, ...extra] : items);

  bindContextMenu(tbody, (e) => {
    const tr = e.target?.closest?.('tr[data-r]');
    const td = e.target?.closest?.('td[data-c]');
    if (!tr) return null;
    const r = Number(tr.dataset.r);
    const dc = td ? Number(td.dataset.c) : Math.max(0, active.c);
    if (!selection.has(model.order[r])) setActive(r, dc, { scrollTo: false });
    return cellMenu(r, dc);
  });

  bindContextMenu(header.row, (e) => {
    const th = e.target?.closest?.('th[data-ci]');
    const ci = th ? Number(th.dataset.ci) : -1;
    return model.columns[ci] ? headerMenu(ci) : null;
  });

  const ro = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(() => renderBody()) : null;
  ro?.observe(scroll);

  /* ------------------------------------------------------------ loading and empty states */
  let loading = false;
  let loadingExtra = null;
  let emptyMessage = null; // setEmptyMessage(): e.g. "Loading stopped" instead of "No rows"
  function updateOverlay() {
    overlay.replaceChildren();
    if (loading) {
      overlay.hidden = false;
      overlay.className = 'absolute inset-x-0 bottom-0 top-9 late flex flex-col items-center justify-start gap-3 bg-surface/60 pt-16';
      overlay.appendChild(spinner({ size: 'size-5', label: t('common.loading') }));
      if (loadingExtra) overlay.appendChild(loadingExtra);
    } else if (!model.rows.length) {
      overlay.hidden = false;
      overlay.className = 'pointer-events-none absolute inset-x-0 bottom-0 top-9 flex items-start justify-center';
      overlay.appendChild(emptyState({ icon: 'rows', title: emptyMessage || o.emptyMessage || t('grid.empty') }));
    } else {
      overlay.hidden = true;
    }
    el.setAttribute('aria-busy', String(loading));
  }

  setData({ columns: o.columns || [], rows: o.rows || [], sort: o.sort });
  initialized = true;

  return {
    el,
    setData,
    /** @param {boolean} b @param {Node|null} [extra]  shown under the spinner (e.g. a Stop button) */
    setLoading(b, extra = null) { loading = b; loadingExtra = b ? extra : null; updateOverlay(); },
    /** Text of the empty state while there are no rows (null = the default "No rows"). */
    setEmptyMessage(text) { emptyMessage = text || null; updateOverlay(); },
    getSelection: () => selection.list(),
    getSelectedRows: () => selection.list().map((i) => model.rows[i]),
    clearSelection() { selection.clear(); selectionChanged(); },
    getRow: (i) => model.rows[i],
    updateRow(i, row) { model.rows[i] = row; renderBody(true); },
    redraw() { renderBody(true); updateStats(); },
    setSelection(indexes) { selection.set(indexes); selectionChanged(); },
    getColumns: () => model.columns,
    getActive: () => ({ row: active.r >= 0 && model.order.length ? model.order[active.r] ?? null : null, col: active.c >= 0 && model.display.length ? model.display[active.c] ?? null : null }),
    isEditing: () => !!editing,
    openRecord,
    /** Serialize data rows (by index) as 'tsv' | 'json' | 'sql'. */
    serialize: copy.serialize,
    focus: focusActive,
    destroy() { ro?.disconnect(); },
  };
}
