/**
 * Record view of the data grid: one row vertically, with previous / next.
 * @module ui/recordview
 */
import { h, cls } from './dom.js';
import { icon } from './icons.js';
import { openModal } from './modal.js';
import { t, fmtNumber } from '../i18n/index.js';
import { prettyJson } from '../sql/highlight.js';

/** Boxed value; `followFk` adds a link button to foreign-key values. */
function valueNode(v, col, followFk) {
  const box = 'min-w-0 rounded-lg border border-border bg-surface-2/40 px-3 py-2 text-[13px]';
  if (v === undefined) return h('div', { class: box }, h('span', { class: 'badge badge-null' }, 'DEFAULT'));
  if (v === null) return h('div', { class: box }, h('span', { class: 'badge badge-null' }, 'NULL'));
  if (typeof v === 'object' && v.$binary !== undefined) {
    return h('div', { class: box }, h('span', { class: 'badge', title: t('grid.binaryTitle') }, icon('binary'), t('grid.binary')));
  }
  const isJson = typeof v === 'object' || /json/i.test(col.type || '');
  let str = typeof v === 'object' ? JSON.stringify(v) : String(v);
  if (isJson) str = prettyJson(str);
  const text = h('span', { class: cls('min-w-0 flex-1 whitespace-pre-wrap break-words [overflow-wrap:anywhere]', isJson && 'font-mono text-[12.5px]'), dir: isJson ? 'ltr' : 'auto' }, str);
  const fk = col.fk && followFk
    ? h('button', { type: 'button', class: 'hit-24 inline-flex shrink-0 rounded p-0.5 text-info hover:bg-info/10', title: t('grid.followFk', { table: col.fk.table }), 'aria-label': t('grid.followFk', { table: col.fk.table }), onClick: () => followFk(col, v) }, icon('arrow-right', 'size-3.5'))
    : null;
  return h('div', { class: cls(box, 'flex items-start gap-2') }, text, fk);
}

/**
 * Read-only record view: one row shown vertically (field name → value) with the row form's field
 * layout, long values wrapped, NULL / DEFAULT / binary badges, JSON pretty-printed and foreign-key
 * links. Previous / next buttons and ←/→ (mirrored in RTL) or j/k move through the rows; with
 * `pageNav` they continue on the previous / next page at the ends.
 * @param {object} o
 * @param {string} o.title
 * @param {{name: string, type?: string, primary?: boolean, fk?: {table: string, column: string}|null}[]} o.columns
 * @param {number|(() => number)} o.count  number of rows (a function when pages can change)
 * @param {number} o.index  row to show first (0-based)
 * @param {() => number} [o.offset]  absolute position of row 0 (page offset); shown as "Row 26 of …"
 * @param {() => number|null} [o.total]  total rows (null = unknown: "Row 26")
 * @param {{can: (dir: 1|-1) => boolean, blocked?: () => string|null, go: (dir: 1|-1) => Promise<number|null>}} [o.pageNav]
 *   page change at the ends: `can` = there is such a page, `blocked` = reason it cannot be loaded now
 *   (button disabled with that hint), `go` loads it and resolves to the row to show (null = failed)
 * @param {(index: number) => any[]} o.getRow
 * @param {(col: object, value: any, index: number) => void} [o.onFkClick]  follow a foreign key (dialog closes first)
 * @param {(index: number) => boolean} [o.canEdit]  with onEdit: whether "Edit" is enabled for the row
 * @param {(index: number) => void} [o.onEdit]  open the edit flow (dialog closes first); omit to hide "Edit"
 * @param {(index: number) => void} [o.onIndex]  the shown row changed
 * @returns {import('./modal.js').ModalHandle}
 */
