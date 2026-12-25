/**
 * T-SQL variables live until the end of their batch, so statements sharing one belong together
 * (port of src/Sql/TsqlVariables.php).
 * @module sql/tsql
 */

/** A literal, quoted name or line comment, or (group 1) a word or variable. */
const TOKEN = /'(?:[^']|'')*'|"(?:[^"]|"")*"|\[(?:[^\]]|\]\])*\]|--[^\n]*|([@\w#$\u0080-\uffff]+)/y;

/** These must be the first statement of a batch, so nothing can be put in front of them. */
const BATCH_START = /^(?:CREATE|ALTER)(?: OR ALTER)? (?:PROC|PROCEDURE|FUNCTION|TRIGGER|VIEW|SCHEMA|DEFAULT|RULE)$/;

/**
 * Position after the block comment that starts at `i`.
 * @param {string} sql
 * @param {number} i
 * @param {boolean} nested  comments nest (PostgreSQL, SQL Server)
 */
export function skipBlockComment(sql, i, nested) {
  let depth = 1;
  i += 2;
  while (i < sql.length && depth > 0) {
    if (sql[i] === '*' && sql[i + 1] === '/') { depth--; i += 2; }
    else if (nested && sql[i] === '/' && sql[i + 1] === '*') { depth++; i += 2; }
    else i++;
  }
  return i;
}

/** Upper-cased words and variables outside literals, quoted names and comments. */
function wordsOf(sql) {
  const words = [];
  let i = 0;
  while (i < sql.length) {
    if (sql[i] === '/' && sql[i + 1] === '*') { i = skipBlockComment(sql, i, true); continue; }
    TOKEN.lastIndex = i;
    const m = TOKEN.exec(sql);
    if (m?.[1]) words.push(m[1].toUpperCase());
    i += m ? m[0].length : 1;
  }
  return words;
}

function startsBatch(words) {
  return BATCH_START.test(words.slice(0, words[1] === 'OR' && words[2] === 'ALTER' ? 4 : 2).join(' '));
}

/**
 * Groups of statements to send as one batch: from a declaration to the last use of its variables,
 * including an ELSE that a ";" separates from its IF.
 * @param {string[]} statements
 * @returns {[number, number][]}  first and last index of every group, in order and without gaps
 */
export function batchGroups(statements) {
  const groups = [];
  let declared = new Map(); // variable → index of the statement declaring it
  statements.forEach((sql, i) => {
    let words = wordsOf(sql);
    if (startsBatch(words)) { declared = new Map(); words = []; }
    const variables = words.filter((w) => /^@[^@]/.test(w));
    let first = Math.min(i, ...variables.map((v) => declared.get(v) ?? i));
    if (i > 0 && words[0] === 'ELSE') first = Math.min(first, i - 1);
    while (groups.length && groups[groups.length - 1][1] >= first) first = Math.min(first, groups.pop()[0]);
    groups.push([first, i]);
    if (words.includes('DECLARE')) variables.forEach((v) => { if (!declared.has(v)) declared.set(v, i); });
  });
  return groups;
}
