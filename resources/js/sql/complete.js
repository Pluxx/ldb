/**
 * Suggestion engine of the SQL editor (pure, DOM-free; the popup lives in ui/sqleditor.js).
 *
 * Looks only at the statement under the caret and at the position in it: tables after FROM / JOIN /
 * INTO / UPDATE, columns of the tables in use (`alias.`, `table.`, `schema.table.`), aliases and CTE
 * names, join conditions from the foreign keys after ON, keywords first where a value has just ended. Nothing is offered in strings and comments.
 * @module sql/complete
 */
import { tokenize, hasEscapes, KEYWORDS } from './highlight.js';
import { splitStatements } from './split.js';

const WORD = /[\w$\u0080-\uffff]/;
const MAX = 60;

const up = (tok) => (tok && (tok.type === 'kw' || tok.type === 'word' || tok.type === 'fn' || tok.type === 'bool') ? tok.text.toUpperCase() : '');
const words = (s) => new Set(s.split(' '));

/** Most used keywords first; they win ties against the alphabetical rest. */
const COMMON = ('SELECT FROM WHERE AND OR JOIN LEFT INNER ON AS IN IS NOT NULL ORDER GROUP BY LIMIT INSERT INTO UPDATE SET DELETE VALUES '
  + 'DISTINCT HAVING LIKE BETWEEN EXISTS CASE WHEN THEN ELSE END ASC DESC UNION ALL OFFSET WITH CREATE ALTER DROP TABLE SHOW EXPLAIN').split(' ');
const commonRank = new Map(COMMON.map((k, i) => [k, i]));

/** Second words worth offering even when the server's keyword list only has the phrase. */
const NEXT = {
  ORDER: 'BY', GROUP: 'BY', PARTITION: 'BY', INSERT: 'INTO', DELETE: 'FROM', IS: 'NULL NOT', NOT: 'NULL IN LIKE BETWEEN EXISTS',
  LEFT: 'JOIN OUTER', RIGHT: 'JOIN OUTER', FULL: 'JOIN OUTER', INNER: 'JOIN', CROSS: 'JOIN', OUTER: 'JOIN', UNION: 'ALL SELECT',
};

const REF_KW = words('FROM JOIN STRAIGHT_JOIN UPDATE INTO TABLE');
const REF_SKIP = words('ONLY IGNORE LATERAL IF NOT EXISTS LOW_PRIORITY');
const TABLE_AFTER = words('FROM JOIN STRAIGHT_JOIN INTO TABLE TRUNCATE DESCRIBE REFERENCES');
const CLAUSES = words('SELECT FROM JOIN WHERE ON USING SET BY HAVING VALUES LIMIT INTO UPDATE RETURNING WHEN THEN ELSE');
/** Must be quoted when used as a table or column name (kept short on purpose). */
const RESERVED = words('ADD ALL ALTER AND AS ASC BETWEEN BY CASE CHECK COLUMN CONSTRAINT CREATE CROSS DEFAULT DELETE DESC DISTINCT DROP ELSE '
  + 'EXISTS FOR FOREIGN FROM GRANT GROUP HAVING IN INDEX INNER INSERT INTO IS JOIN KEY KEYS LEFT LIKE LIMIT NOT NULL ON OR ORDER PRIMARY '
  + 'REFERENCES RIGHT SELECT SET TABLE THEN TO TRIGGER UNION UNIQUE UPDATE USER USING VALUES WHEN WHERE WITH');

/** Is a quoted token (string, quoted identifier) terminated? */
function closed(text, escapes) {
  const q = text[0] === '[' ? ']' : text[0];
  let body = text.slice(1);
  if (escapes) body = body.replace(/\\[\s\S]/g, '');
  return body.split(q + q).join('').endsWith(q);
}

/** Table names by lower-cased name, cached per completions object. */
const lookups = new WeakMap();
function lookup(tables) {
  let m = lookups.get(tables);
  if (!m) {
    m = new Map();
    for (const name of Object.keys(tables)) if (!m.has(name.toLowerCase())) m.set(name.toLowerCase(), name);
    lookups.set(tables, m);
  }
  return m;
}

/** Quote an identifier only when it needs it. */
function quoteIdent(name, o) {
  const plain = /^[A-Za-z_\u0080-\uffff][\w$\u0080-\uffff]*$/.test(name) && !RESERVED.has(name.toUpperCase())
    && !(o.dialect === 'pgsql' && /[A-Z]/.test(name)); // PostgreSQL folds unquoted names to lower case
  if (plain) return name;
  const q = o.quote || '`';
  const end = q === '[' ? ']' : q;
  return q + name.split(end).join(end + end) + end;
}