export function openRecordView(o) {
  const count = () => (typeof o.count === 'function' ? o.count() : o.count);
  let index = Math.max(0, Math.min(count() - 1, o.index));
  let busy = false; // a page is loading
  const list = h('div', { class: 'grid gap-3' });
  const pos = h('span', { class: 'min-w-0 text-[12.5px] text-muted tabular-nums', 'aria-live': 'polite' });
  const prevBtn = h('button', { type: 'button', class: 'btn btn-sm btn-icon', 'aria-label': t('grid.recordPrev'), title: `${t('grid.recordPrev')} (k)`, onClick: () => go(-1) }, icon('chevron-left'));
  const nextBtn = h('button', { type: 'button', class: 'btn btn-sm btn-icon', 'aria-label': t('grid.recordNext'), title: `${t('grid.recordNext')} (j)`, onClick: () => go(1) }, icon('chevron-right'));
  const editBtn = o.onEdit ? h('button', { type: 'button', class: 'btn btn-sm', onClick: () => { const k = index; m.close(); o.onEdit(k); } }, icon('pencil'), t('browse.edit')) : null;
  const closeBtn = h('button', { type: 'button', class: 'btn btn-sm btn-ghost', onClick: () => m.close() }, t('common.close'));
  const edge = (dir) => (dir < 0 ? index <= 0 : index >= count() - 1);
  /** Button state: inside the page, or at an end with a page to load (and nothing blocking it). */
  function syncNav() {
    [[prevBtn, -1, 'grid.recordPrev', 'k'], [nextBtn, 1, 'grid.recordNext', 'j']].forEach(([btn, dir, key, kbd]) => {
      const pageable = edge(dir) && !!o.pageNav?.can(dir);
      const blocked = pageable ? o.pageNav.blocked?.() || null : null;
      btn.disabled = edge(dir) && (!pageable || !!blocked); // not while busy: keeps the focus (go() ignores clicks)
      btn.title = blocked || `${t(key)} (${kbd})`;
    });
  }
  syncNav();
  const m = openModal({
    title: o.title,
    body: list,
    size: 'lg',
    actions: [h('div', { class: 'me-auto flex items-center gap-1.5' }, prevBtn, pos, nextBtn), editBtn, closeBtn].filter(Boolean),
    initialFocus: nextBtn.disabled ? closeBtn : nextBtn,
  });

  const followFk = (col, v) => { m.close(); o.onFkClick(col, v, index); };

  function render() {
    const row = o.getRow(index) || [];
    list.replaceChildren(...o.columns.map((col, i) => h('div', { class: 'grid gap-1' },
      h('div', { class: 'flex min-w-0 items-baseline gap-2' },
        h('span', { class: 'label mb-0 min-w-0 truncate', dir: 'auto' },
          col.primary ? icon('key-round', 'me-1 inline size-3 text-warning') : (col.fk ? icon('link', 'me-1 inline size-3 text-info') : null), col.name),
        col.type ? h('span', { class: 'min-w-0 truncate font-mono text-[11px] text-subtle', dir: 'ltr' }, String(col.type).toLowerCase()) : null),
      valueNode(row[i], col, o.onFkClick ? followFk : null))));
    const n = (o.offset ? o.offset() : 0) + index + 1;
    const total = o.total ? o.total() : count();
    pos.textContent = total === null || total === undefined
      ? t('grid.recordPositionN', { n: fmtNumber(n) })
      : t('grid.recordPosition', { n: fmtNumber(n), total: fmtNumber(total) });
    syncNav();
    if (editBtn) {
      const ok = o.canEdit ? o.canEdit(index) : true;
      editBtn.disabled = !ok;
    }
    m.body.scrollTop = 0;
  }

  async function go(delta) {
    if (busy) return;
    const had = document.activeElement;
    const next = index + delta;
    if (next < 0 || next >= count()) {
      if (!o.pageNav?.can(delta) || o.pageNav.blocked?.()) return;
      busy = true;
      m.body.setAttribute('aria-busy', 'true');
      let k = null;
      try { k = await o.pageNav.go(delta); } catch { k = null; }
      busy = false;
      m.body.removeAttribute('aria-busy');
      if (!m.dialog.open) return;
      if (k !== null && k !== undefined && count() > 0) index = Math.max(0, Math.min(count() - 1, k));
    } else {
      index = next;
    }
    render();
    o.onIndex?.(index);
    // keep focus inside the dialog when the focused button got disabled at either end
    if (had === nextBtn && nextBtn.disabled) (prevBtn.disabled ? closeBtn : prevBtn).focus();
    else if (had === prevBtn && prevBtn.disabled) (nextBtn.disabled ? closeBtn : nextBtn).focus();
  }

  m.dialog.addEventListener('keydown', (e) => {
    if (e.altKey || e.ctrlKey || e.metaKey || e.isComposing) return;
    if (e.target.closest?.('input, textarea, select, [contenteditable="true"]')) return;
    const rtl = document.documentElement.dir === 'rtl';
    let d = 0;
    if (e.key === 'j') d = 1;
    else if (e.key === 'k') d = -1;
    else if (e.key === 'ArrowRight') d = rtl ? -1 : 1;
    else if (e.key === 'ArrowLeft') d = rtl ? 1 : -1;
    if (!d) return;
    e.preventDefault();
    go(d);
  });

  render();
  return m;
}
