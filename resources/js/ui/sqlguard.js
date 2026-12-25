/**
 * Risky-SQL guard: client-side analysis of a script before it runs (UPDATE/DELETE without a
 * top-level WHERE, DROP, TRUNCATE, ALTER TABLE … DROP) plus the confirmation dialog.
 * `analyzeRisk` is pure (no DOM, no i18n) so it can be tested with plain Node.
 * @module ui/sqlguard
 */
import { splitStatements } from '../sql/split.js';
import { skipBlockComment } from '../sql/tsql.js';

const WORD_RE = /[\p{L}\p{N}_$\u0080-￿]/u;
const isWord = (c) => c !== undefined && WORD_RE.test(c);

/**
 * @typedef {{type: 'word'|'quoted'|'string'|'punct', text: string, up: string, depth: number, start: number, end: number}} Tok
 */

/**
 * Tiny SQL tokenizer: words, quoted identifiers (` " []), strings, punctuation.
 * Comments are dropped, except for what MySQL runs in them (/*! … *\/). `depth` is the parenthesis nesting level at the token.
 * @param {string} sql
 * @param {string} [dialect='mysql']  'mysql' | 'pgsql' | …
 * @returns {Tok[]}
 */
function tokenizeSql(sql, dialect = 'mysql') {
  const mysql = dialect === 'mysql' || dialect === 'mariadb';
  const nested = dialect === 'pgsql' || dialect === 'sqlsrv';
  const executable = /\/\*M?!\d*/y;
  const out = [];
  const n = sql.length;
  let i = 0;
  let depth = 0;
  let inExecutable = false;
  const push = (type, text, start, end, d = depth) => out.push({ type, text, up: type === 'word' ? text.toUpperCase() : text, depth: d, start, end });
  while (i < n) {
    const c = sql[i];
    const c2 = sql[i + 1];
    if (/\s/.test(c)) { i++; continue; }
    if (mysql && c === '/' && c2 === '*') {
      executable.lastIndex = i;
      const m = executable.exec(sql);
      if (m) { inExecutable = true; i += m[0].length; continue; }
    }
    if (inExecutable && c === '*' && c2 === '/') { inExecutable = false; i += 2; continue; }
    if ((c === '-' && c2 === '-' && (!mysql || i + 2 >= n || /\s/.test(sql[i + 2]))) || (c === '#' && mysql)) {
      const j = sql.indexOf('\n', i);
      i = j < 0 ? n : j + 1;
    } else if (c === '/' && c2 === '*') {
      i = skipBlockComment(sql, i, nested);
    } else if (c === "'" || c === '"' || c === '`' || (c === '[' && dialect !== 'pgsql')) {
      const close = c === '[' ? ']' : c;
      const backslash = (c === "'" || c === '"') && (mysql || /[eE]/.test(sql[i - 1] || '') && c === "'");
      const start = i++;
      let name = '';
      while (i < n) {
        if (backslash && sql[i] === '\\') { name += sql[i + 1] ?? ''; i += 2; continue; }
        if (sql[i] === close) {
          if (sql[i + 1] === close) { name += close; i += 2; continue; }
          break;
        }
        name += sql[i++];
      }
      i++;
      // in MySQL "…" is a string; elsewhere it is an identifier
      push(c === "'" || (c === '"' && mysql) ? 'string' : 'quoted', name, start, Math.min(i, n));
    } else if (c === '$' && !isWord(sql[i - 1])) {
      const m = /^\$([\p{L}_][\p{L}\p{N}_]*)?\$/u.exec(sql.slice(i, i + 80));
      if (m) {
        const j = sql.indexOf(m[0], i + m[0].length);
        const end = j < 0 ? n : j + m[0].length;
        push('string', '', i, end);
        i = end;
      } else { push('punct', c, i, ++i); }
    } else if (isWord(c)) {
      const start = i;
      while (i < n && isWord(sql[i])) i++;
      push('word', sql.slice(start, i), start, i);
    } else if (c === '(') {
      push('punct', c, i, i + 1);
      depth++;
      i++;
    } else if (c === ')') {
      depth = Math.max(0, depth - 1);
      push('punct', c, i, i + 1);
      i++;
    } else {
      push('punct', c, i, i + 1);
      i++;
    }
  }
  return out;
}

const name = (tk) => (tk && (tk.type === 'word' || tk.type === 'quoted') ? tk.text : undefined);
const isKw = (tk, kw) => tk?.type === 'word' && tk.up === kw;

/**
 * @typedef {object} Risk
 * @property {string} statement  trimmed statement text
 * @property {string} reason     i18n key (`sqlGuard.reason.<kind>`)
 * @property {'delete-no-where'|'update-no-where'|'drop'|'truncate'|'alter-drop'} kind
 * @property {string} [target]   table name, or database name for DROP DATABASE/SCHEMA
 * @property {boolean} [database] true for DROP DATABASE/SCHEMA
 */

