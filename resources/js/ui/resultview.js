/**
 * Shared rendering of one QueryResult (SQL editor results, routine calls): cancelled / error
 * callouts, "n rows affected" state, a data grid for the first result set and read-only grids
 * for further result sets (`more_results`, e.g. CALL with several SELECTs).
 * @module ui/resultview
 */
import { h, copyText, downloadCsv, downloadText } from './dom.js';
import { icon } from './icons.js';
import { bindMenu } from './menu.js';
import { toast } from './toast.js';
import { createDataGrid } from './datagrid.js';
import { callout, emptyState } from './feedback.js';
import { t, plural } from '../i18n/index.js';
import { highlightSql } from '../sql/highlight.js';

/**
 * Export menu of a result set: copy or download its rows straight from the grid (no extra request).
 * @param {{serialize: (idx: number[], fmt: string) => string}} grid
 * @param {number} count  rows in the set
 * @param {string} filename  without extension
 * @returns {import('./menu.js').MenuItem[]}
 */
export function resultExportItems(grid, count, filename) {
  const rows = (fmt) => grid.serialize(Array.from({ length: count }, (_, i) => i), fmt);
  const copy = (fmt) => copyText(rows(fmt)).then((ok) => (ok ? toast.success(t('grid.copiedRows', { n: count })) : toast.error(t('grid.copyFailed'))));
  return [
    { label: t('grid.copyRowTsv'), icon: 'table-2', onSelect: () => copy('tsv') },
    { label: t('grid.copyJson'), icon: 'braces', onSelect: () => copy('json') },
    { separator: true },
    { label: t('browse.downloadCsv'), icon: 'file-down', onSelect: () => downloadCsv(`${filename}.csv`, rows('csv')) },
    { label: t('browse.downloadJson'), icon: 'file-down', onSelect: () => downloadText(`${filename}.json`, rows('json'), 'application/json') },
    { label: t('browse.downloadTsv'), icon: 'file-down', onSelect: () => downloadText(`${filename}.tsv`, rows('tsvFile'), 'text/tab-separated-values') },
  ];
}

/**
 * Export button of one result set (shown when a query returned several).
 * @param {object} grid
 * @param {number} count  rows in the set
 * @param {number} n  1-based set number
 * @param {() => import('./menu.js').MenuItem[]} [extra]  more entries (after a separator), e.g. the server export
 */
function setExportButton(grid, count, n, extra) {
  const btn = h('button', { type: 'button', class: 'btn btn-ghost btn-sm ms-auto', 'aria-label': `${t('browse.export')}: ${t('sql.exportSet', { n })}` }, icon('download'), h('span', { class: 'hidden sm:inline' }, t('browse.export')));
  bindMenu(btn, () => [...resultExportItems(grid, count, `result-set-${n}`), ...(extra ? [{ separator: true }, ...extra()] : [])], { align: 'end' });
  return btn;
}

/**
 * @param {object} q  QueryResult (+ error_code, more_results)
 * @param {object} [o]
 * @param {string} [o.quote]  identifier quote char for grid copy-as-SQL
 * @param {string} [o.dialect]  driver id for SQL literals in copy actions (mysql, pgsql, sqlite, sqlsrv)
 * @param {string} [o.ariaLabel]
 * @param {boolean} [o.editable]  first grid inline-editable
 * @param {Function} [o.onEdit]  datagrid onEdit
 * @param {string} [o.tableName]
 * @param {Array} [o.columns]  grid columns for the first set (default: q.columns)
 * @param {string} [o.setHeight='h-72']  height class of each set when there are several
 * @param {() => import('./menu.js').MenuItem[]} [o.firstExportItems]  extra export entries of result set 1 when
 *   there are several sets (the caller then leaves out its own export button, so set 1 has one menu)
 * @returns {{el: HTMLElement, grid: object|null, grids: object[], destroy: () => void}}  grid = first set's grid
 */
