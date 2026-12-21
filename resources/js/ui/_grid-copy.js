/**
 * Copy actions of the grid: rows as TSV / JSON / SQL INSERT, single values, a column as `IN (…)` list.
 * @module ui/_grid-copy
 */
import { copyText } from './dom.js';
import { toast } from './toast.js';
import { t } from '../i18n/index.js';
import { inList, insertSql } from './sqlliteral.js';
import { cellText, isBinary } from './_grid-cells.js';

const tsvField = (s) => (/[\t\n\r"]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s);

async function copy(text, count) {
  const ok = await copyText(text);
  if (ok) toast.success(count ? t('grid.copiedRows', { n: count }) : t('common.copied'));
  else toast.error(t('grid.copyFailed'));
}

/**
 * @param {import('./_grid-model.js').GridModel} model
 * @param {{table?: string, dialect: string}} o  table name and literal dialect for the SQL formats
 */
export function createGridCopy(model, o) {
  /** Serialize data rows (by index) as 'tsv' | 'json' | 'sql'. */
  function serialize(indexes, format) {
    const cols = model.columns.map((c) => c.name);
    const data = indexes.map((i) => model.rows[i]);
    if (format === 'json') {
      return JSON.stringify(data.map((r) => Object.fromEntries(cols.map((c, i) => [c, isBinary(r[i]) ? null : r[i]]))), null, 2);
    }
    if (format === 'sql') {
      return insertSql({ table: o.table || 'table', columns: model.columns.map((c, i) => ({ name: c.name, numeric: model.numeric[i] })), rows: data, dialect: o.dialect });
    }
    const head = cols.map(tsvField).join('\t');
    return [head, ...data.map((r) => r.map((v) => tsvField(cellText(v))).join('\t'))].join('\n');
  }

  return {
    serialize,
    value: (v) => copy(cellText(v)),
    rows: (indexes, format) => copy(serialize(indexes, format), indexes.length),
    /** `IN (…)` list of a data column over data rows (nothing to copy when every value is NULL). */
    async inList(ci, indexes) {
      const sql = inList(indexes.map((i) => model.rows[i]?.[ci]), o.dialect, { numeric: model.numeric[ci] });
      if (sql === null) { toast.info(t('grid.inListEmpty')); return; }
      await copy(sql);
    },
  };
}