/**
 * @typedef {object} Suggestion
 * @property {string} text    label
 * @property {'table'|'column'|'keyword'|'function'|'join'} kind
 * @property {string} [detail]
 * @property {string} insert  text to insert
 * @property {number} [back]  move the caret back by this many characters afterwards
 */

const solid = (tokens) => tokens.filter((x) => x.type !== 'ws' && x.type !== 'cmt');

/**
 * The token being typed at the caret, and the tokens before it.
 * @param {string} sql
 * @param {number} from  start of the statement
 * @param {number} pos   caret
 * @param {string} dialect
 * @param {{doubleQuotes: boolean, force?: boolean}} o  doubleQuotes: "x" is an identifier, not a string
 * @returns {{before: object[], prefix: string, start: number, end: number, quoted: boolean}|null}
 *   start / end: range to replace; null: nothing can be completed here (string, comment, number …)
 */
function typedToken(sql, from, pos, dialect, o) {
  const typed = sql.slice(from, pos);
  const before = tokenize(typed, dialect);
  const last = before[before.length - 1];
  let start = pos;
  let end = pos;
  let prefix = '';
  let quoted = false;
  if (last?.type === 'cmt' && !(last.text.startsWith('/*') && last.text.length > 3 && last.text.endsWith('*/'))) return null;
  if ((last?.type === 'str' || last?.type === 'ident') && !closed(last.text, hasEscapes(typed, typed.length - last.text.length, dialect))) {
    if (last.text[0] === "'" || (last.text[0] === '"' && !o.doubleQuotes)) return null; // inside a string
    quoted = true;
    prefix = last.text.slice(1);
    start = pos - last.text.length;
    if (sql[pos] === last.text[0]) end = pos + 1; // auto-inserted closing quote
    before.pop();
  } else if (last && (last.type === 'num' || last.type === 'var')) {
    return null;
  } else if (last && up(last)) {
    prefix = last.text;
    start = pos - prefix.length;
    before.pop();
    if (before[before.length - 1]?.type === 'num') return null;
    if (before[before.length - 1]?.text === '[' && (dialect === 'sqlsrv' || dialect === 'sqlite')) {
      quoted = true;
      start--;
      before.pop();
      if (sql[pos] === ']') end = pos + 1;
    }
  }
  if (!quoted && WORD.test(sql[pos] || '')) { // caret inside a word: only on demand, replaces the whole word
    if (!o.force) return null;
    while (end < sql.length && WORD.test(sql[end])) end++;
  }
  return { before: solid(before), prefix, start, end, quoted };
}

/**
 * Tables a statement uses, with their aliases.
 * @param {object[]} tokens
 * @param {Map<string, string>} names  known tables (see lookup)
 * @param {(tok: object) => string|null} nameOf
 * @returns {{name: string, table: string|null, alias: string|null, aliasSql: string|null, tail: object|null}[]}
 *   table: the known table; aliasSql: the alias as written (PostgreSQL folds unquoted ones to lower case); tail: last token of a reference without an alias
 */
function tableRefs(tokens, names, nameOf) {
  const refs = [];
  tokens.forEach((tok, i) => {
    const kw = up(tok);
    if (!REF_KW.has(kw)) return;
    let j = i + 1;
    for (;;) {
      while (REF_SKIP.has(up(tokens[j]))) j++;
      let name = nameOf(tokens[j]);
      if (name === null) return;
      while (tokens[j + 1]?.text === '.' && nameOf(tokens[j + 2]) !== null) { j += 2; name = nameOf(tokens[j]); }
      const ref = { name, table: names.get(name.toLowerCase()) || null, alias: null, aliasSql: null, tail: tokens[j] };
      const k = up(tokens[j + 1]) === 'AS' ? j + 2 : j + 1;
      if (['word', 'ident', 'str'].includes(tokens[k]?.type) && nameOf(tokens[k])) {
        ref.alias = nameOf(tokens[k]);
        ref.aliasSql = tokens[k].text;
        ref.tail = null;
        j = k;
      }
      refs.push(ref);
      if (tokens[j + 1]?.text !== ',' || (kw !== 'FROM' && kw !== 'UPDATE')) return;
      j += 2;
    }
  });
  return refs;
}

