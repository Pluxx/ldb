/**
 * Table browse tab: data grid with server-side paging/sorting/filtering, search, inline edit,
 * insert / edit / duplicate / delete rows, export selection, FK navigation and the executed
 * SQL with "open in SQL editor". Initial state may come from the route params:
 * ?where=<json filters> ?order=<json [{column,dir}]> ?search=<text> ?cols=<json [names]>
 * ?page=<n> ?per_page=<n> (cols limits the visible columns; a toolbar chip shows them all again).
 * "Copy link" builds such a URL from the current view state (+ `srv`, a non-secret server hint
 * so a fresh session can reconnect first, see app.js guard / login.js).
 *
 * Batch mode (default, toggle in the toolbar's edit-settings menu, persisted in localStorage):
 * inline edits, row deletes and row-form inserts/duplicates/edits are staged in a pending model
 * (views/_pending-rows.js) and shown in the grid (edited cells, struck-through deleted rows, new
 * rows). The pending bar / Ctrl+S previews the batch through table.applyChanges {preview:true}
 * in the SQL review dialog and applies it in one transaction. Paging, sorting, filtering and
 * leaving the view ask to apply or discard first. "Save edits immediately" keeps the old
 * one-request-per-edit behaviour.
 *
 * Columns: the toolbar "Columns" dialog (and "Hide column" in the header context menu) hides
 * columns; the choice is saved in localStorage per server + database + schema + table
 * (`browse.hiddenColumns`). A `?cols=` link limits the columns for this visit only (chip); the
 * first change in the dialog replaces it with a saved choice.
 * Record view (toolbar / row menu): the active row vertically with previous / next.
 * Auto-refresh (Off / 5 / 15 / 30 / 60 s, per visit, not saved): quiet reloads that keep the
 * selection; paused while the tab is hidden, changes are pending, a cell editor or a dialog is
 * open, or a request is running.
 * Stop: with capability `cancel`, every load sends a `run_id`; the Stop button in the loading
 * overlay cancels the page query and the count through sql.cancel (as in the SQL editor).
 */
import { h, cls, setChildren, debounce, copyText, downloadText, modKey, isMac } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { createDataGrid } from '../ui/datagrid.js';
import { createFilterBuilder } from '../ui/filterbuilder.js';
import { openRowForm } from '../ui/rowform.js';
import { confirmDialog, openModal } from '../ui/modal.js';
import { bindMenu } from '../ui/menu.js';
import { toast, toastError, announce } from '../ui/toast.js';
import { refreshButton } from '../ui/feedback.js';
import { t, plural, fmtNumber, fmtDuration } from '../i18n/index.js';
import { api } from '../api.js';
import { appStore, storage } from '../store.js';
import { connections } from '../session.js';
import { serverHint, absoluteUrl } from '../share.js';
import { href, navigate, setLeaveGuard } from '../router.js';
import { getTableInfo, getOverview } from '../data.js';
import { highlightSql } from '../sql/highlight.js';
import { reviewSqlDialog } from './_table-editor.js';
import { createPendingRows } from './_pending-rows.js';

const PAGE_SIZES = [25, 50, 100, 250, 500, 1000];
const MODE_KEY = 'browse.editMode'; // 'batch' (default) | 'immediate'
const COLS_KEY = 'browse.hiddenColumns'; // {"driver|server|db|schema|table": [hidden column names]}
const COLS_MAX_TABLES = 200;
const AUTO_REFRESH = [0, 5, 15, 30, 60]; // seconds; 0 = off
const COLS_SEARCH_FROM = 15;

/** Random token for table.browse/sql.cancel (server accepts [A-Za-z0-9_-]{8,64}). */
function newRunId() {
  const a = new Uint8Array(12);
  crypto.getRandomValues(a);
  return Array.from(a, (b) => b.toString(16).padStart(2, '0')).join('');
}

let abort = null;
let cleanup = null;
let gen = 0; // render generation: a render that awaited past its destroy() stops there

