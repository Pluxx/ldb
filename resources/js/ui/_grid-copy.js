/**
 * Copy actions of the grid: rows as TSV / JSON / SQL INSERT, single values, a column as `IN (…)` list.
 * @module ui/_grid-copy
 */
import { copyText } from './dom.js';
import { toast } from './toast.js';
import { t } from '../i18n/index.js';
import { inList, insertSql, updateSql, whereSql } from './sqlliteral.js';
import { cellText, isBinary } from './_grid-cells.js';

const tsvField = (s) => (/[\t\n\r"]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s);

const PLAIN_NUMBER = /^[+-]?(\d+\.?\d*|\.\d+)(e[+-]?\d+)?$/i;
/** Spreadsheets run cells that start with = + - @ as formulas: same rule as CsvExporter::neutraliseFormula(). */
const withoutFormula = (s) => (/^[=+\-@\t\r\n]/.test(s) && !PLAIN_NUMBER.test(s) ? `'${s}` : s);

const csvField = (v) => {
  const s = v === null || v === undefined || isBinary(v) ? '' : withoutFormula(cellText(v));
  return /[",\n\r]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
};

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
  /** Serialize data rows (by index) as 'tsv' | 'tsvFile' (like CSV without formulas) | 'csv' (RFC 4180) | 'json' | 'sql' (INSERT) | 'update' | 'where'. */
  function serialize(indexes, format) {
    const cols = model.columns.map((c) => c.name);
    const data = indexes.map((i) => model.rows[i]);
    if (format === 'json') {
      return JSON.stringify(data.map((r) => Object.fromEntries(cols.map((c, i) => [c, isBinary(r[i]) ? null : r[i]]))), null, 2);
    }
    const toSql = { sql: insertSql, update: updateSql, where: whereSql }[format];
    if (toSql) {
      const columns = model.columns.map((c, i) => ({ name: c.name, primary: c.primary, generated: c.generated, readOnly: c.read_only, numeric: model.numeric[i] }));
      return toSql({ table: o.table || 'table', columns, rows: data, dialect: o.dialect });
    }
    if (format === 'csv') return [cols, ...data].map((r) => r.map(csvField).join(',')).join('\r\n');
    const text = format === 'tsvFile' ? (v) => withoutFormula(cellText(v)) : cellText;
    const tsvLine = (r) => r.map((v) => (v === undefined ? '' : tsvField(text(v)))).join('\t'); // undefined: DEFAULT of a staged row
    return [cols, ...data].map(tsvLine).join('\n');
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