/** Names defined by the WITH clause of a statement (unless a table has that name). */
function cteNames(tokens, names, nameOf) {
  const ctes = new Set();
  if (up(tokens[0]) !== 'WITH') return ctes;
  tokens.forEach((tok, i) => {
    if (up(tok) !== 'AS' || !(tokens[i + 1]?.text === '(' || up(tokens[i + 1]).endsWith('MATERIALIZED') || up(tokens[i + 1]) === 'NOT')) return;
    let p = i - 1;
    if (tokens[p]?.text === ')') { while (p > 0 && tokens[p].text !== '(') p--; p--; } // column list
    const n = nameOf(tokens[p]);
    if (n && !names.has(n.toLowerCase())) ctes.add(n);
  });
  return ctes;
}

/**
 * Clause the caret is in.
 * @returns {{clause: string, inCall: boolean}}  inCall: inside fn( … ) without a SELECT of its own, e.g. EXTRACT(YEAR FROM …)
 */
function clauseAt(head, refs) {
  let clause = '';
  for (let i = head.length - 1, depth = 0; i >= 0; i--) {
    const x = head[i];
    if (x.text === ')') depth++;
    else if (x.text === '(') {
      if (depth) depth--;
      else return { clause, inCall: clause !== 'SELECT' && head[i - 1]?.type === 'fn' && !refs.some((r) => r.tail === head[i - 1]) };
    } else if (!depth) {
      const u = up(x);
      if (u === 'SELECT') return { clause: clause || u, inCall: false };
      if (!clause && CLAUSES.has(u)) clause = u;
    }
  }
  return { clause, inCall: false };
}

/** Is a table name expected after these tokens? */
function expectsTable(head, refs) {
  const { clause, inCall } = clauseAt(head, refs);
  if (inCall) return false;
  const last = head[head.length - 1];
  const prev = up(last);
  const beforePrev = up(head[head.length - 2]);
  return (TABLE_AFTER.has(prev) && beforePrev !== 'DISTINCT')
    || (prev === 'UPDATE' && (head.length === 1 || beforePrev === 'EXPLAIN'))
    || (prev === 'DESC' && head.length === 1)
    || (last?.text === ',' && (clause === 'FROM' || (clause === 'UPDATE' && up(head[0]) === 'UPDATE')));
}

/**
 * Conditions for `… JOIN x ON`, from the foreign keys between x and the tables before it.
 * @param {object[]} head  tokens before the caret, ending with ON
 * @returns {string[]}
 */
function joinConditions(head, relations, names, nameOf, o) {
  const level = []; // the tokens of this SELECT, without subqueries
  for (let i = head.length - 2, depth = 0; i >= 0; i--) {
    const { text } = head[i];
    if (text === '(' && --depth < 0) break;
    if (!depth) level.unshift(head[i]);
    if (text === ')') depth++;
    if (!depth && up(head[i]) === 'SELECT') break;
  }
  const join = level.map(up).lastIndexOf('JOIN');
  if (join < 0) return [];
  const [joined] = tableRefs(level.slice(join), names, nameOf);
  if (!joined?.table) return [];
  const column = (ref, name) => `${ref.aliasSql || quoteIdent(ref.table, o)}.${quoteIdent(name, o)}`;
  const condition = (other, own, theirs) => own.map((name, i) => `${column(joined, name)} = ${column(other, theirs[i])}`).join(' AND ');
  const known = relations.filter((r) => [...r.columns, ...r.ref_columns].every(Boolean));
  return tableRefs(level.slice(0, join), names, nameOf).filter((ref) => ref.table).reverse().flatMap((other) => known.flatMap((r) => {
    const from = names.get(r.table.toLowerCase());
    const to = names.get(r.ref_table.toLowerCase());
    return [
      ...(from === joined.table && to === other.table ? [condition(other, r.columns, r.ref_columns)] : []),
      ...(to === joined.table && from === other.table ? [condition(other, r.ref_columns, r.columns)] : []),
    ];
  }));
}

/** Has a value or name just ended (so an operator or keyword comes next)? */
const endsValue = (tok) => !!tok && (tok.text === ')' || ['num', 'str', 'ident', 'word', 'bool', 'var'].includes(tok.type) || up(tok) === 'END');

/**
 * Collects the candidates that match the typed prefix and ranks them.
 * @param {string} sql
 * @param {{prefix: string, start: number, end: number, quoted: boolean}} typed  see typedToken
 * @param {{dialect: string, quote?: string}} o
 */
