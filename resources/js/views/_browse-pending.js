/**
 * Pending changes of the browse tab. Batch mode (default, persisted in localStorage) stages
 * inline edits, row deletes and row-form inserts / edits in the model (state.pending) and marks
 * them in the grid; this module owns the edit mode, the pending bar, the review-and-apply dialog
 * (table.applyChanges) and the "apply or discard first?" question before the rows are replaced.
 * @module views/_browse-pending
 */
import { h, modKey, isMac } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { confirmDialog, openModal } from '../ui/modal.js';
import { toast, toastError, announce } from '../ui/toast.js';
import { t, plural, fmtNumber } from '../i18n/index.js';
import { api } from '../api.js';
import { storage } from '../store.js';
import { setLeaveGuard } from '../router.js';
import { reviewSqlDialog } from './_table-editor.js';

const MODE_KEY = 'browse.editMode'; // 'batch' (default) | 'immediate'

/** Ask what to do with n pending changes. @returns {Promise<'apply'|'discard'|null>} */
function askApplyOrDiscard(n) {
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

/**
 * @param {object} o
 * @param {object} o.state  createBrowseState()
 * @param {{conn: any, db: string, schema?: string, table: string}} o.base  table address for the API
 * @param {boolean} o.readOnly
 * @param {object} o.grid  createDataGrid()
 * @param {() => void} o.onChange  the pending changes were touched (after the grid was redrawn)
 * @param {(opts?: {selectKeys?: string[]}) => Promise<void>} o.reload
 */
export function createPendingChanges({ state, base, readOnly, grid, onChange, reload }) {
  const { pending } = state;
  let batch = storage.get(MODE_KEY) !== 'immediate';
  let announced = 0;
  let reviewing = null; // one at a time: the same changes must not be applied twice
  const bar = h('div', { 'data-toast-avoid': true, class: 'reveal reveal-up border-t border-border bg-surface px-3 py-2 sm:px-4', role: 'region', 'aria-label': t('browse.pending.label'), hidden: true });

  const hasPending = () => batch && !readOnly && pending.count() > 0;

  function changed() {
    grid.redraw();
    drawBar();
    onChange();
  }

  /** The number of staged new rows changed: hand the new row list to the grid. */
  function rowsReplaced() {
    grid.setData({ rows: state.rows() });
    grid.clearSelection();
  }

  function drawBar() {
    const n = batch && !readOnly ? pending.count() : 0;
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
      h('button', { type: 'button', class: 'btn btn-sm shrink-0', onClick: () => confirmDiscard() }, icon('x'), t('browse.pending.discard')),
      h('button', { type: 'button', class: 'btn btn-primary btn-sm shrink-0', title: `${t('browse.pending.review')} (${shortcut})`, 'aria-keyshortcuts': isMac() ? 'Meta+S' : 'Control+S', onClick: () => review() },
        icon('play'), t('browse.pending.review'))));
  }

  function discard() {
    const dropsNew = pending.counts().insert > 0;
    pending.discardAll();
    grid.setData({ rows: state.rows() });
    if (dropsNew) grid.clearSelection();
    changed();
  }

  async function confirmDiscard() {
    const n = pending.count();
    if (!n) return;
    const ok = await confirmDialog({ title: t('browse.pending.discardTitle'), message: plural('browse.pending.discardMessage', n), confirmLabel: t('browse.pending.discard'), danger: true });
    if (ok) discard();
  }

  /** Point the grid at the change the server rejected (error.details.index). */
  function markFailed(e, rows) {
    const i = e?.details?.index;
    pending.setFailed(Number.isInteger(i) && rows[i] !== undefined ? rows[i] : null);
    grid.redraw();
  }

  /** What is typed in an open cell editor counts, too: losing the focus stages it. */
  function commitOpenEditor() {
    if (document.activeElement?.classList?.contains('dg-editor')) document.activeElement.blur();
  }

  /**
   * Preview the batch, show the SQL review dialog and apply on confirm.
   * @param {{reload?: boolean}} [opts]  reload=false when the caller loads anyway (paging …)
   * @returns {Promise<boolean>} true when applied
   */
  function review(opts) {
    reviewing ??= previewAndApply(opts).finally(() => { reviewing = null; });
    return reviewing;
  }

  async function previewAndApply(opts = {}) {
    commitOpenEditor();
    if (!hasPending()) return false;
    const { changes, rows } = pending.toChanges();
    let prev;
    try {
      prev = await api('table.applyChanges', { ...base, changes, preview: true });
    } catch (e) {
      markFailed(e, rows);
      toastError(e, t('browse.pending.previewFailed'));
      return false;
    }
    commitOpenEditor();
    if (JSON.stringify(pending.toChanges().changes) !== JSON.stringify(changes)) return previewAndApply(opts); // edited meanwhile
    pending.setFailed(null);
    grid.redraw();
    const res = await reviewSqlDialog({
      title: t('browse.pending.reviewTitle', { table: base.table }),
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
    const selectKeys = state.selectedIds();
    pending.reset(state.result.rows);
    toast.success(plural('browse.pending.applied', changes.length));
    drawBar();
    if (opts.reload !== false) {
      await reload({ selectKeys });
      if (document.activeElement === document.body) grid.focus(); // the bar with the button is gone
    }
    return true;
  }

  /** Before paging/sorting/filtering/leaving: true when it is OK to go on. */
  async function resolve() {
    if (!hasPending()) return true;
    const choice = await askApplyOrDiscard(pending.count());
    if (choice === 'apply') return review({ reload: false });
    if (choice === 'discard') { discard(); return true; }
    return false;
  }

  async function setMode(toBatch) {
    if (toBatch === batch) return;
    if (!toBatch && !(await resolve())) return;
    batch = toBatch;
    storage.set(MODE_KEY, batch ? 'batch' : 'immediate');
    changed();
    if (!batch) reload(); // shows rows inserted by a batch applied just now
  }

  function revertCell(di, ci) {
    if (!batch || !pending.revertCell(di, ci)) return false;
    changed();
    return true;
  }

  function revertRows(rows) {
    const dropsNew = rows.some((di) => pending.isNew(di));
    [...rows].sort((a, b) => b - a).forEach((di) => pending.revertRow(di));
    if (dropsNew) rowsReplaced();
    changed();
  }

  return {
    bar,
    drawBar,
    hasPending,
    resolve,
    /** Edits are staged (else: saved immediately, one request per edit). */
    isBatch: () => batch,
    isDeleted: (di) => batch && pending.rowState(di) === 'deleted',

    /** Stage a cell edit the grid has already put into the row (`before`: the row as it was). */
    editCell(di, ci, before) {
      if (pending.rowState(di) === 'deleted') throw new Error(t('browse.pending.rowDeleted'));
      pending.editCell(di, ci, before);
      changed();
    },
    updateRows(rows, values) {
      rows.forEach((di) => pending.setValues(di, values));
      changed();
    },
    insertRow(values) {
      const di = pending.addRow(values);
      grid.setData({ rows: state.rows() });
      grid.setSelection([di]);
      changed();
    },
    /** Mark rows deleted, or unmark them when all are; staged new rows are dropped. */
    toggleDelete(rows) {
      const dropsNew = rows.some((di) => pending.isNew(di));
      pending.toggleDelete(rows);
      if (dropsNew) rowsReplaced();
      changed();
    },
    revertCell,

    /** How the grid shows pending changes. */
    decoration: {
      rowClass(di) {
        if (!batch) return null;
        if (pending.isFailed(di)) return 'dg-row-failed';
        const st = pending.rowState(di);
        return st === 'deleted' ? 'dg-row-deleted' : st === 'new' ? 'dg-row-new' : null;
      },
      cellClass: (di, ci) => (batch && pending.cellState(di, ci) ? 'dg-cell-edited' : null),
      rowLabel(di) {
        if (!batch) return null;
        if (pending.isFailed(di)) return t('a11y.rowFailed');
        const st = pending.rowState(di);
        return st === 'deleted' ? t('a11y.rowDeleted') : st === 'new' ? t('a11y.rowNew') : null;
      },
      cellLabel: (di, ci) => (batch && pending.cellState(di, ci) ? t('a11y.cellEdited') : null),
    },

    /** Row menu entries that undo pending changes (cell `ci` of a single row, whole rows). */
    revertMenuItems(rows, ci) {
      if (!batch) return [];
      const items = [];
      const edited = rows.filter((di) => pending.rowState(di) && pending.rowState(di) !== 'deleted');
      if (rows.length === 1 && ci !== undefined && pending.cellState(rows[0], ci)) {
        items.push({ separator: true }, { label: t('browse.pending.revertCell'), icon: 'history', hint: 'Esc', onSelect: () => revertCell(rows[0], ci) });
      } else if (edited.length) items.push({ separator: true });
      if (edited.length) items.push({ label: plural('browse.pending.revertRow', edited.length), icon: 'history', onSelect: () => revertRows(edited) });
      return items;
    },
    modeMenuItems: () => [
      { header: t('browse.pending.modeHeader') },
      { label: t('browse.pending.modeBatch'), checked: batch, onSelect: () => setMode(true) },
      { label: t('browse.pending.modeImmediate'), checked: !batch, onSelect: () => setMode(false) },
    ],

    /**
     * Ask about pending changes before the page is left; Ctrl/Cmd+S reviews them.
     * @param {HTMLElement} view
     * @returns {() => void} remove the shortcut
     */
    installGuards(view) {
      const onKey = (e) => {
        if (!modKey(e) || e.altKey || (e.key !== 's' && e.key !== 'S') || readOnly || !view.isConnected) return;
        e.preventDefault();
        if (document.querySelector('dialog[open]')) return;
        review();
      };
      window.addEventListener('keydown', onKey, true);
      setLeaveGuard(view, {
        dirty: () => { commitOpenEditor(); return hasPending(); },
        confirm: async () => {
          const leave = await resolve();
          if (!leave && document.activeElement === document.body) grid.focus(); // the cell editor is gone
          return leave;
        },
      });
      return () => window.removeEventListener('keydown', onKey, true);
    },
  };
}
