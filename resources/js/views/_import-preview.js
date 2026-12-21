/**
 * CSV preview of the import view: the first rows as they will be read, with a select per file
 * column for the table column it goes to.
 * @module views/_import-preview
 */
import { h, cls } from '../ui/dom.js';
import { callout } from '../ui/feedback.js';
import { t } from '../i18n/index.js';
import { PREVIEW_ROWS } from './_import-csv.js';

/**
 * @param {object} o
 * @param {string[][]} o.rows  parsed rows, including the header row
 * @param {object} o.csv  CSV options (table, header, null_as, empty_as_null)
 * @param {string[]} o.tableCols  empty until a table is chosen
 * @param {string[]} o.mapping  per file column: table column or '' (skip)
 * @param {(i: number, column: string) => void} o.onMap
 * @returns {HTMLElement}
 */
export function csvPreview({ rows, csv, tableCols, mapping, onMap }) {
  const header = csv.header ? rows[0] || [] : null;
  const data = (csv.header ? rows.slice(1) : rows).slice(0, PREVIEW_ROWS);
  const used = mapping.filter(Boolean);
  const duplicates = used.filter((v, i) => used.indexOf(v) !== i);

  const columnSelect = (mapped, i) => h('select', {
    class: cls('select input-sm min-w-[8rem]', !mapped && 'text-muted'), 'aria-label': t('import.mapColumn', { n: i + 1 }),
    onChange: (e) => onMap(i, e.target.value),
  },
  h('option', { value: '' }, t('import.skipColumn')),
  tableCols.map((n) => h('option', { value: n, selected: n === mapped }, n)));

  const cell = (v) => {
    const isNull = v === undefined || v === csv.null_as || (csv.empty_as_null && v === '');
    return h('td', { class: 'max-w-[16rem] truncate', dir: 'auto', title: v ?? '' }, isNull ? h('span', { class: 'badge-null' }, 'NULL') : v);
  };

  return h('section', { class: 'space-y-2', 'aria-label': t('import.preview') },
    h('div', { class: 'flex flex-wrap items-baseline gap-2' },
      h('h3', { class: 'text-[13.5px] font-semibold' }, t('import.preview')),
      h('span', { class: 'text-xs text-muted' }, t('import.previewHint', { n: data.length }))),
    csv.table && !used.length ? callout('warning', t('import.noMapping')) : null,
    duplicates.length ? callout('warning', t('import.duplicateMapping', { cols: [...new Set(duplicates)].join(', ') })) : null,
    h('div', { class: 'card overflow-x-auto' }, h('table', { class: 'table-grid' },
      h('thead', {},
        h('tr', {}, mapping.map((_, i) => h('th', { class: 'whitespace-nowrap' }, header ? h('span', { dir: 'auto' }, header[i] ?? '') : t('import.columnN', { n: i + 1 })))),
        tableCols.length ? h('tr', {}, mapping.map((mapped, i) => h('th', { class: 'font-normal' }, columnSelect(mapped, i)))) : null),
      h('tbody', {}, data.map((r) => h('tr', {}, mapping.map((_, i) => cell(r[i]))))))));
}
