/**
 * Variables in SQL (`:customer_id`): find them and replace them with literals. Pure, no DOM.
 * Strings, quoted identifiers and comments are skipped, and so are `::type`, `:=`, labels and
 * array slices.
 * @module sql/params
 */
import { skipBlockComment } from './tsql.js';

const PLAIN = "'[^']*(?:'|$)"; // a doubled quote reads as two strings in a row
const escaped = (q) => `${q}[^${q}\\\\]*(?:\\\\[\\s\\S][^${q}\\\\]*)*(?:${q}|$)`;
const COMMENT = '/\\*[\\s\\S]*?(?:\\*/|$)';
const NESTED = '/\\*'; // PostgreSQL and SQL Server nest comments: replaceParams() finds the end
const E_STRING = "[eE]'[^'\\\\]*(?:(?:\\\\[\\s\\S]|'')[^'\\\\]*)*(?:'|$)";
const IDENT = '"[^"]*(?:"|$)';

/** What to skip per dialect. */
const SKIP = {
  mysql: [escaped("'"), escaped('"'), '`[^`]*(?:`|$)', '--(?=\\s|$)[^\\n]*', '#[^\\n]*', COMMENT],
  pgsql: [E_STRING, PLAIN, IDENT, '(?<tag>\\$(?:[A-Za-z_]\\w*)?\\$)[\\s\\S]*?(?:\\k<tag>|$)', '--[^\\n]*', NESTED],
  sqlite: [PLAIN, IDENT, '`[^`]*(?:`|$)', '\\[[^\\]]*(?:\\]|$)', '--[^\\n]*', COMMENT],
  sqlsrv: [PLAIN, IDENT, '\\[[^\\]]*(?:\\]|$)', '--[^\\n]*', NESTED],
};
/** What precedes a ":name" that is no variable: a value (label, slice end), "::" or the "[" of a slice (not of ARRAY[…]). */
const isOtherColon = (before) => /[\w$:\])\u0080-\uffff]$/.test(before)
  || (/[\w"\])\u0080-\uffff]\s*\[$/.test(before) && !/\bARRAY\s*\[$/i.test(before));
/** Places where only a number is allowed. */
const NUMBER_ONLY = /\b(?:(?:LIMIT|OFFSET|TOP|FIRST|NEXT)\s*\(?|LIMIT\s+:?\w+\s*,)\s*$/i;

const isNumberOnly = (sql, offset) => NUMBER_ONLY.test(sql.slice(Math.max(0, offset - 80), offset));

/** Call `fn(name, offset)` for every variable and put in what it returns. */
function replaceParams(sql, dialect, fn) {
  const re = new RegExp(`${(SKIP[dialect] || SKIP.mysql).join('|')}|:(?<param>[A-Za-z_]\\w*)`, 'g');
  let out = '';
  let done = 0;
  for (let m = re.exec(sql); m; m = re.exec(sql)) {
    const { param } = m.groups;
    if (m[0] === '/*') re.lastIndex = skipBlockComment(sql, m.index, true);
    if (param === undefined || isOtherColon(sql.slice(Math.max(0, m.index - 80), m.index))) continue;
    out += sql.slice(done, m.index) + fn(param, m.index);
    done = re.lastIndex;
  }
  return out + sql.slice(done);
}

/**
 * @param {string} sql
 * @param {string} dialect  'mysql' | 'pgsql' | 'sqlite' | 'sqlsrv'
 * @returns {{name: string, numeric: boolean}[]}  in order of appearance; numeric: used where only a number is allowed
 */
export function findParams(sql, dialect) {
  const found = new Map();
  replaceParams(sql, dialect, (name, offset) => {
    found.set(name, isNumberOnly(sql, offset) || !!found.get(name));
    return '';
  });
  return [...found].map(([name, numeric]) => ({ name, numeric }));
}

/**
 * @param {string} sql
 * @param {string} dialect
 * @param {Map<string, string>} literals  SQL literal per variable
 */
export function fillParams(sql, dialect, literals) {
  return replaceParams(sql, dialect, (name, offset) => {
    const literal = literals.get(name);
    return literal[0] === '-' && !isNumberOnly(sql, offset) ? `(${literal})` : literal; // "a-:b" with -5 must not become the comment "a--5"
  });
}
