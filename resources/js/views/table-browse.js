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
import { copyText } from '../ui/dom.js';
import { createDataGrid } from '../ui/datagrid.js';
import { openRowForm } from '../ui/rowform.js';
import { confirmDialog } from '../ui/modal.js';
import { toast, toastError, announce } from '../ui/toast.js';
import { t, plural } from '../i18n/index.js';
import { api } from '../api.js';
import { appStore } from '../store.js';
import { connections } from '../session.js';
import { serverHint, absoluteUrl } from '../share.js';
import { href, navigate } from '../router.js';
import { getTableInfo, getOverview } from '../data.js';
import { createBrowseState, jsonList } from './_browse-state.js';
import { columnScope, createColumnChoice, createColumnButtons, openColumnsDialog } from './_browse-columns.js';
import { createFilterPanel, createSqlBar, createToolbar } from './_browse-toolbar.js';
import { createAutoRefresh } from './_browse-refresh.js';
import { createLoadStop } from './_browse-stop.js';
import { createPager } from './_browse-pager.js';
import { createPendingChanges } from './_browse-pending.js';
import { exportMenuItems } from './_browse-export.js';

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
    const state = createBrowseState(ctx.params, { readOnly: ro });
    const overview = await getOverview(conn).catch(() => null);
    if (myGen !== gen) return; // left while waiting: do not install timers, listeners or the leave guard
    const canCancel = !!overview?.capabilities?.cancel; // not SQLite (in-process engine)
    let shown = null; // page / page size / order of the rows on screen: restored when a load is stopped or fails

    // ----- parts of the page
    const columnChoice = createColumnChoice({ scope: columnScope(base), limit: jsonList(ctx.params.cols), names: state.columnNames });
    const columnButtons = createColumnButtons({
      choice: columnChoice,
      order: () => state.order,
      onOpen: openColumns,
      onClearLimit: () => { columnChoice.clearLimit(); applyColumns(); },
      onClearHiddenSort: () => change(() => {
        const vis = new Set(columnChoice.shown());
        state.order = state.order.filter((x) => vis.has(x.column));
        state.page = 1;
      }),
    });
    const filters = createFilterPanel(state, (f) => change(() => { state.filters = f; state.page = 1; filters.updateCount(); }));
    const sqlBar = createSqlBar(openInEditor);
    const grid = createGrid(overview?.info?.driver);
    const edits = createPendingChanges({ state, base, readOnly: ro, grid, onChange: () => toolbar.update(), reload: load });
    const pager = createPager(state, change);
    const stop = createLoadStop(conn);
    const autoRefresh = createAutoRefresh({
      view: el,
      isBusy: () => edits.hasPending() || grid.isEditing(),
      onTick: () => load({ quiet: true, selectKeys: state.selectedIds() }),
    });
    const toolbar = createToolbar({
      state,
      readOnly: ro,
      actions: {
        search: (readTerm, onCancel) => change(() => { state.search = readTerm(); state.page = 1; }, onCancel),
        insert: () => rowForm('insert'),
        edit: () => rowForm('edit'),
        duplicate: () => rowForm('duplicate'),
        remove: () => deleteRows(state.selection),
        copyLink: copyViewLink,
        openColumns,
        openRecord,
        refresh: () => change(() => {}),
        exportItems: () => exportMenuItems(base, state, grid),
      },
      filterButton: filters.button,
      columnButtons: columnButtons.buttons,
      autoRefresh,
      modeItems: edits.modeMenuItems,
    });

    el.replaceChildren(toolbar.el, filters.panel, sqlBar.el, grid.el, edits.bar, pager.el);
    const removeGuards = edits.installGuards(el);
    cleanup = () => {
      removeGuards();
      autoRefresh.dispose();
      stop.end(); // ends a Stop retry loop of this view
      toolbar.dispose();
    };

    toolbar.update();
    await load();
    if (!el.contains(document.activeElement)) grid.focus(); // else: in use while the rows were loading

    // ----- grid
    function createGrid(driver) {
      const loadPage = async (dir) => {
        if (edits.hasPending()) return false;
        const want = state.page + dir;
        state.page = want;
        await load();
        return shown?.page === want; // a stopped / failed load restores the shown page
      };
      return createDataGrid({
        columns: [],
        rows: [],
        ariaLabel: t('browse.gridLabel', { table }),
        tableName: table,
        quote: driver && driver !== 'mysql' ? '"' : '`',
        dialect: driver,
        headerMenu: (ci) => {
          const name = state.result?.columns?.[ci]?.name;
          if (name === undefined) return [];
          return [
            { label: t('browse.hideColumn'), icon: 'eye-off', disabled: columnChoice.shown().length <= 1, onSelect: () => hideColumn(name) },
            { label: t('browse.columnsMenu'), icon: 'columns', onSelect: () => openColumns() },
          ];
        },
        record: {
          title: table,
          canEdit: (di) => state.canWrite() && !edits.isDeleted(di),
          onEdit: ro ? undefined : (di) => { grid.setSelection([di]); rowForm('edit'); },
          pageNav: {
            can: (dir) => {
              if (dir < 0) return state.page > 1;
              const pages = state.totalPages();
              return pages ? state.page < pages : (state.result?.rows?.length || 0) === state.perPage;
            },
            blocked: () => (edits.hasPending() ? t('grid.recordPagePending') : null),
            go: loadPage,
          },
        },
        rowOffset: () => (state.page - 1) * state.perPage,
        rowTotal: () => state.result?.total,
        editable: (col) => state.canWrite() && !!col,
        onEdit: async (di, ci, value, orig) => {
          if (edits.isBatch()) { edits.editCell(di, ci, orig); return; }
          await api('table.update', { ...base, key: state.keyOf(orig), values: { [state.result.columns[ci].name]: value } });
        },
        rowClass: (di) => edits.decoration.rowClass(di),
        cellClass: (di, ci) => edits.decoration.cellClass(di, ci),
        rowLabel: (di) => edits.decoration.rowLabel(di),
        cellLabel: (di, ci) => edits.decoration.cellLabel(di, ci),
        onCellEscape: (di, ci) => edits.revertCell(di, ci),
        onSort: (order) => change(() => { state.order = order; state.page = 1; }, () => grid.setData({ rows: state.rows(), sort: state.order })),
        onSelectionChange: (sel) => { state.selection = sel; toolbar.update(); },
        onFkClick: (col, value) => navigate(href.table(conn, db, schema, col.fk.table, 'browse', { where: JSON.stringify([{ column: col.fk.column, op: '=', value }]) })),
        onDeleteKey: (idx) => deleteRows(idx),
        onRowOpen: (di) => { if (ro) return; grid.clearSelection(); state.selection = [di]; rowForm('edit'); },
        rowMenu: (idx, ci) => (ro ? [] : rowMenuItems(idx, ci)),
        className: 'min-h-0 flex-1',
      });
    }

    // ----- columns
    function applyColumns() {
      grid.setData({ rows: state.rows(), visible: columnChoice.visible() });
      columnButtons.update();
    }

    function hideColumn(name) {
      const vis = columnChoice.shown().filter((n) => n !== name);
      if (!vis.length) return;
      columnChoice.show(vis);
      applyColumns();
      announce(t('browse.columnHidden', { column: name }));
    }

    function openColumns() {
      const columns = state.result?.columns || [];
      if (columns.length) openColumnsDialog({ table, columns, choice: columnChoice, onChange: applyColumns });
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
      const cols = columnChoice.visible();
      const link = href.table(conn, db, schema, table, 'browse', {
        where: state.filters.length ? JSON.stringify(state.filters) : undefined,
        order: state.order.length ? JSON.stringify(state.order) : undefined,
        search: state.search || undefined,
        cols: cols ? JSON.stringify(cols) : undefined,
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

    // ----- row actions
    async function rowForm(mode) {
      if (ro) return;
      let info;
      try { info = await getTableInfo(conn, db, schema, table); } catch (e) { toastError(e); return; }
      const di = state.selection[0];
      const row = mode === 'insert' ? null : state.rows()[di];
      if (mode !== 'insert' && !row) return;
      if (mode === 'edit' && edits.isDeleted(di)) { toast.warning(t('browse.pending.rowDeleted')); return; }
      const staged = edits.isBatch(); // batch mode: the form adds to the pending changes instead of saving
      const res = await openRowForm({
        mode, table, columns: info.columns, foreignKeys: info.foreign_keys,
        values: row ? state.rowObject(row) : undefined,
        submitLabel: staged ? t('browse.pending.addToPending') : undefined,
        fkSearch: (column, term) => api('table.fkValues', { ...base, column, term }),
        onSubmit: async (values) => {
          if (staged) {
            if (mode === 'edit') edits.updateRow(di, values); else edits.insertRow(values);
            return true;
          }
          return mode === 'edit'
            ? api('table.update', { ...base, key: state.keyOf(row), values })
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
      if (!state.canWrite()) { toast.warning(t('browse.noPrimaryKey')); return; }
      if (edits.isBatch()) { edits.toggleDelete(idx); return; }
      const ok = await confirmDialog({ title: plural('browse.deleteRows', idx.length), message: plural('browse.deleteConfirm', idx.length), danger: true, confirmLabel: t('common.delete') });
      if (!ok) return;
      try {
        const keys = idx.map((i) => state.keyOf(state.result.rows[i]));
        const res = await api('table.delete', { ...base, keys });
        toast.success(plural('browse.deleted', res?.affected ?? keys.length));
        grid.clearSelection();
        load();
      } catch (e) { toastError(e); }
    }

    function rowMenuItems(idx, ci) {
      const single = idx.length === 1;
      const allDeleted = idx.length > 0 && idx.every((di) => edits.isDeleted(di));
      return [
        { label: t('browse.editRow'), icon: 'pencil', disabled: !state.canWrite() || !single, onSelect: () => { state.selection = idx; rowForm('edit'); } },
        { label: t('browse.duplicate'), icon: 'copy-plus', disabled: !single, onSelect: () => { state.selection = idx; rowForm('duplicate'); } },
        allDeleted
          ? { label: plural('browse.pending.restoreRows', idx.length), icon: 'history', onSelect: () => deleteRows(idx) }
          : { label: plural('browse.deleteRows', idx.length), icon: 'trash', danger: true, disabled: !state.canWrite(), onSelect: () => deleteRows(idx) },
        ...edits.revertMenuItems(idx, ci),
      ];
    }

    // ----- loading
    /** Resolve pending changes, then mutate the state and reload; onCancel when the user keeps editing. */
    async function change(mutate, onCancel) {
      if (!(await edits.resolve())) { onCancel?.(); return; }
      mutate();
      load();
    }

    /**
     * Load the current page.
     * @param {{selectKeys?: string[], quiet?: boolean}} [opts]  quiet: auto-refresh (no overlay, no Stop)
     */
    async function load(opts = {}) {
      abort?.abort();
      abort = new AbortController();
      const my = abort;
      const runId = canCancel && !opts.quiet ? stop.begin(my) : stop.end();
      autoRefresh.loadStarted();
      if (!opts.quiet) grid.setLoading(true, runId ? stop.button : null);
      try {
        const res = await api('table.browse', { ...base, page: state.page, per_page: state.perPage, order: state.order, filters: state.filters, search: state.search || undefined, run_id: runId }, { signal: my.signal });
        if (my !== abort) return;
        if (state.page > 1 && !res.rows.length && res.total > 0) { // page from a link is past the end
          state.page = Math.max(1, Math.ceil(res.total / state.perPage));
          return load(opts);
        }
        showResult(res, opts);
      } catch (e) {
        showLoadError(e, opts);
      } finally {
        if (my === abort) {
          grid.setLoading(false);
          stop.end();
          autoRefresh.loadEnded();
        }
      }
    }

    function showResult(res, { selectKeys, quiet }) {
      state.result = res;
      const moved = !!shown && shown.page !== state.page; // another page starts at its first row
      shown = { page: state.page, perPage: state.perPage, order: state.order };
      state.selection = [];
      grid.setEmptyMessage(null);
      state.pending.reset(res.rows, { columns: state.columnNames(), primaryKey: res.primary_key || [] });
      filters.ensureBuilder(res.columns);
      grid.setData({ columns: res.columns, rows: state.rows(), sort: state.order, visible: columnChoice.visible(), scrollTop: moved ? 0 : undefined });
      columnButtons.update();
      if (selectKeys) {
        const want = new Set(selectKeys);
        grid.setSelection(res.rows.map((row, i) => (want.has(state.rowId(row)) ? i : -1)).filter((i) => i >= 0));
      } else if (!quiet) {
        grid.clearSelection(); // other rows now (page, sort, filter): the grid keeps selections by position
      }
      edits.drawBar();
      sqlBar.show(res);
      pager.update();
      toolbar.update();
      filters.updateCount();
    }

    function showLoadError(e, { quiet }) {
      if (e.code === 'aborted' || e.code === 'auth_required') return; // session expiry: app.js shows it and goes to login
      if (e.code === 'cancelled') { toast.info(t('browse.loadStopped')); restoreShown(t('browse.loadStopped')); return; }
      if (quiet && autoRefresh.isOn()) { autoRefresh.turnOff(); toastError(e, t('browse.autoStopped')); return; }
      toastError(e, t('browse.loadFailed'));
      if (!quiet) restoreShown(t('browse.loadFailed'));
    }

    function restoreShown(message) {
      if (!state.result || !shown) { grid.setEmptyMessage(message); return; }
      state.page = shown.page;
      state.perPage = shown.perPage;
      state.order = shown.order;
      pager.syncSize();
      grid.setData({ rows: state.rows(), sort: state.order });
      pager.update();
    }
  },

  destroy() {
    gen++;
    abort?.abort();
    abort = null;
    cleanup?.();
    cleanup = null;
  },
};
