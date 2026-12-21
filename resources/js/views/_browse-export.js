/**
 * Export menu of the browse tab: copy / download the selected rows (or the page) in the browser,
 * or go to the server-side export of the whole table.
 * @module views/_browse-export
 */
import { copyText, downloadText } from '../ui/dom.js';
import { toast } from '../ui/toast.js';
import { t, plural } from '../i18n/index.js';
import { href, navigate } from '../router.js';

function csvField(v) {
  if (v === null || v === undefined) return '';
  const s = typeof v === 'object' ? (v.$binary !== undefined ? '' : JSON.stringify(v)) : String(v);
  return /[",\n\r]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
}

/** RFC 4180 with a UTF-8 BOM (so spreadsheets detect the encoding). */
function toCsv(header, rows) {
  return `\uFEFF${[header, ...rows].map((r) => r.map(csvField).join(',')).join('\r\n')}`;
}

/**
 * @param {{conn: any, db: string, schema?: string, table: string}} base
 * @param {object} state  createBrowseState()
 * @param {object} grid  createDataGrid()
 * @returns {import('../ui/menu.js').MenuItem[]}
 */
export function exportMenuItems({ conn, db, schema, table }, state, grid) {
  const idx = state.selection.length ? state.selection : state.rows().map((_, i) => i);
  const scope = state.selection.length ? plural('browse.scopeSelected', state.selection.length) : t('browse.scopePage');
  const copy = (fmt) => copyText(grid.serialize(idx, fmt)).then((ok) => (ok ? toast.success(t('grid.copiedRows', { n: idx.length })) : toast.error(t('grid.copyFailed'))));
  return [
    { header: scope },
    { label: t('grid.copyRowTsv'), icon: 'table-2', onSelect: () => copy('tsv') },
    { label: t('grid.copyJson'), icon: 'braces', onSelect: () => copy('json') },
    { label: t('grid.copySql'), icon: 'code', onSelect: () => copy('sql') },
    { separator: true },
    { label: t('browse.downloadCsv'), icon: 'file-down', onSelect: () => downloadText(`${table}.csv`, toCsv(state.columnNames(), idx.map((i) => state.rows()[i])), 'text/csv;charset=utf-8') },
    { label: t('browse.downloadJson'), icon: 'file-down', onSelect: () => downloadText(`${table}.json`, grid.serialize(idx, 'json'), 'application/json') },
    { separator: true },
    { label: t('browse.exportTable'), icon: 'download', onSelect: () => navigate(href.export(conn, { db, schema, tables: table })) },
  ];
}
