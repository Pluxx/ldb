/**
 * Header row of the grid: select-all checkbox, sort buttons and column resize handles.
 * @module ui/_grid-header
 */
import { h, cls, dragPointer } from './dom.js';
import { icon } from './icons.js';
import { t } from '../i18n/index.js';

/**
 * @param {import('./_grid-model.js').GridModel} model
 * @param {object} on
 * @param {(checked: boolean) => void} on.selectAll
 * @param {(name: string, multi: boolean) => void} on.sort
 * @param {() => void} on.resize  a column width changed
 */
export function createGridHeader(model, on) {
  const colgroup = h('colgroup');
  const row = h('tr', { role: 'row', 'aria-rowindex': '1' });

  function selectAllCell() {
    const all = h('input', {
      type: 'checkbox', class: 'checkbox', 'aria-label': t('grid.selectAll'), tabindex: '-1', 'data-hc': '-1',
      onChange: (e) => on.selectAll(e.target.checked),
    });
    return h('th', { class: 'dg-sticky', style: { insetInlineStart: '0px', width: `${model.leadWidth}px` }, role: 'columnheader', 'aria-colindex': '1' },
      h('div', { class: 'flex h-full items-center justify-center' }, all));
  }

  function columnCell(ci, di) {
    const c = model.columns[ci];
    const si = model.sort.findIndex((s) => s.column === c.name);
    const sdir = si >= 0 ? model.sort[si].dir : null;
    const sticky = di === 0;
    const handle = h('span', { class: 'dg-resize', 'aria-hidden': 'true', title: t('grid.resizeHint'), onPointerdown: (e) => startResize(e, ci, handle) });
    const btn = h('button', {
      type: 'button',
      tabindex: '-1',
      'data-hc': String(di),
      class: 'flex h-full w-full min-w-0 items-center gap-1.5 px-2.5 text-start hover:bg-surface-3/60',
      title: [c.type ? `${c.name} · ${c.type}` : c.name, c.comment].filter(Boolean).join('\n'),
      'aria-keyshortcuts': 'Shift+ArrowLeft Shift+ArrowRight', // column width
      onClick: (e) => on.sort(c.name, e.shiftKey),
      onKeydown: (e) => {
        if (!e.shiftKey || (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight')) return;
        e.preventDefault();
        e.stopPropagation();
        setWidth(ci, model.widths[ci] + (e.key === 'ArrowRight' ? 16 : -16) * inlineDir());
      },
    },
    c.primary ? icon('key-round', 'size-3 text-warning') : (c.fk ? icon('link', 'size-3 text-info') : null),
    h('span', { class: 'min-w-0 truncate text-[12.5px] font-semibold', dir: 'auto' }, c.name),
    c.type ? h('span', { class: 'hidden min-w-0 shrink-[1000] truncate font-mono text-[10.5px] font-normal text-subtle sm:inline' }, c.type.toLowerCase()) : null,
    h('span', { class: 'ms-auto flex items-center text-fg' },
      sdir ? icon(sdir === 'ASC' ? 'arrow-up' : 'arrow-down', 'size-3.5') : null,
      sdir && model.sort.length > 1 ? h('span', { class: 'text-[10px]' }, String(si + 1)) : null));
    return h('th', {
      role: 'columnheader',
      class: cls(sticky && 'dg-sticky dg-sticky-last'),
      style: sticky ? { insetInlineStart: `${model.leadWidth}px` } : null,
      'aria-sort': sdir ? (sdir === 'ASC' ? 'ascending' : 'descending') : 'none',
      'aria-colindex': String(di + 1 + model.leadCols),
      'data-ci': String(ci),
      'data-col': c.name, // test hook (E2E)
    }, btn, handle);
  }

  const inlineDir = () => (document.documentElement.dir === 'rtl' ? -1 : 1);
  const colOf = (ci) => colgroup.children[model.display.indexOf(ci) + model.leadCols];

  function setWidth(ci, width) {
    model.widths[ci] = Math.max(48, Math.round(width));
    colOf(ci).style.width = `${model.widths[ci]}px`;
    on.resize();
  }

  /** Width that shows the longest rendered value and the column name. */
  function fitWidth(ci) {
    colOf(ci).style.width = '48px';
    const name = row.querySelector(`th[data-ci="${ci}"] button > span`);
    let width = name.scrollWidth + 56; // icons and sort arrow
    row.closest('table').querySelectorAll(`td[data-c="${model.display.indexOf(ci)}"]`).forEach((td) => {
      width = Math.max(width, td.scrollWidth + 4, ...[...td.children].map((x) => x.scrollWidth + 48));
    });
    return Math.min(640, width);
  }

  const fit = (ci) => setWidth(ci, fitWidth(ci));

  function startResize(e, ci, handle) {
    if (e.button !== 0) return;
    e.preventDefault();
    e.stopPropagation();
    const start = model.widths[ci];
    handle.classList.add('is-active');
    dragPointer(e, (dx) => setWidth(ci, start + dx * inlineDir()), (dragged) => {
      handle.classList.remove('is-active');
      if (!dragged) fit(ci);
    });
  }

  return {
    colgroup,
    row,
    /** Fit a column's width to its content. */
    fit,
    render() {
      colgroup.replaceChildren();
      row.replaceChildren();
      if (model.leadCols) {
        colgroup.appendChild(h('col', { style: { width: `${model.leadWidth}px` } }));
        row.appendChild(selectAllCell());
      }
      model.display.forEach((ci, di) => {
        colgroup.appendChild(h('col', { style: { width: `${model.widths[ci]}px` } }));
        row.appendChild(columnCell(ci, di));
      });
    },
    /** Checked / indeterminate state of the select-all checkbox. */
    syncSelectAll(selectedCount) {
      const cb = row.querySelector('input[type=checkbox]');
      if (!cb) return;
      cb.checked = model.rows.length > 0 && selectedCount === model.rows.length;
      cb.indeterminate = selectedCount > 0 && selectedCount < model.rows.length;
    },
  };
}
