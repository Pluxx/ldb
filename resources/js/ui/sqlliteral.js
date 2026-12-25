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

export const PLAIN_NUMBER = /^[-+]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][-+]?\d+)?$/;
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

/** SELECT of the first 100 rows of a table. */
export function firstRowsSql(table, dialect, where = '') {
  const top = dialect === 'sqlsrv';
  return `SELECT ${top ? 'TOP 100 ' : ''}*\nFROM ${quoteIdent(table, dialect)}${where ? `\nWHERE ${where}` : ''}${top ? '' : '\nLIMIT 100'};`;
}

const isBinary = (v) => v !== null && typeof v === 'object' && v.$binary !== undefined;

/**
 * Quoted string literal for a dialect. PostgreSQL: a value with a backslash becomes an E'' string
 * (backslashes doubled), because a plain '…' would end early at "\'" where the pasted SQL runs with
 * standard_conforming_strings = off; E'' reads the same with either setting.
 */
function stringLiteral(s, dialect) {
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
 * Multi-row INSERT (SQL Server: one per 1000 rows). Left out: columns only the server fills, and those a staged
 * row leaves to the DEFAULT (undefined), so rows with other columns get a statement of their own.
 * SQL Server and PostgreSQL have to be told that the values of an identity column are meant.
 * @param {object} o
 * @param {string} o.table
 * @param {{name: string, numeric?: boolean, generated?: boolean, readOnly?: boolean}[]} o.columns
 *   generated: also auto-increment; readOnly: cannot be written at all
 * @param {any[][]} o.rows
 * @param {string} o.dialect
 * @returns {string}
 */
export function insertSql({ table, columns, rows, dialect }) {
  const groups = new Map();
  for (const row of rows) {
    const used = columns.filter((c, i) => row[i] !== undefined && !c.readOnly);
    const key = used.map((c) => c.name).join('\0');
    if (!groups.has(key)) groups.set(key, { used, rows: [] });
    groups.get(key).rows.push(used.map((c) => row[columns.indexOf(c)]));
  }
  return [...groups.values()].map((g) => insertRows({ table, columns: g.used, rows: g.rows, dialect })).join('\n');
}

/** INSERT of rows that have a value for every column; without columns only defaults. */
function insertRows({ table, columns, rows, dialect }) {
  const into = quoteIdent(table || 'table', dialect);
  if (!columns.length) return rows.map(() => `INSERT INTO ${into} ${dialect === 'mysql' ? '() VALUES ()' : 'DEFAULT VALUES'};`).join('\n');
  const hasIdentity = columns.some((c) => c.generated);
  const overriding = hasIdentity && dialect === 'pgsql' ? 'OVERRIDING SYSTEM VALUE ' : '';
  const head = `INSERT INTO ${into} (${columns.map((c) => quoteIdent(c.name, dialect)).join(', ')}) ${overriding}VALUES\n`;
  const tuple = (r) => `  (${columns.map((c, i) => sqlLiteral(r[i], dialect, { numeric: !!c.numeric })).join(', ')})`;
  const size = dialect === 'sqlsrv' ? SQLSRV_MAX_ROWS : rows.length;
  const parts = [];
  for (let i = 0; i < rows.length; i += size) {
    parts.push(`${head}${rows.slice(i, i + size).map(tuple).join(',\n')};`);
  }
  if (hasIdentity && dialect === 'sqlsrv') return `SET IDENTITY_INSERT ${into} ON;\n${parts.join('\n')}\nSET IDENTITY_INSERT ${into} OFF;`;
  return parts.join('\n');
}

/** `a = 1 AND b = 'x'` for the key columns of a row; null when a key value is missing (new row, binary). */
function keyCondition(columns, row, dialect) {
  const parts = columns.flatMap((c, i) => (c.primary ? [[c, row[i]]] : []));
  if (!parts.length || parts.some(([, v]) => v === null || v === undefined || isBinary(v))) return null;
  return parts.map(([c, v]) => `${quoteIdent(c.name, dialect)} = ${sqlLiteral(v, dialect, { numeric: !!c.numeric })}`).join(' AND ');
}

/**
 * One UPDATE per row, found by its primary key. Left out: generated columns, and binary cells (not loaded).
 * @param {object} o
 * @param {string} o.table
 * @param {{name: string, numeric?: boolean, primary?: boolean, generated?: boolean}[]} o.columns
 * @param {any[][]} o.rows
 * @param {string} o.dialect
 * @returns {string}  '' when no row can be addressed
 */
export function updateSql({ table, columns, rows, dialect }) {
  return rows.map((row) => {
    const where = keyCondition(columns, row, dialect);
    const set = columns.flatMap((c, i) => (c.primary || c.generated || row[i] === undefined || isBinary(row[i]) ? []
      : [`${quoteIdent(c.name, dialect)} = ${sqlLiteral(row[i], dialect, { numeric: !!c.numeric })}`]));
    return where && set.length ? `UPDATE ${quoteIdent(table || 'table', dialect)} SET ${set.join(', ')} WHERE ${where};` : '';
  }).filter(Boolean).join('\n');
}

/** WHERE clause that finds the rows by their primary key (parameters and '' as in updateSql). */
export function whereSql({ columns, rows, dialect }) {
  const keys = columns.map((c, i) => ({ ...c, i })).filter((c) => c.primary);
  const found = rows.map((row) => keyCondition(columns, row, dialect));
  const known = rows.filter((_, i) => found[i]);
  if (!known.length) return '';
  if (keys.length === 1 && known.length > 1) {
    return `WHERE ${quoteIdent(keys[0].name, dialect)} ${inList(known.map((r) => r[keys[0].i]), dialect, { numeric: !!keys[0].numeric })}`;
  }
  const conditions = found.filter(Boolean);
  return `WHERE ${conditions.length === 1 ? conditions[0] : conditions.map((c) => `(${c})`).join('\n   OR ')}`;
}