export function createResultView(q, o = {}) {
  const grids = [];
  const done = (el, grid = null) => ({ el, grid, grids, destroy: () => grids.forEach((g) => g.destroy()) });
  if (q.error_code === 'cancelled') {
    return done(h('div', { class: 'flex-1 overflow-auto p-4' }, callout('warning', h('div', {},
      h('div', { class: 'font-medium' }, t('sql.cancelledStatement')),
      h('div', { class: 'mt-1 text-xs text-muted', dir: 'auto' }, q.error),
      q.sql ? h('pre', { class: 'mt-2 overflow-auto bg-surface p-2 font-mono text-xs', dir: 'ltr' }, highlightSql(q.sql)) : null))));
  }
  if (q.error) {
    return done(h('div', { class: 'flex-1 overflow-auto p-4' }, callout('danger', h('div', {},
      h('div', { class: 'font-medium' }, q.error),
      q.sql ? h('pre', { class: 'mt-2 overflow-auto bg-surface p-2 font-mono text-xs', dir: 'ltr' }, highlightSql(q.sql)) : null))));
  }
  if (!q.is_result_set) {
    return done(h('div', { class: 'flex flex-1 items-center justify-center p-6' }, emptyState({ icon: 'circle-check', title: plural('sql.affected', q.affected ?? 0), message: q.insert_id ? t('sql.insertId', { id: q.insert_id }) : undefined })));
  }
  const label = o.ariaLabel || t('sql.results');
  const first = createDataGrid({
    columns: o.columns || q.columns.map((c) => ({ name: c.name, type: c.type })),
    rows: q.rows,
    tableName: o.tableName || 'result',
    quote: o.quote, dialect: o.dialect,
    ariaLabel: label,
    editable: !!o.editable,
    onEdit: o.onEdit,
    className: 'min-h-0 flex-1',
  });
  grids.push(first);
  if (!q.more_results?.length) return done(first.el, first);
  const height = o.setHeight || 'h-72';
  // Several result sets: the first keeps the caller's actions, the others are read-only grids below.
  const sets = [h('section', { class: `flex ${height} shrink-0 flex-col`, 'aria-label': t('sql.resultSetN', { n: 1 }) },
    h('div', { class: 'flex items-center gap-2 border-b border-border bg-surface-2 px-3 py-1 text-xs' },
      h('span', { class: 'font-medium' }, t('sql.resultSetN', { n: 1 })), h('span', { class: 'text-muted tabular-nums' }, plural('sql.rows', q.rows.length)),
      setExportButton(first, q.rows.length, 1, o.firstExportItems)), first.el)];
  q.more_results.forEach((m, i) => {
    const setLabel = t('sql.resultSetN', { n: i + 2 });
    const meta = m.is_result_set ? plural('sql.rows', m.rows.length) : plural('sql.affected', m.affected ?? 0);
    let body;
    let exportGrid = null;
    if (m.is_result_set) {
      const g = createDataGrid({
        columns: m.columns.map((c) => ({ name: c.name, type: c.type })), rows: m.rows, tableName: 'result', quote: o.quote, dialect: o.dialect,
        ariaLabel: `${label}: ${setLabel}`, editable: false, className: 'min-h-0 flex-1',
      });
      grids.push(g);
      body = g.el;
      exportGrid = g;
    } else {
      body = h('div', { class: 'p-3 text-xs text-muted' }, meta);
    }
    sets.push(h('section', { class: `flex shrink-0 flex-col border-t border-border ${m.is_result_set ? height : ''}`, 'aria-label': setLabel },
      h('div', { class: 'flex items-center gap-2 border-b border-border bg-surface-2 px-3 py-1 text-xs' },
        h('span', { class: 'font-medium' }, setLabel), h('span', { class: 'text-muted tabular-nums' }, meta),
        m.truncated ? h('span', { class: 'badge badge-warning', title: t('sql.truncatedHint') }, t('sql.truncated')) : null,
        m.is_result_set ? setExportButton(exportGrid, m.rows.length, i + 2) : null),
      body));
  });
  return done(h('div', { class: 'min-h-0 flex-1 overflow-auto' }, sets), first);
}