const VERBS = ['DELETE', 'UPDATE', 'TRUNCATE', 'DROP', 'ALTER'];
const isOneOf = (tk, list) => tk?.type === 'word' && list.includes(tk.up);

/** T-SQL needs no ";" between statements: these words start one, unless they belong to the word before. */
const TSQL_START = [...VERBS, 'SELECT', 'INSERT', 'MERGE', 'CREATE', 'EXEC', 'EXECUTE', 'DECLARE', 'IF', 'ELSE', 'WHILE', 'BEGIN', 'END',
  'PRINT', 'RETURN', 'GRANT', 'REVOKE', 'DENY', 'COMMIT', 'ROLLBACK', 'USE', 'OPEN', 'FETCH', 'CLOSE', 'RAISERROR'];
/** Reserved, so ALTER TABLE t DROP … means a column or constraint of another name; before these a DROP is a statement of its own. */
const TSQL_OBJECTS = ['TABLE', 'DATABASE', 'SCHEMA', 'VIEW', 'PROC', 'PROCEDURE', 'FUNCTION', 'TRIGGER', 'USER'];
const TSQL_NO_START_AFTER = ['ON', 'THEN', 'FOR', 'AFTER', 'OF', 'GRANT', 'REVOKE', 'DENY'];

/** The statements of T-SQL without ";" in between. A routine definition is one: its body does not run now. */
function tsqlStatements(toks) {
  if (isOneOf(toks[0], ['CREATE', 'ALTER']) && toks.slice(1, 4).some((tk) => isOneOf(tk, ['PROC', 'PROCEDURE', 'FUNCTION', 'TRIGGER']))) return [toks];
  const starts = [0];
  let cases = 0;
  toks.forEach((tk, k) => {
    if (tk.depth || !k) return;
    if (isKw(tk, 'CASE')) cases++;
    if (cases) { if (isKw(tk, 'END')) cases--; return; }
    const prev = toks[k - 1];
    const isIfExists = isKw(tk, 'IF') && isKw(toks[k + 1], 'EXISTS') && toks[k + 2]?.text !== '('; // DROP … IF EXISTS
    const isAlterDrop = isKw(tk, 'DROP') && isKw(toks[starts[starts.length - 1]], 'ALTER') && !isKw(prev, 'ALTER') && !isOneOf(toks[k + 1], TSQL_OBJECTS);
    if (isOneOf(tk, TSQL_START) && !isOneOf(prev, TSQL_NO_START_AFTER) && prev.text !== ',' && prev.text !== '.' && !isAlterDrop && !isIfExists) starts.push(k);
  });
  return starts.map((from, k) => toks.slice(from, starts[k + 1]));
}

/** Index after EXPLAIN ANALYZE (MariaDB: ANALYZE) with its options, which runs the statement behind it; 0 for anything else. */
function afterAnalyze(toks, mysql) {
  const isExplain = isOneOf(toks[0], ['EXPLAIN', 'DESCRIBE', 'DESC']);
  const isAnalyze = isExplain ? toks.some((tk) => isOneOf(tk, ['ANALYZE', 'ANALYSE'])) : mysql && isKw(toks[0], 'ANALYZE') && !toks.slice(1, 3).some((tk) => isKw(tk, 'TABLE'));
  return isAnalyze ? Math.max(0, toks.findIndex((tk) => tk.depth === 0 && isOneOf(tk, ['WITH', 'SELECT', 'TABLE', 'VALUES', 'INSERT', 'REPLACE', 'MERGE', 'CREATE', 'DELETE', 'UPDATE']))) : 0;
}

/**
 * The parts of a statement to check, each starting with its verb: the statement itself, on PostgreSQL also what a WITH changes.
 * @returns {Tok[][]}
 */
function changes(toks, dialect) {
  const rest = toks.slice(afterAnalyze(toks, dialect === 'mysql' || dialect === 'mariadb'));
  if (!isKw(rest[0], 'WITH')) return [rest];
  const parts = [];
  if (dialect === 'pgsql') {
    rest.forEach((tk, k) => {
      if (!tk.depth || rest[k - 1].text !== '(' || !isOneOf(tk, ['DELETE', 'UPDATE'])) return;
      const end = rest.findIndex((x, j) => j > k && x.depth < tk.depth);
      parts.push(rest.slice(k, end < 0 ? undefined : end));
    });
  }
  // CTEs live in parentheses: the main verb is the first depth-0 DML keyword after them
  const main = rest.findIndex((tk, k) => k > 0 && tk.depth === 0 && isOneOf(tk, ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'MERGE']));
  return main < 0 ? parts : [...parts, rest.slice(main)];
}

/**
 * What is risky about a statement.
 * @param {Tok[]} toks  starting with the verb
 * @returns {{kind: Risk['kind'], target?: string, database?: boolean}|null}
 */