function createCandidates(sql, typed, o) {
  const { start, end, quoted } = typed;
  const prefix = typed.prefix.toLowerCase();
  const found = [];
  const seen = new Set();
  let exact = false; // the prefix already is a candidate

  /** Penalty of a match: 0 at the start, more inside a name; -1 = no match. */
  function matchRank(match, kind) {
    if (!prefix || match.startsWith(prefix)) return 0;
    if (kind === 'keyword' || prefix.length < 2) return -1;
    const at = match.indexOf(prefix);
    if (at < 0) return -1;
    return match[at - 1] === '_' ? 100 : 200;
  }

  /** What accepting a candidate types, and how far the caret moves back afterwards. */
  function insertion(text, kind) {
    if (kind === 'table' || kind === 'column') {
      if (!quoted) return { insert: quoteIdent(text, o), back: 0 };
      const open = sql[start];
      const name = quoteIdent(text, { ...o, dialect: 'pgsql', quote: open });
      return { insert: name === text ? open + text + (open === '[' ? ']' : open) : name, back: 0 };
    }
    if (kind === 'function' && sql[end] !== '(') return { insert: `${text}()`, back: 1 };
    return { insert: text, back: 0 };
  }

  return {
    /**
     * @param {string} text
     * @param {Suggestion['kind']} kind
     * @param {number} group  lower groups come first
     * @param {{match?: string, detail?: string, insert?: string, tie?: number}} [extra]
     *   match: compared with the prefix instead of the text; tie: order within the group
     */
    add(text, kind, group, extra = {}) {
      const key = `${kind}:${text}`;
      if (seen.has(key)) return;
      seen.add(key);
      const match = (extra.match || text).toLowerCase();
      if (prefix && match === prefix) { exact = true; return; }
      const rank = matchRank(match, kind);
      if (rank < 0) return;
      const { insert, back } = extra.insert === undefined ? insertion(text, kind) : { insert: extra.insert, back: 0 };
      found.push({ text, kind, detail: extra.detail, insert, back, score: group + rank + (extra.tie || 0) });
    },
    /** Result of suggest(). */
    result(passive) {
      if (!found.length) return null;
      found.sort((a, b) => a.score - b.score); // stable: columns keep the table order
      const items = found.slice(0, MAX).map(({ text, kind, detail, insert, back }) => ({ text, kind, detail, insert, back }));
      return { items, start, end, passive: passive || exact };
    },
  };
}

/** Keywords, those that usually follow `prev` first. */
function addKeywords(candidates, group, prev, keywords) {
  const kw = (text, tie) => candidates.add(text, 'keyword', group, { tie });
  (NEXT[prev] || '').split(' ').forEach((w) => w && kw(w, -1));
  for (const phrase of keywords?.length ? keywords : KEYWORDS) {
    const parts = phrase.split(' ');
    if (parts.length > 1 && parts[0] === prev) kw(parts.slice(1).join(' '), -1); // "ORDER" typed: offer "BY"
    const r = commonRank.get(parts[0]);
    kw(phrase, r === undefined ? 0.9 : r / 100);
  }
}

/** Columns of the tables in use; a name that several tables share is offered per table (`u.id`, `o.id`). */
function addColumns(candidates, group, refs, tables, quoted, o) {
  const used = refs.filter((r) => r.table);
  const count = new Map();
  for (const r of used) for (const col of tables[r.table]) count.set(col, (count.get(col) || 0) + 1);
  for (const r of used) {
    for (const col of tables[r.table]) {
      if (count.get(col) > 1 && !quoted) {
        const by = r.alias || r.table;
        candidates.add(`${by}.${col}`, 'column', group, { match: col, detail: r.table, insert: `${r.aliasSql || quoteIdent(by, o)}.${quoteIdent(col, o)}` });
      } else candidates.add(col, 'column', group, { detail: r.table });
    }
  }
}

/**
 * Suggestions at a caret position.
 * @param {string} sql
 * @param {number} pos
 * @param {{tables?: Record<string, string[]>, relations?: object[], functions?: string[], keywords?: string[], scopes?: string[]}|null} comp
 *   relations: foreign keys {table, columns, ref_table, ref_columns};
 *   scopes: names of the current database / schema (`shop.` offers its tables)
 * @param {{dialect?: string, quote?: string, force?: boolean, space?: boolean}} [o]
 *   force: on demand (also without a prefix); space: a space was typed (only offers tables after FROM, JOIN … and conditions after ON)
 * @returns {{items: Suggestion[], start: number, end: number, passive: boolean}|null}
 *   passive: the text may already be complete, so Enter should stay a line break (Tab still accepts)
 */
