/**
 * SQL literal formatting for the grid's copy actions (pure, no DOM): dialect-aware string
 * literals, "IN (…)" lists and multi-row INSERT statements built from loaded grid values.
 *
 * Dialects: 'mysql' (MySQL/MariaDB: backslash escapes, `ident`), 'pgsql', 'sqlite',
 * 'sqlsrv' (N'…' for non-ASCII text so it survives varchar code pages; "ident" like the rest of
 * the UI, which relies on QUOTED_IDENTIFIER ON). Binary cells are not loaded by the grid, so they
 * become NULL in INSERTs and are left out of IN lists.
 * @module ui/sqlliteral
 */

const PLAIN_NUMBER = /^[-+]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][-+]?\d+)?$/;
const SQLSRV_MAX_ROWS = 1000; // T-SQL: at most 1000 rows per VALUES list

/**
 * Dialect id from a driver id, falling back to the identifier quote character.
 * @param {string|null|undefined} driver  'mysql' | 'pgsql' | 'sqlite' | 'sqlsrv'
 * @param {string} [quote]
 * @returns {'mysql'|'pgsql'|'sqlite'|'sqlsrv'}
 */
export function dialectOf(driver, quote) {
  if (driver === 'mysql' || driver === 'pgsql' || driver === 'sqlite' || driver === 'sqlsrv') return driver;
  return quote && quote !== '`' ? 'pgsql' : 'mysql';
}

/** Quote an identifier ("…" or `…` for MySQL), doubling the quote character. */
export function quoteIdent(name, dialect) {
  const q = dialect === 'mysql' ? '`' : '"';
  return q + String(name).split(q).join(q + q) + q;
}

const isBinary = (v) => v !== null && typeof v === 'object' && v.$binary !== undefined;

/**
 * Quoted string literal for a dialect. PostgreSQL: a value with a backslash becomes an E'' string
 * (backslashes doubled), because a plain '…' would end early at "\'" where the pasted SQL runs with
 * standard_conforming_strings = off; E'' reads the same with either setting.
 */
export function stringLiteral(s, dialect) {
  let x = String(s).replace(/'/g, "''");
  if (dialect === 'mysql') x = x.replace(/\\/g, '\\\\').replace(/\0/g, '\\0');
  if (dialect === 'pgsql' && x.includes('\\')) return `E'${x.replace(/\\/g, '\\\\')}'`;
  const n = dialect === 'sqlsrv' && /[^\x00-\x7f]/.test(x) ? 'N' : '';
  return `${n}'${x}'`;
}

/**
 * One value as a SQL literal.
 * @param {any} v  grid value (null, number, boolean, string, JSON object, {$binary})
 * @param {string} dialect
 * @param {{numeric?: boolean}} [o]  numeric column: numeric strings (big integers, decimals) stay unquoted
 * @returns {string}
 */
export function sqlLiteral(v, dialect, o = {}) {
  if (v === null || v === undefined || isBinary(v)) return 'NULL';
  if (typeof v === 'boolean') return dialect === 'pgsql' ? (v ? 'TRUE' : 'FALSE') : (v ? '1' : '0');
  if (typeof v === 'number') return Number.isFinite(v) ? String(v) : stringLiteral(String(v), dialect);
  if (typeof v === 'object') return stringLiteral(JSON.stringify(v), dialect);
  const s = String(v);
  if (o.numeric && PLAIN_NUMBER.test(s.trim())) return s.trim();
  return stringLiteral(s, dialect);
}

/**
 * "IN (…)" list of the values: NULLs (and binary cells) left out, duplicates removed, first
 * occurrence order kept. null when nothing is left.
 * @param {any[]} values
 * @param {string} dialect
 * @param {{numeric?: boolean}} [o]
 * @returns {string|null}
 */
export function inList(values, dialect, o = {}) {
  const seen = new Set();
  const out = [];
  for (const v of values) {
    if (v === null || v === undefined || isBinary(v)) continue;
    const lit = sqlLiteral(v, dialect, o);
    if (seen.has(lit)) continue;
    seen.add(lit);
    out.push(lit);
  }
  return out.length ? `IN (${out.join(', ')})` : null;
}

/**
 * Multi-row INSERT (one statement; SQL Server: one per 1000 rows).
 * @param {object} o
 * @param {string} o.table
 * @param {{name: string, numeric?: boolean}[]} o.columns
 * @param {any[][]} o.rows
 * @param {string} o.dialect
 * @returns {string}
 */
export function insertSql({ table, columns, rows, dialect }) {
  const head = `INSERT INTO ${quoteIdent(table || 'table', dialect)} (${columns.map((c) => quoteIdent(c.name, dialect)).join(', ')}) VALUES\n`;
  const tuple = (r) => `  (${columns.map((c, i) => sqlLiteral(r[i], dialect, { numeric: !!c.numeric })).join(', ')})`;
  const size = dialect === 'sqlsrv' ? SQLSRV_MAX_ROWS : Math.max(1, rows.length);
  const parts = [];
  for (let i = 0; i < rows.length || (i === 0 && !rows.length); i += size) {
    parts.push(`${head}${rows.slice(i, i + size).map(tuple).join(',\n')};`);
  }
  return parts.join('\n');
}