function riskOf([verb, ...rest]) {
  if (!isOneOf(verb, VERBS)) return null;
  const isTop = (tk) => tk.depth === verb.depth;
  const hasWhere = rest.some((tk) => isTop(tk) && isKw(tk, 'WHERE'));
  let k = 0;
  switch (verb.up) {
    case 'DELETE': {
      if (hasWhere) return null;
      // DELETE FROM t … | DELETE t1 FROM t1 JOIN … | PG: DELETE FROM ONLY t
      k = rest.findIndex((tk) => isTop(tk) && isKw(tk, 'FROM')) + 1;
      if (isKw(rest[k], 'ONLY')) k++;
      return { kind: 'delete-no-where', target: name(rest[k]) };
    }
    case 'UPDATE':
      if (hasWhere || isKw(rest[0], 'STATISTICS')) return null;
      while (isOneOf(rest[k], ['LOW_PRIORITY', 'IGNORE', 'ONLY'])) k++;
      return { kind: 'update-no-where', target: name(rest[k]) };
    case 'TRUNCATE':
      return { kind: 'truncate', target: name(rest[isKw(rest[0], 'TABLE') ? 1 : 0]) };
    case 'DROP': {
      k = isKw(rest[1], 'IF') ? 3 : 1; // IF EXISTS
      const database = isOneOf(rest[0], ['DATABASE', 'SCHEMA']);
      return { kind: 'drop', target: name(rest[k]), ...(database ? { database } : {}) };
    }
    default: // ALTER
      if (!isKw(rest[0], 'TABLE') || !rest.some((tk) => isTop(tk) && isKw(tk, 'DROP'))) return null;
      k = isKw(rest[1], 'IF') ? 3 : 1;
      if (isKw(rest[k], 'ONLY')) k++;
      return { kind: 'alter-drop', target: name(rest[k]) };
  }
}

/**
 * Find risky statements in a script.
 * @param {string} sql
 * @param {string} [dialect='mysql']
 * @returns {Risk[]}
 */
export function analyzeRisk(sql, dialect = 'mysql') {
  return splitStatements(sql || '', { dialect, batches: false }).flatMap(({ text }) => {
    const toks = tokenizeSql(text, dialect);
    if (!toks.length) return [];
    const statements = dialect === 'sqlsrv' ? tsqlStatements(toks) : [toks];
    return statements.flatMap((statement) => changes(statement, dialect).map(riskOf).filter(Boolean).map((risk) => ({
      statement: statements.length > 1 ? text.slice(statement[0].start, statement[statement.length - 1].end) : text.trim(),
      reason: `sqlGuard.reason.${risk.kind}`,
      ...risk,
    })));
  });
}

/**
 * Risks that still need a confirmation in the editor's transaction mode. A dry run always
 * rolls back, so nothing persists: no dialog. (MySQL/MariaDB DDL would commit implicitly, but
 * the server refuses it in dry-run mode before anything runs.)
 * @param {Risk[]} risks
 * @param {'none'|'atomic'|'dryrun'} [tx='none']
 * @returns {Risk[]}
 */
export function risksForTx(risks, tx = 'none') {
  return tx === 'dryrun' ? [] : risks;
}

const MAX_SHOWN = 200;

/**
 * Show one danger confirmation listing every risky statement.
 * DOM/i18n modules are imported lazily so `analyzeRisk` stays loadable in plain Node.
 * @param {Risk[]} risks
 * @param {string} [dialect]
 * @returns {Promise<boolean>}  true → run anyway
 */
export async function confirmRisks(risks, dialect) {
  const [{ confirmDialog }, { h }, { t, plural }, { highlightSql }] = await Promise.all([
    import('./modal.js'), import('./dom.js'), import('../i18n/index.js'), import('../sql/highlight.js'),
  ]);
  const items = risks.map((r) => {
    const sql = r.statement.length > MAX_SHOWN ? `${r.statement.slice(0, MAX_SHOWN)}…` : r.statement;
    return h('li', { class: 'rounded-lg border border-border bg-surface-2 p-2.5' },
      h('div', { class: 'mb-1 text-xs font-medium text-danger', dir: 'auto' }, t(r.reason, { target: r.target || '' })),
      h('pre', { class: 'whitespace-pre-wrap break-all font-mono text-xs', dir: 'ltr' }, highlightSql(sql, dialect)));
  });
  const message = h('div', {},
    h('p', { class: 'mb-3 text-[13.5px] leading-relaxed' }, plural('sqlGuard.intro', risks.length)),
    h('ul', { class: 'max-h-72 space-y-2 overflow-auto' }, items));
  const dbs = risks.filter((r) => r.database && r.target);
  return confirmDialog({
    title: t('sqlGuard.title'),
    message,
    confirmLabel: t('sqlGuard.runAnyway'),
    danger: true,
    requireText: dbs.length ? dbs[0].target : undefined,
  });
}
