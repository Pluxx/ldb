/**
 * Export menu of the browse tab: copy / download the selected rows (or the page) in the browser,
 * or go to the server-side export of the whole table.
 * @module views/_browse-export
 */
import { copyText, downloadCsv, downloadText } from '../ui/dom.js';
import { toast } from '../ui/toast.js';
import { t, plural } from '../i18n/index.js';
import { href, navigate } from '../router.js';

/**
 * @param {{conn: any, db: string, schema?: string, table: string}} base
 * @param {object} state  createBrowseState()
 * @param {object} grid  createDataGrid()
 * @returns {import('../ui/menu.js').MenuItem[]}
 */
export function exportMenuItems({ conn, db, schema, table }, state, grid) {
  const idx = state.selection.length ? state.selection : state.rows().map((_, i) => i);
  const scope = state.selection.length ? plural('browse.scopeSelected', state.selection.length) : t('browse.scopePage');
  const copy = (fmt, rows = idx) => copyText(grid.serialize(rows, fmt)).then((ok) => (ok ? toast.success(t('grid.copiedRows', { n: rows.length })) : toast.error(t('grid.copyFailed'))));
  // UPDATE / WHERE need the key the row has on the server: not new, key not edited
  const columns = state.result?.columns || [];
  const hasStoredKey = (di) => !state.pending.isNew(di) && !columns.some((c, ci) => c.primary && state.pending.cellState(di, ci));
  const keyed = state.result?.primary_key?.length ? idx.filter(hasStoredKey) : [];
  const canUpdate = columns.some((c) => !c.primary && !c.generated);
  return [
    { header: scope },
    { label: t('grid.copyRowTsv'), icon: 'table-2', onSelect: () => copy('tsv') },
    { label: t('grid.copyJson'), icon: 'braces', onSelect: () => copy('json') },
    { label: t('grid.copySql'), icon: 'code', onSelect: () => copy('sql') },
    ...(keyed.length && canUpdate ? [{ label: t('grid.copyUpdate'), icon: 'code', onSelect: () => copy('update', keyed) }] : []),
    ...(keyed.length ? [{ label: t('grid.copyWhere'), icon: 'code', onSelect: () => copy('where', keyed) }] : []),
    { separator: true },
    { label: t('browse.downloadCsv'), icon: 'file-down', onSelect: () => downloadCsv(`${table}.csv`, grid.serialize(idx, 'csv')) },
    { label: t('browse.downloadJson'), icon: 'file-down', onSelect: () => downloadText(`${table}.json`, grid.serialize(idx, 'json'), 'application/json') },
    { separator: true },
    { label: t('browse.exportTable'), icon: 'download', onSelect: () => navigate(href.export(conn, { db, schema, tables: table })) },
  ];
}