export default {
  title: (ctx) => ctx.table,

  async render(el, ctx) {
    const myGen = ++gen;
    const { conn, db, schema, table } = ctx;
    const base = { conn, db, schema, table };
    const ro = !!ctx.readOnly; // read-only connection: no insert/edit/duplicate/delete
    let initialFilters = [];
    try { initialFilters = ctx.params.where ? JSON.parse(ctx.params.where) : []; } catch { initialFilters = []; }
    const fromJson = (v) => { try { const x = v ? JSON.parse(v) : null; return Array.isArray(x) && x.length ? x : null; } catch { return null; } };

    const urlPerPage = Number(ctx.params.per_page);
    const urlPage = Math.floor(Number(ctx.params.page));
    const state = {
      page: urlPage >= 1 && urlPage < 1e9 ? urlPage : 1,
      perPage: PAGE_SIZES.includes(urlPerPage) ? urlPerPage : PAGE_SIZES.includes(Number(storage.get('grid.perPage'))) ? Number(storage.get('grid.perPage')) : 50,
      order: fromJson(ctx.params.order) || [],
      filters: Array.isArray(initialFilters) ? initialFilters : [],
      search: ctx.params.search || '',
      urlCols: fromJson(ctx.params.cols), // ?cols= limit for this visit (chip), else the saved hidden set
      result: null,
      selection: [],
    };
    let batch = storage.get(MODE_KEY) !== 'immediate';
    const pending = createPendingRows({ columns: [], primaryKey: [] });
    const allRows = () => pending.rows();
    const hasPending = () => batch && !ro && pending.count() > 0;
    const overview = await getOverview(conn).catch(() => null);
    if (myGen !== gen) return; // left while waiting: do not install timers, listeners or the leave guard
    const driver = overview?.info?.driver;
    const quote = driver && driver !== 'mysql' ? '"' : '`';
    const canCancel = !!overview?.capabilities?.cancel; // not SQLite (in-process engine)

    // ----- hidden columns (saved per server + db + schema + table)
    const meta = connections().find((c) => String(c.id) === String(conn));
    const colsScope = [meta?.driver || '', meta?.server || meta?.preset || conn, db || '', schema || '', table].join('|');
    const readHidden = () => {
      const v = (storage.get(COLS_KEY, {}) || {})[colsScope];
      return Array.isArray(v) ? v.filter((x) => typeof x === 'string') : [];
    };
    let hidden = new Set(readHidden());
    function saveHidden() {
      const all = { ...(storage.get(COLS_KEY, {}) || {}) };
      delete all[colsScope]; // re-insert last: the oldest tables are dropped first
      if (hidden.size) all[colsScope] = [...hidden];
      const keys = Object.keys(all);
      keys.slice(0, Math.max(0, keys.length - COLS_MAX_TABLES)).forEach((k) => { delete all[k]; });
      storage.set(COLS_KEY, all);
    }
    const allColumnNames = () => (state.result?.columns || []).map((c) => c.name);
    /** Visible column names for the grid (null = all). */
    function visibleColumns() {
      if (state.urlCols) return state.urlCols;
      if (!hidden.size || !state.result) return null;
      const names = allColumnNames().filter((n) => !hidden.has(n));
      return names.length && names.length < allColumnNames().length ? names : null;
    }

    // ----- toolbar
    // labels: `tb-label` (+ `tb-label-low`, dropped first) collapse to icon-only when the toolbar is too narrow (fitToolbar)
    const tbBtn = (ic, label, onClick, extra = '', low = false) => h('button', { type: 'button', class: `btn btn-sm ${extra}`, onClick, 'aria-label': label, title: label },
      icon(ic), h('span', { class: cls('tb-label hidden md:inline', low && 'tb-label-low') }, label));
    const filterCount = h('span', { class: 'badge badge-accent h-4 px-1 text-[10px]', hidden: true });
    const filterBtn = h('button', { type: 'button', class: 'btn btn-sm', 'aria-pressed': 'false', 'aria-controls': 'browse-filters', 'aria-label': t('filter.title'), title: t('filter.title'), onClick: () => toggleFilters() },
      icon('list-filter'), h('span', { class: 'tb-label hidden md:inline' }, t('filter.title')), filterCount);
    const searchIn = h('input', {
      type: 'search', class: 'input input-sm w-full', placeholder: t('browse.search'), 'aria-label': t('browse.search'), dir: 'auto', value: state.search,
      onInput: debounce(async () => {
        if (!(await resolvePending())) { searchIn.value = state.search; return; }
        state.search = searchIn.value; state.page = 1; load();
      }, 350),
    });
    const insertBtn = h('button', { type: 'button', class: 'btn btn-sm btn-primary', onClick: () => rowForm('insert'), 'aria-label': t('browse.insert'), title: t('browse.insert') },
      icon('plus'), h('span', { class: 'hidden md:inline' }, t('browse.insert'))); // primary action: keeps its label
    const editBtn = tbBtn('pencil', t('browse.edit'), () => rowForm('edit'));
    const dupBtn = tbBtn('copy-plus', t('browse.duplicate'), () => rowForm('duplicate'), 'max-sm:hidden', true);
    const delBtn = tbBtn('trash', t('browse.delete'), () => deleteRows(state.selection), 'max-sm:hidden');
    if (ro) [insertBtn, editBtn, dupBtn, delBtn].forEach((b) => { b.hidden = true; });
    const exportBtn = tbBtn('download', t('browse.export'), null, 'max-sm:hidden');
    bindMenu(exportBtn, () => exportItems(), { align: 'end' });
    const moreBtn = h('button', { type: 'button', class: 'btn btn-sm btn-icon sm:hidden', 'aria-label': t('common.more') }, icon('ellipsis'));
    // phones: the secondary toolbar items live here
    const viewItems = () => [
      { separator: true },
      { label: t('browse.columns'), icon: 'columns', onSelect: () => openColumns() },
      { label: t('browse.recordView'), icon: 'file-text', disabled: !state.result?.rows?.length, onSelect: () => openRecord() },
      { separator: true },
      { header: t('browse.autoRefresh') },
      ...AUTO_REFRESH.map((sec) => ({ label: autoLabel(sec), checked: autoSec === sec, onSelect: () => setAuto(sec) })),
    ];
    bindMenu(moreBtn, () => (ro ? [...exportItems(), { separator: true }, { label: t('share.copyLink'), icon: 'link', onSelect: () => copyViewLink() }, ...viewItems()] : [
      { label: t('browse.duplicate'), icon: 'copy-plus', disabled: dupBtn.disabled, onSelect: () => rowForm('duplicate') },
      { label: t('browse.delete'), icon: 'trash', danger: true, disabled: delBtn.disabled, onSelect: () => deleteRows(state.selection) },
      { separator: true },
      ...exportItems(),
      { separator: true },
      { label: t('share.copyLink'), icon: 'link', onSelect: () => copyViewLink() },
      ...viewItems(),
    ]), { align: 'end' });
    const colsBtn = h('button', {
      type: 'button', class: 'btn btn-sm', hidden: !state.urlCols, title: t('tableSearch.showAllColumns'), 'aria-label': t('tableSearch.showAllColumns'),
      onClick: () => { state.urlCols = null; applyColumns(); },
    }, icon('columns'), h('span', { class: 'tb-label tb-label-low hidden md:inline' }, t('tableSearch.showAllColumns')), icon('x', 'size-3.5'));
    // sorted by a column that is hidden: say so (the header arrow is not visible), click removes that sort
    const sortChipText = h('span', { class: 'hidden min-w-0 max-w-[12rem] truncate md:inline', dir: 'auto' });
    const sortChip = h('button', {
      type: 'button', class: 'btn btn-sm', hidden: true,
      onClick: guarded(() => {
        const vis = new Set(visibleColumns() || allColumnNames());
        state.order = state.order.filter((x) => vis.has(x.column));
        state.page = 1;
      }),
    }, icon('arrow-up-down'), sortChipText, icon('x', 'size-3.5'));
    const hiddenCount = h('span', { class: 'badge badge-accent h-4 px-1 text-[10px]', hidden: true });
    const columnsBtn = h('button', { type: 'button', class: 'btn btn-sm max-sm:hidden', 'aria-haspopup': 'dialog', 'aria-label': t('browse.columns'), title: t('browse.columns'), onClick: () => openColumns() },
      icon('eye-off'), h('span', { class: 'tb-label tb-label-low hidden 2xl:inline' }, t('browse.columns')), hiddenCount);
    const recordBtn = h('button', { type: 'button', class: 'btn btn-sm btn-icon max-sm:hidden', 'aria-haspopup': 'dialog', 'aria-label': t('browse.recordView'), title: t('browse.recordView'), onClick: () => openRecord() }, icon('file-text'));
    let autoSec = 0;
    const autoLabel = (sec) => (sec ? t('browse.autoEvery', { n: sec }) : t('browse.autoOff'));
    // compact menu button (a radio list Off / 5 / 15 / 30 / 60 s); shows the interval and a dot while on
    const autoDot = h('span', { class: 'size-2 shrink-0 rounded-full', 'aria-hidden': 'true', hidden: true });
    const autoText = h('span', { class: 'text-[12px] tabular-nums', hidden: true });
    const autoBtn = h('button', { type: 'button', class: 'btn btn-sm max-sm:hidden', 'aria-label': t('browse.autoRefresh'), title: t('browse.autoRefresh') }, icon('timer'), autoText, autoDot);
    bindMenu(autoBtn, () => [
      { header: t('browse.autoRefresh') },
      ...AUTO_REFRESH.map((sec) => ({ label: autoLabel(sec), checked: autoSec === sec, onSelect: () => setAuto(sec) })),
    ], { align: 'end', label: t('browse.autoRefresh') });
    const refreshBtn = refreshButton(guarded(() => {}), { class: 'relative' });
    // phones (auto-refresh button hidden there): a dot on Refresh while auto-refresh is on
    const autoMobileDot = h('span', { class: 'pointer-events-none absolute end-0.5 top-0.5 size-1.5 rounded-full bg-accent sm:hidden', 'aria-hidden': 'true', hidden: true });
    refreshBtn.appendChild(autoMobileDot);
    const linkBtn = tbBtn('link', t('share.copyLink'), () => copyViewLink(), 'max-sm:hidden', true);
    const modeBtn = h('button', { type: 'button', class: 'btn btn-sm btn-icon', 'aria-label': t('browse.pending.settings'), title: t('browse.pending.settings'), hidden: ro }, icon('settings'));
    bindMenu(modeBtn, () => [
      { header: t('browse.pending.modeHeader') },
      { label: t('browse.pending.modeBatch'), checked: batch, onSelect: () => setMode(true) },
      { label: t('browse.pending.modeImmediate'), checked: !batch, onSelect: () => setMode(false) },
    ], { align: 'end' });

    const searchWrap = h('div', { class: 'relative min-w-[8rem] flex-1 sm:max-w-xs' }, searchIn);
    const toolbar = h('div', { class: 'flex flex-wrap items-center gap-1.5 border-b border-border bg-surface px-3 py-2', role: 'toolbar', 'aria-label': t('browse.toolbar') },
      filterBtn,
      searchWrap,
      columnsBtn,
      colsBtn,
      sortChip,
      h('div', { class: 'flex-1 max-sm:hidden' }),
      insertBtn, editBtn, dupBtn, delBtn, exportBtn, linkBtn, recordBtn, modeBtn, moreBtn, autoBtn, refreshBtn);

    // ----- filters
    const filterPanel = h('div', { id: 'browse-filters', hidden: true });
    let builder = null;
    function toggleFilters(force) {
      const show = force ?? filterPanel.hidden;
      filterPanel.hidden = !show;
      filterBtn.setAttribute('aria-pressed', String(show));
      if (show && builder) builder.focus();
    }
    function updateFilterBadge() {
      filterCount.hidden = !state.filters.length;
      filterCount.textContent = String(state.filters.length);
      // the label may be collapsed to the icon (fitToolbar): the name carries the count
      filterBtn.setAttribute('aria-label', state.filters.length ? `${t('filter.title')} (${fmtNumber(state.filters.length)})` : t('filter.title'));
    }

    // ----- SQL bar
    const sqlCode = h('code', { class: 'min-w-0 flex-1 truncate font-mono text-[12px]', dir: 'ltr' });
    const sqlMeta = h('span', { class: 'shrink-0 text-xs text-muted tabular-nums' });
    const sqlBar = h('div', { class: 'flex items-center gap-2 border-b border-border bg-surface-2/40 px-3 py-1.5', hidden: true },
      icon('terminal', 'size-3.5 text-muted'), sqlCode, sqlMeta,
      h('button', { type: 'button', class: 'btn btn-ghost btn-sm shrink-0', 'aria-label': t('browse.openInEditor'), title: t('browse.openInEditor'), onClick: () => openInEditor() }, icon('external-link'), h('span', { class: 'hidden sm:inline' }, t('browse.openInEditor'))));

    // ----- grid
    const grid = createDataGrid({
      columns: [],
      rows: [],
      ariaLabel: t('browse.gridLabel', { table }),
      tableName: table,
      quote,
      dialect: driver,
      headerMenu: (ci) => {
        const name = state.result?.columns?.[ci]?.name;
        if (name === undefined) return [];
        return [
          { label: t('browse.hideColumn'), icon: 'eye-off', disabled: (visibleColumns() || allColumnNames()).length <= 1, onSelect: () => hideColumn(name) },
          { label: t('browse.columnsMenu'), icon: 'columns', onSelect: () => openColumns() },
        ];
      },
      record: {
        title: table,
        canEdit: (di) => canWrite() && !(batch && pending.rowState(di) === 'deleted'),
        onEdit: ro ? undefined : (di) => { grid.setSelection([di]); rowForm('edit'); },
        pageNav: {
          can: (dir) => (dir < 0 ? state.page > 1 : totalPages() ? state.page < totalPages() : (state.result?.rows?.length || 0) === state.perPage),
          blocked: () => (hasPending() ? t('grid.recordPagePending') : null),
          go: async (dir) => {
            if (hasPending()) return false;
            const want = state.page + dir;
            state.page = want;
            await load();
            return shown?.page === want; // a stopped / failed load restores the shown page
          },
        },
      },
      rowOffset: () => (state.page - 1) * state.perPage,
      rowTotal: () => state.result?.total,
      editable: (col) => canWrite() && !!col,
      onEdit: async (di, ci, value, orig) => {
        const r = state.result;
        if (batch) {
          if (pending.rowState(di) === 'deleted') throw new Error(t('browse.pending.rowDeleted'));
          pending.editCell(di, ci, orig);
          afterChange();
          return;
        }
        const key = keyOf(orig);
        await api('table.update', { ...base, key, values: { [r.columns[ci].name]: value } });
      },
      rowClass: (di) => {
        if (!batch) return null;
        if (pending.isFailed(di)) return 'dg-row-failed';
        const st = pending.rowState(di);
        return st === 'deleted' ? 'dg-row-deleted' : st === 'new' ? 'dg-row-new' : null;
      },
      cellClass: (di, ci) => (batch && pending.cellState(di, ci) ? 'dg-cell-edited' : null),
      rowLabel: (di) => {
        if (!batch) return null;
        if (pending.isFailed(di)) return t('a11y.rowFailed');
        const st = pending.rowState(di);
        return st === 'deleted' ? t('a11y.rowDeleted') : st === 'new' ? t('a11y.rowNew') : null;
      },
      cellLabel: (di, ci) => (batch && pending.cellState(di, ci) ? t('a11y.cellEdited') : null),
      onCellEscape: (di, ci) => {
        if (!batch || !pending.revertCell(di, ci)) return false;
        afterChange();
        return true;
      },
      onSort: async (order) => {
        if (!(await resolvePending())) { grid.setData({ rows: allRows(), sort: state.order }); return; }
        state.order = order; state.page = 1; load();
      },
      onSelectionChange: (sel) => { state.selection = sel; updateButtons(); },
      onFkClick: (col, value) => navigate(href.table(conn, db, schema, col.fk.table, 'browse', { where: JSON.stringify([{ column: col.fk.column, op: '=', value }]) })),
      onDeleteKey: (idx) => deleteRows(idx),
      onRowOpen: (di) => { if (ro) return; grid.clearSelection(); state.selection = [di]; rowForm('edit'); },
      rowMenu: (idx, ci) => (ro ? [] : rowMenuItems(idx, ci)),
      className: 'min-h-0 flex-1',
    });

    // ----- pagination
    const pageInfo = h('span', { class: 'text-[12.5px] text-muted tabular-nums', 'aria-live': 'polite' });
    const pageIn = h('input', { class: 'input input-sm w-14 text-center tabular-nums', inputmode: 'numeric', 'aria-label': t('browse.page'), onChange: guarded(() => { const p = Math.max(1, Number(pageIn.value) || 1); state.page = Math.min(p, totalPages() || p); }, () => { pageIn.value = String(state.page); }) });
    const pageCount = h('span', { class: 'text-[12.5px] text-muted tabular-nums' });
    const prevBtn = h('button', { type: 'button', class: 'btn btn-sm btn-icon', 'aria-label': t('browse.prev'), onClick: guarded(() => { state.page = Math.max(1, state.page - 1); }) }, icon('chevron-left'));
    const nextBtn = h('button', { type: 'button', class: 'btn btn-sm btn-icon', 'aria-label': t('browse.next'), onClick: guarded(() => { state.page++; }) }, icon('chevron-right'));
    const firstBtn = h('button', { type: 'button', class: 'btn btn-sm btn-icon max-sm:hidden', 'aria-label': t('browse.first'), onClick: guarded(() => { state.page = 1; }) }, icon('chevrons-left'));
    const lastBtn = h('button', { type: 'button', class: 'btn btn-sm btn-icon max-sm:hidden', 'aria-label': t('browse.last'), onClick: guarded(() => { state.page = totalPages(); }) }, icon('chevrons-right'));
    const sizeSel = h('select', {
      class: 'select input-sm w-auto', 'aria-label': t('browse.pageSize'),
      onChange: guarded(() => { state.perPage = Number(sizeSel.value); storage.set('grid.perPage', state.perPage); state.page = 1; }, () => { sizeSel.value = String(state.perPage); }),
    }, PAGE_SIZES.map((n) => h('option', { value: String(n), selected: n === state.perPage }, t('browse.perPage', { n }))));
    const footer = h('div', { 'data-toast-avoid': true, class: 'flex flex-wrap items-center gap-2 border-t border-border bg-surface px-3 py-2 pb-[max(0.5rem,env(safe-area-inset-bottom))]' },
      pageInfo, h('div', { class: 'flex-1' }), sizeSel,
      h('div', { class: 'flex items-center gap-1' }, firstBtn, prevBtn, pageIn, pageCount, nextBtn, lastBtn));

    // ----- pending changes bar (batch mode)
    const bar = h('div', { 'data-toast-avoid': true, class: 'border-t border-accent/30 bg-surface/95 px-3 py-2 backdrop-blur sm:px-4', role: 'region', 'aria-label': t('browse.pending.label'), hidden: true });

    el.replaceChildren(toolbar, filterPanel, sqlBar, grid.el, bar, footer);

    // ----- toolbar fit: long labels (e.g. German) first drop the low-priority labels, then all
    // secondary ones (icon-only, names stay in aria-label/title), so the toolbar stays one row and
    // the search box keeps a usable width.
    const SEARCH_MIN = 176;
    function fitToolbar() {
      if (!toolbar.isConnected) return;
      const fits = () => {
        const items = [...toolbar.children].filter((c) => c.getClientRects().length);
        const rowBottom = items[0] ? items[0].getBoundingClientRect().bottom : 0;
        return !items.some((c) => c.getBoundingClientRect().top >= rowBottom) && searchWrap.getBoundingClientRect().width >= SEARCH_MIN;
      };
      toolbar.classList.remove('toolbar-compact-1', 'toolbar-compact-2');
      if (fits()) return;
      toolbar.classList.add('toolbar-compact-1');
      if (fits()) return;
      toolbar.classList.add('toolbar-compact-2');
    }
    const toolbarObserver = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(() => fitToolbar()) : null;
    toolbarObserver?.observe(toolbar);

    // ----- helpers
    const totalPages = () => (state.result?.total === null || state.result?.total === undefined ? 0 : Math.max(1, Math.ceil(state.result.total / state.perPage)));
    const canWrite = () => !ro && !!state.result?.editable && !!state.result?.primary_key?.length;
    const colIndex = (name) => state.result.columns.findIndex((c) => c.name === name);
    const keyOf = (row) => Object.fromEntries(state.result.primary_key.map((k) => [k, row[colIndex(k)]]));
    const keyStr = (key) => JSON.stringify(Object.entries(key).map(([k, v]) => [k, v === null ? null : String(v)]));
    const rowObj = (row) => Object.fromEntries(state.result.columns.map((c, i) => [c.name, row[i]]));

    function updateButtons() {
      const n = state.selection.length;
      const write = canWrite();
      editBtn.disabled = !write || n !== 1;
      dupBtn.disabled = n !== 1;
      delBtn.disabled = !write || n === 0;
      const noPk = state.result && !write;
      editBtn.title = noPk ? t('browse.noPrimaryKey') : t('browse.edit');
      delBtn.title = noPk ? t('browse.noPrimaryKey') : t('browse.delete');
      delBtn.querySelector('span').textContent = n > 1 ? plural('browse.deleteRows', n) : t('browse.delete');
      fitToolbar();
    }

    function updatePager() {
      const r = state.result;
      const count = r?.rows?.length || 0;
      const from = count ? (state.page - 1) * state.perPage + 1 : 0;
      const to = from ? from + count - 1 : 0;
      const tp = totalPages();
      pageInfo.textContent = r?.total === null || r?.total === undefined
        ? t('browse.rangeNoTotal', { from: fmtNumber(from), to: fmtNumber(to) })
        : t('browse.range', { from: fmtNumber(from), to: fmtNumber(to), total: fmtNumber(r.total) });
      pageIn.value = String(state.page);
      pageCount.textContent = tp ? `/ ${fmtNumber(tp)}` : '';
      prevBtn.disabled = firstBtn.disabled = state.page <= 1;
      const hasNext = tp ? state.page < tp : count === state.perPage;
      nextBtn.disabled = !hasNext;
      lastBtn.disabled = !tp || state.page >= tp;
    }

    // page / page size / order of the rows on screen: restored when a load is stopped or fails
    let shown = null;
    function restoreShown(message) {
      if (!state.result || !shown) { grid.setEmptyMessage(message); return; }
      state.page = shown.page;
      state.perPage = shown.perPage;
      sizeSel.value = String(state.perPage);
      state.order = shown.order;
      grid.setData({ rows: allRows(), sort: state.order });
      updatePager();
    }

    /**
     * Load the current page.
     * @param {{selectKeys?: string[], quiet?: boolean}} [opts]  quiet: auto-refresh (no overlay, no Stop)
     */
    async function load(opts = {}) {
      abort?.abort();
      abort = new AbortController();
      const my = abort;
      const run = canCancel && !opts.quiet ? { runId: newRunId(), stopping: false, ctrl: my } : null;
      loadRun = run;
      inFlight = true;
      clearTimeout(stopTimer);
      if (!opts.quiet) {
        stopBtn.hidden = true;
        stopBtn.disabled = false;
        setChildren(stopBtn, icon('square'), h('span', {}, t('sql.stop')));
        grid.setLoading(true, run ? stopBtn : null);
        if (run) stopTimer = setTimeout(() => { stopBtn.hidden = false; }, 400);
      }
      try {
        const res = await api('table.browse', { ...base, page: state.page, per_page: state.perPage, order: state.order, filters: state.filters, search: state.search || undefined, run_id: run?.runId }, { signal: my.signal });
        if (my !== abort) return;
        if (state.page > 1 && !res.rows.length && res.total > 0) { // page from a link is past the end
          state.page = Math.max(1, Math.ceil(res.total / state.perPage));
          return load(opts);
        }
        state.result = res;
        shown = { page: state.page, perPage: state.perPage, order: state.order };
        state.selection = [];
        grid.setEmptyMessage(null);
        pending.reset(res.rows, { columns: res.columns.map((c) => c.name), primaryKey: res.primary_key || [] });
        if (!builder) {
          builder = createFilterBuilder({
            columns: res.columns,
            value: state.filters,
            onApply: async (f) => {
              if (!(await resolvePending())) return;
              state.filters = f; state.page = 1; updateFilterBadge(); load();
            },
          });
          filterPanel.replaceChildren(builder.el);
          if (state.filters.length) toggleFilters(true);
        }
        grid.setData({ columns: res.columns, rows: allRows(), sort: state.order, visible: visibleColumns() });
        updateColumnsBtn();
        if (opts.selectKeys) {
          const want = new Set(opts.selectKeys);
          grid.setSelection(res.rows.map((row, i) => (want.has(keyStr(keyOf(row))) ? i : -1)).filter((i) => i >= 0));
        } else if (!opts.quiet) {
          grid.clearSelection(); // other rows now (page, sort, filter): the grid keeps selections by position
        }
        drawBar();
        sqlCode.replaceChildren(highlightSql(res.sql || ''));
        sqlCode.title = res.sql || '';
        sqlMeta.textContent = fmtDuration(res.time_ms);
        sqlBar.hidden = !res.sql;
        updatePager();
        updateButtons();
        updateFilterBadge();
      } catch (e) {
        if (e.code === 'aborted' || e.code === 'auth_required') return; // session expiry: app.js shows it and goes to login
        if (e.code === 'cancelled') { toast.info(t('browse.loadStopped')); restoreShown(t('browse.loadStopped')); return; }
        if (opts.quiet && autoSec) { setAuto(0); toastError(e, t('browse.autoStopped')); return; }
        toastError(e, t('browse.loadFailed'));
        if (!opts.quiet) restoreShown(t('browse.loadFailed'));
      } finally {
        if (my === abort) {
          grid.setLoading(false);
          clearTimeout(stopTimer);
          inFlight = false;
          loadRun = null;
          lastLoadAt = Date.now();
          updateAuto();
        }
      }
    }

    // ----- Stop (sql.cancel with the load's run_id; retried while the run is not registered yet)
    let loadRun = null;
    let stopTimer = null;
    const stopBtn = h('button', { type: 'button', class: 'btn btn-sm pointer-events-auto', title: t('browse.stopHint'), onClick: () => stopLoad() }, icon('square'), h('span', {}, t('sql.stop')));
    async function stopLoad() {
      const run = loadRun;
      if (!run || run.stopping) return;
      run.stopping = true;
      stopBtn.disabled = true;
      setChildren(stopBtn, icon('loader', 'spin'), h('span', {}, t('sql.stopping')));
      for (let attempt = 0; attempt < 6 && loadRun === run; attempt++) {
        try {
          const res = await api('sql.cancel', { conn, run_id: run.runId });
          if (res?.cancelled) return; // the browse request now ends with "cancelled"
          if (res?.found) break;      // found but the engine refused (privileges)
        } catch (e) {
          if (loadRun === run) toastError(e);
          break;
        }
        await new Promise((r) => setTimeout(r, 400));
      }
      if (loadRun === run) {
        // the server could not stop it: at least free the view (the query may run on)
        toast.warning(t('sql.cancelFailed'));
        run.ctrl.abort();
      }
    }

    // ----- auto-refresh (per visit; quiet reloads that keep the selection)
    let inFlight = false;
    let lastLoadAt = 0;
    const autoPaused = () => document.hidden || hasPending() || grid.isEditing() || inFlight || !!document.querySelector('dialog[open]');
    function updateAuto() {
      autoDot.hidden = !autoSec;
      autoText.hidden = !autoSec;
      autoBtn.classList.toggle('text-accent', !!autoSec);
      autoMobileDot.hidden = !autoSec;
      if (!autoSec) {
        autoBtn.title = t('browse.autoRefresh');
        autoBtn.setAttribute('aria-label', t('browse.autoRefresh'));
        return;
      }
      const paused = autoPaused() && !inFlight;
      const label = paused ? t('browse.autoPaused') : t('browse.autoActive', { n: autoSec });
      autoText.textContent = t('browse.autoShort', { n: autoSec });
      autoDot.className = cls('size-2 shrink-0 rounded-full', paused ? 'bg-subtle' : 'bg-accent motion-safe:animate-pulse');
      autoBtn.title = label;
      autoBtn.setAttribute('aria-label', label);
    }
    function setAuto(sec) {
      autoSec = AUTO_REFRESH.includes(sec) ? sec : 0;
      lastLoadAt = Date.now();
      updateAuto();
      if (autoSec) announce(t('browse.autoActive', { n: autoSec }));
    }
    const autoTimer = setInterval(() => {
      if (!autoSec || !el.isConnected) return;
      updateAuto();
      if (autoPaused() || Date.now() - lastLoadAt < autoSec * 1000) return;
      const pk = state.result?.primary_key?.length;
      const selectKeys = pk ? state.selection.filter((di) => !pending.isNew(di)).map((di) => keyStr(keyOf(allRows()[di]))) : undefined;
      load({ quiet: true, selectKeys });
    }, 1000);

    // ----- columns
    function updateColumnsBtn() {
      const n = state.urlCols ? 0 : allColumnNames().filter((c) => hidden.has(c)).length;
      hiddenCount.hidden = !n;
      hiddenCount.textContent = String(n);
      const label = n ? `${t('browse.columns')} (${plural('browse.columnsHidden', n)})` : t('browse.columns');
      columnsBtn.title = label;
      columnsBtn.setAttribute('aria-label', label);
      colsBtn.hidden = !state.urlCols;
      const vis = visibleColumns();
      const hiddenSort = vis ? state.order.map((x) => x.column).filter((c) => !vis.includes(c)) : [];
      sortChip.hidden = !hiddenSort.length;
      if (hiddenSort.length) {
        const label = t('browse.sortedHidden', { columns: hiddenSort.join(', ') });
        sortChipText.textContent = label;
        sortChip.title = `${label} · ${t('browse.sortedHiddenClear')}`;
        sortChip.setAttribute('aria-label', sortChip.title);
      }
    }
    function applyColumns() {
      grid.setData({ rows: allRows(), visible: visibleColumns() });
      updateColumnsBtn();
    }
    /** Save the visible set as the table's hidden columns (replaces a ?cols= limit). */
    function setVisible(names) {
      const keep = new Set(names);
      hidden = new Set(allColumnNames().filter((n) => !keep.has(n)));
      state.urlCols = null;
      saveHidden();
      applyColumns();
    }
    function hideColumn(name) {
      const vis = (visibleColumns() || allColumnNames()).filter((n) => n !== name);
      if (!vis.length) return;
      setVisible(vis);
      announce(t('browse.columnHidden', { column: name }));
    }

    function openColumns() {
      const cols = state.result?.columns || [];
      if (!cols.length) return;
      const shown = new Set(visibleColumns() || allColumnNames());
      const boxes = [];
      const count = h('p', { class: 'text-xs text-muted tabular-nums', 'aria-live': 'polite' });
      const sync = () => {
        const checked = boxes.filter((b) => b.input.checked);
        checked.forEach((b) => { b.input.disabled = checked.length === 1; }); // keep at least one column
        boxes.filter((b) => !b.input.checked).forEach((b) => { b.input.disabled = false; });
        count.textContent = t('browse.columnsShown', { n: fmtNumber(checked.length), total: fmtNumber(cols.length) });
      };
      const commit = () => { setVisible(boxes.filter((b) => b.input.checked).map((b) => b.name)); sync(); };
      const list = h('ul', { class: 'grid gap-0.5', 'aria-label': t('browse.columns') }, cols.map((c) => {
        const input = h('input', { type: 'checkbox', class: 'checkbox', checked: shown.has(c.name), onChange: commit });
        const li = h('li', {}, h('label', { class: 'flex min-h-9 cursor-pointer items-center gap-2.5 rounded-md px-2 py-1 hover:bg-surface-2' },
          input,
          c.primary ? icon('key-round', 'size-3 shrink-0 text-warning') : null,
          h('span', { class: 'min-w-0 flex-1 truncate text-[13px]', dir: 'auto' }, c.name),
          c.type ? h('span', { class: 'max-w-[40%] shrink-0 truncate font-mono text-[11px] text-subtle', dir: 'ltr' }, String(c.type).toLowerCase()) : null));
        boxes.push({ name: c.name, input, li });
        return li;
      }));
      const filterIn = cols.length > COLS_SEARCH_FROM ? h('input', {
        type: 'search', class: 'input input-sm w-full', placeholder: t('browse.columnsSearch'), 'aria-label': t('browse.columnsSearch'), dir: 'auto',
        onInput: () => {
          const q = filterIn.value.trim().toLowerCase();
          boxes.forEach((b) => { b.li.hidden = !!q && !b.name.toLowerCase().includes(q); });
        },
      }) : null;
      const showAll = h('button', { type: 'button', class: 'btn btn-sm', onClick: () => { boxes.forEach((b) => { if (!b.li.hidden) b.input.checked = true; }); commit(); } }, icon('eye'), t('browse.columnsShowAll'));
      const reset = h('button', { type: 'button', class: 'btn btn-sm btn-ghost me-auto', title: t('browse.columnsResetHint'), onClick: () => {
        hidden = new Set();
        state.urlCols = null;
        saveHidden();
        applyColumns();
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

    // ----- record view (active row, else the single selected row)
    function openRecord() {
      if (!state.result?.rows?.length) return;
      const di = state.selection.length === 1 ? state.selection[0] : (grid.getActive().row ?? 0);
      grid.openRecord(di);
    }

    /** Copy a link that reproduces this view (filters, order, search, columns, page, page size). Never data or credentials. */
    async function copyViewLink() {
      const hint = serverHint(connections().find((c) => String(c.id) === String(conn)));
      const link = href.table(conn, db, schema, table, 'browse', {
        where: state.filters.length ? JSON.stringify(state.filters) : undefined,
        order: state.order.length ? JSON.stringify(state.order) : undefined,
        search: state.search || undefined,
        cols: visibleColumns() ? JSON.stringify(visibleColumns()) : undefined,
        page: state.page > 1 ? state.page : undefined,
        per_page: state.perPage,
        srv: hint || undefined,
      });
      if (await copyText(absoluteUrl(link))) toast.success(t('share.linkCopied')); else toast.error(t('share.copyFailed'));
    }

    function openInEditor() {
      appStore.set({ pendingSql: { sql: state.result?.sql || '', db, schema } });
      navigate(href.sql(conn, { db, schema }));
    }

    async function rowForm(mode) {
      if (ro) return;
      let info;
      try { info = await getTableInfo(conn, db, schema, table); } catch (e) { toastError(e); return; }
      const sel = state.selection;
      const di = sel[0];
      const row = mode === 'insert' ? null : allRows()[di];
      if (mode !== 'insert' && !row) return;
      if (mode === 'edit' && batch && pending.rowState(di) === 'deleted') { toast.warning(t('browse.pending.rowDeleted')); return; }
      const staged = batch; // batch mode: the form adds to the pending changes instead of saving
      const res = await openRowForm({
        mode, table, columns: info.columns, foreignKeys: info.foreign_keys,
        values: row ? rowObj(row) : undefined,
        submitLabel: staged ? t('browse.pending.addToPending') : undefined,
        fkSearch: (column, term) => api('table.fkValues', { ...base, column, term }),
        onSubmit: async (values) => {
          if (staged) {
            if (mode === 'edit') pending.setValues(di, values);
            else {
              const ndi = pending.addRow(values);
              grid.setData({ rows: allRows() });
              grid.setSelection([ndi]);
            }
            afterChange();
            return true;
          }
          return mode === 'edit'
            ? api('table.update', { ...base, key: keyOf(row), values })
            : api('table.insert', { ...base, values });
        },
      });
      if (!res) return;
      if (staged) { toast.success(t('browse.pending.staged')); return; }
      toast.success(mode === 'edit' ? t('browse.rowUpdated') : t('browse.rowInserted'));
      load();
    }

    async function deleteRows(idx) {
      if (!idx.length || ro) return;
      if (!canWrite()) { toast.warning(t('browse.noPrimaryKey')); return; }
      if (batch) {
        const dropsNew = idx.some((di) => pending.isNew(di));
        pending.toggleDelete(idx);
        if (dropsNew) { grid.setData({ rows: allRows() }); grid.clearSelection(); }
        afterChange();
        return;
      }
      const ok = await confirmDialog({ title: plural('browse.deleteRows', idx.length), message: plural('browse.deleteConfirm', idx.length), danger: true, confirmLabel: t('common.delete') });
      if (!ok) return;
      try {
        const keys = idx.map((i) => keyOf(state.result.rows[i]));
        const res = await api('table.delete', { ...base, keys });
        toast.success(plural('browse.deleted', res?.affected ?? keys.length));
        grid.clearSelection();
        load();
      } catch (e) { toastError(e); }
    }

    function rowMenuItems(idx, ci) {
      const single = idx.length === 1;
      const items = [
        { label: t('browse.editRow'), icon: 'pencil', disabled: !canWrite() || !single, onSelect: () => { state.selection = idx; rowForm('edit'); } },
        { label: t('browse.duplicate'), icon: 'copy-plus', disabled: !single, onSelect: () => { state.selection = idx; rowForm('duplicate'); } },
      ];
      const allDeleted = batch && idx.length > 0 && idx.every((di) => pending.rowState(di) === 'deleted');
      items.push(allDeleted
        ? { label: plural('browse.pending.restoreRows', idx.length), icon: 'history', onSelect: () => deleteRows(idx) }
        : { label: plural('browse.deleteRows', idx.length), icon: 'trash', danger: true, disabled: !canWrite(), onSelect: () => deleteRows(idx) });
      if (batch) {
        const changed = idx.filter((di) => pending.rowState(di) && pending.rowState(di) !== 'deleted');
        if (single && ci !== undefined && pending.cellState(idx[0], ci)) {
          items.push({ separator: true }, { label: t('browse.pending.revertCell'), icon: 'history', hint: 'Esc', onSelect: () => { pending.revertCell(idx[0], ci); afterChange(); } });
        } else if (changed.length) items.push({ separator: true });
        if (changed.length) {
          items.push({
            label: plural('browse.pending.revertRow', changed.length),
            icon: 'history',
            onSelect: () => {
              const dropsNew = changed.some((di) => pending.isNew(di));
              [...changed].sort((a, b) => b - a).forEach((di) => pending.revertRow(di));
              if (dropsNew) { grid.setData({ rows: allRows() }); grid.clearSelection(); }
              afterChange();
            },
          });
        }
      }
      return items;
    }

    // ----- pending changes (batch mode)
    function afterChange() {
      grid.redraw();
      drawBar();
      updateButtons();
    }

    let announced = 0;
    function drawBar() {
      const n = batch && !ro ? pending.count() : 0;
      if (n !== announced) { announced = n; if (n) announce(plural('browse.pending.count', n)); }
      bar.hidden = !n;
      if (!n) { bar.replaceChildren(); return; }
      const c = pending.counts();
      const parts = [[c.update, 'browse.pending.updates'], [c.delete, 'browse.pending.deletes'], [c.insert, 'browse.pending.inserts']]
        .filter(([k]) => k).map(([k, key]) => t(key, { n: fmtNumber(k) }));
      const shortcut = isMac() ? '⌘S' : 'Ctrl+S';
      bar.replaceChildren(h('div', { class: 'flex items-center gap-2' },
        h('span', { class: 'size-2 shrink-0 rounded-full bg-warning', 'aria-hidden': 'true' }),
        h('span', { class: 'shrink-0 whitespace-nowrap text-[13px] font-medium' }, plural('browse.pending.count', n)),
        h('span', { class: 'hidden min-w-0 truncate text-xs text-muted sm:inline' }, `· ${parts.join(' · ')}`),
        h('div', { class: 'min-w-0 flex-1' }),
        h('button', { type: 'button', class: 'btn btn-sm shrink-0', onClick: () => discard() }, icon('x'), t('browse.pending.discard')),
        h('button', { type: 'button', class: 'btn btn-primary btn-sm shrink-0', title: `${t('browse.pending.review')} (${shortcut})`, 'aria-keyshortcuts': isMac() ? 'Meta+S' : 'Control+S', onClick: () => review() },
          icon('play'), t('browse.pending.review'))));
    }

    function discardNow() {
      const dropsNew = pending.counts().insert > 0;
      pending.discardAll();
      grid.setData({ rows: allRows() });
      if (dropsNew) grid.clearSelection();
      afterChange();
    }

    async function discard() {
      const n = pending.count();
      if (!n) return;
      const ok = await confirmDialog({ title: t('browse.pending.discardTitle'), message: plural('browse.pending.discardMessage', n), confirmLabel: t('browse.pending.discard'), danger: true });
      if (ok) discardNow();
    }

    /** Point the grid at the change the server rejected (error.details.index). */
    function markFailed(e, rows) {
      const i = e?.details?.index;
      pending.setFailed(Number.isInteger(i) && rows[i] !== undefined ? rows[i] : null);
      grid.redraw();
    }

    /**
     * Preview the batch, show the SQL review dialog and apply on confirm.
     * @param {{reload?: boolean}} [opts]  reload=false when the caller loads anyway (paging …)
     * @returns {Promise<boolean>} true when applied
     */
    async function review(opts = {}) {
      if (!hasPending()) return false;
      if (document.activeElement?.classList?.contains('dg-editor')) document.activeElement.blur(); // commit the open cell editor first
      const { changes, rows } = pending.toChanges();
      let prev;
      try {
        prev = await api('table.applyChanges', { ...base, changes, preview: true });
      } catch (e) {
        markFailed(e, rows);
        toastError(e, t('browse.pending.previewFailed'));
        return false;
      }
      pending.setFailed(null);
      grid.redraw();
      const res = await reviewSqlDialog({
        title: t('browse.pending.reviewTitle', { table }),
        sql: prev.sql || [],
        danger: false,
        confirmLabel: t('browse.pending.apply'),
        execute: async () => {
          try {
            return await api('table.applyChanges', { ...base, changes });
          } catch (e) {
            markFailed(e, rows);
            throw e;
          }
        },
      });
      if (!res) {
        if (rows.some((di) => pending.isFailed(di))) toast.warning(t('browse.pending.failedRow'));
        return false;
      }
      const selectKeys = state.selection
        .filter((di) => !pending.isNew(di) && pending.rowState(di) !== 'deleted')
        .map((di) => keyStr(keyOf(allRows()[di])));
      pending.reset(state.result.rows);
      toast.success(plural('browse.pending.applied', changes.length));
      drawBar();
      if (opts.reload !== false) await load({ selectKeys });
      return true;
    }

    /** Ask to apply / discard pending changes. @returns {Promise<'apply'|'discard'|null>} */
    function pendingPrompt() {
      const n = pending.count();
      let m;
      const btn = (label, cl, value, ic) => h('button', { type: 'button', class: `btn ${cl}`, onClick: () => m.close(value) }, ic ? icon(ic) : null, label);
      const applyBtn = btn(t('browse.pending.review'), 'btn-primary', 'apply', 'play');
      m = openModal({
        title: t('browse.pending.leaveTitle'),
        size: 'sm',
        body: h('p', { class: 'text-[13.5px]' }, plural('browse.pending.leaveMessage', n)),
        actions: [
          btn(t('browse.pending.keepEditing'), 'btn-ghost me-auto', null),
          btn(t('browse.pending.discard'), 'btn-danger', 'discard', 'x'),
          applyBtn,
        ],
        initialFocus: applyBtn,
      });
      return m.closed.then((v) => v || null);
    }

    /** Before paging/sorting/filtering/leaving: true when it is OK to go on. */
    async function resolvePending() {
      if (!hasPending()) return true;
      const choice = await pendingPrompt();
      if (choice === 'apply') return review({ reload: false });
      if (choice === 'discard') { discardNow(); return true; }
      return false;
    }

    /** Event handler that resolves pending changes, then mutates state and reloads. */
    function guarded(mutate, onCancel) {
      return async () => {
        if (!(await resolvePending())) { onCancel?.(); return; }
        mutate();
        load();
      };
    }

    async function setMode(toBatch) {
      if (toBatch === batch) return;
      if (!toBatch && !(await resolvePending())) return;
      batch = toBatch;
      storage.set(MODE_KEY, batch ? 'batch' : 'immediate');
      afterChange();
      if (!batch) load(); // shows rows inserted by a batch applied just now
    }

    // guards: reload / close tab, in-app navigation, Ctrl/Cmd+S
    const onBeforeUnload = (e) => { if (hasPending()) { e.preventDefault(); e.returnValue = ''; } };
    const onKey = (e) => {
      if (!modKey(e) || e.altKey || (e.key !== 's' && e.key !== 'S') || ro || !el.isConnected) return;
      e.preventDefault();
      if (document.querySelector('dialog[open]')) return;
      review();
    };
    window.addEventListener('beforeunload', onBeforeUnload);
    window.addEventListener('keydown', onKey, true);
    setLeaveGuard(() => resolvePending());
    const onVisibility = () => updateAuto();
    document.addEventListener('visibilitychange', onVisibility);
    cleanup = () => {
      window.removeEventListener('beforeunload', onBeforeUnload);
      window.removeEventListener('keydown', onKey, true);
      document.removeEventListener('visibilitychange', onVisibility);
      clearInterval(autoTimer);
      clearTimeout(stopTimer);
      loadRun = null; // ends a Stop retry loop of this view
      toolbarObserver?.disconnect();
    };

    function exportItems() {
      const idx = state.selection.length ? state.selection : allRows().map((_, i) => i);
      const scope = state.selection.length ? plural('browse.scopeSelected', state.selection.length) : t('browse.scopePage');
      const copy = (fmt) => copyText(grid.serialize(idx, fmt)).then((ok) => (ok ? toast.success(t('grid.copiedRows', { n: idx.length })) : toast.error(t('grid.copyFailed'))));
      const toCsv = () => {
        const cols = state.result.columns.map((c) => c.name);
        const esc = (v) => {
          if (v === null || v === undefined) return '';
          const s = typeof v === 'object' ? (v.$binary !== undefined ? '' : JSON.stringify(v)) : String(v);
          return /[",\n\r]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
        };
        return `﻿${[cols.map(esc).join(','), ...idx.map((i) => allRows()[i].map(esc).join(','))].join('\r\n')}`;
      };
      return [
        { header: scope },
        { label: t('grid.copyRowTsv'), icon: 'table-2', onSelect: () => copy('tsv') },
        { label: t('grid.copyJson'), icon: 'braces', onSelect: () => copy('json') },
        { label: t('grid.copySql'), icon: 'code', onSelect: () => copy('sql') },
        { separator: true },
        { label: t('browse.downloadCsv'), icon: 'file-down', onSelect: () => downloadText(`${table}.csv`, toCsv(), 'text/csv;charset=utf-8') },
        { label: t('browse.downloadJson'), icon: 'file-down', onSelect: () => downloadText(`${table}.json`, grid.serialize(idx, 'json'), 'application/json') },
        { separator: true },
        { label: t('browse.exportTable'), icon: 'download', onSelect: () => navigate(href.export(conn, { db, schema, tables: table })) },
      ];
    }

    updateButtons();
    await load();
    grid.focus();
  },

  destroy() {
    gen++;
    abort?.abort();
    abort = null;
    cleanup?.();
    cleanup = null;
    setLeaveGuard(null);
  },
};