export function suggest(sql, pos, comp, o = {}) {
  const c = comp || {};
  const tables = c.tables || {};
  const names = lookup(tables);
  const dialect = o.dialect === 'mariadb' ? 'mysql' : (o.dialect || '');
  const doubleQuotes = dialect === 'pgsql' || dialect === 'sqlite' || dialect === 'sqlsrv'; // "x" is an identifier

  const statement = splitStatements(sql, { dialect, batches: false }).find((s) => pos >= s.start && pos <= s.end) || { start: pos, end: pos };
  const typed = typedToken(sql, statement.start, pos, dialect, { doubleQuotes, force: o.force });
  if (!typed) return null;
  const { before: head, prefix, end, quoted } = typed;
  const last = head[head.length - 1];
  const all = head.concat(solid(tokenize(sql.slice(end, Math.max(end, statement.end)), dialect)));

  /** Identifier text of a token (keywords only when a table has that name). */
  const nameOf = (tok) => {
    if (!tok) return null;
    if (tok.type === 'ident' || (tok.type === 'str' && tok.text[0] === '"' && doubleQuotes)) {
      const q = tok.text[0] === '[' ? ']' : tok.text[0];
      return tok.text.slice(1, -1).split(q + q).join(q);
    }
    if (tok.type === 'word' || tok.type === 'fn') return tok.text;
    return tok.type === 'kw' && names.has(tok.text.toLowerCase()) ? tok.text : null;
  };
  const refs = tableRefs(all, names, nameOf);

  const quoting = { ...o, dialect };
  const candidates = createCandidates(sql, typed, quoting);
  const offerTables = (group) => {
    for (const n of cteNames(all, names, nameOf)) candidates.add(n, 'table', group);
    for (const n of Object.keys(tables)) candidates.add(n, 'table', group);
  };
  const offerKeywords = (group) => { if (!quoted) addKeywords(candidates, group, up(last), c.keywords); };

  // ----- after a dot: columns of the table / alias, or tables of the schema
  if (last?.text === '.') {
    if (o.space) return null;
    const owner = head[head.length - 2];
    const q = nameOf(owner) ?? (up(owner) ? owner.text : null);
    if (q === null) return null;
    const lq = q.toLowerCase();
    const ref = refs.find((r) => r.alias?.toLowerCase() === lq) || refs.find((r) => r.name.toLowerCase() === lq);
    const table = ref ? ref.table : names.get(lq);
    if (table) for (const col of tables[table]) candidates.add(col, 'column', 0, { detail: table });
    else if ((c.scopes || []).some((s) => s && s.toLowerCase() === lq)) offerTables(0);
    return candidates.result(false);
  }

  const prev = up(last);
  const creating = up(head[0]) === 'CREATE';
  const tablePos = expectsTable(head, refs);

  const offerJoins = () => {
    if (prev !== 'ON' || quoted) return;
    for (const sqlText of joinConditions(head, c.relations || [], names, nameOf, quoting)) candidates.add(sqlText, 'join', 0, { insert: sqlText });
  };

  if (o.space && prev === 'ON') {
    offerJoins();
    return candidates.result(true);
  }
  if (o.space) { // "FROM ": offer the tables right away, never in the way of Enter
    if (!tablePos || prev === 'TABLE' || !prev) return null;
    offerTables(0);
    return candidates.result(true);
  }
  if (!prefix && !o.force && !quoted) return null;

  if (tablePos) {
    offerTables(0);
    if (prefix) offerKeywords(300);
    return candidates.result(creating && prev === 'TABLE'); // CREATE TABLE <new name>
  }
  // a new alias may be typed here ("FROM users u", "… AS total"): keywords only, short words stay as typed
  const aliasPos = prev === 'AS' || refs.some((r) => r.tail && r.tail === last);
  if (aliasPos && !quoted) {
    offerKeywords(0);
    return candidates.result(prev === 'AS' || prefix.length < 3);
  }
  if (!head.length) {
    offerKeywords(0);
    return candidates.result(false);
  }

  // ----- anywhere else: an expression
  const afterValue = endsValue(last);
  const columnGroup = afterValue ? 50 : 0;
  offerJoins();
  addColumns(candidates, columnGroup, refs, tables, quoted, quoting);
  for (const r of refs) if (r.alias) candidates.add(r.alias, 'table', columnGroup + 1, { detail: r.table || r.name, insert: quoted ? undefined : r.aliasSql });
  offerKeywords(afterValue ? 0 : 60);
  if (!quoted) for (const f of c.functions || []) candidates.add(f, 'function', 61);
  offerTables(80);
  return candidates.result(creating && head.length < 4);
}
