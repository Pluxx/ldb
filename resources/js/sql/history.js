/**
 * SQL history helpers: building entries with timing, grouping runs of the same statement and
 * computing run count / average / p95 duration. Pure functions (no DOM, no storage).
 * Entries written before timing existed ({sql, db, ok, ms, at}) stay valid: every extra field is optional.
 * @module sql/history
 */

/** Comments, backslashes and dollar quotes: the simple split below could mistake text for keywords. */
const HARD_TO_SPLIT = /--|\/\*|#|\\|\$\w*\$/;

/** Normalize SQL for grouping: collapse whitespace, lower-case. Quoted text (literals, names) stays as it is. */
export function normalizeSql(sql) {
  const text = String(sql ?? '').trim().replace(/\s*;+$/, '');
  if (HARD_TO_SPLIT.test(text)) return text;
  return text.replace(/'[^']*'|"[^"]*"|`[^`]*`|[^'"`]+|['"`]/g, (part) => (/^['"`]/.test(part) ? part : part.replace(/\s+/g, ' ').toLowerCase()));
}

/**
 * Row count of an execute response: rows returned for result sets, rows affected otherwise,
 * summed over all statements and their further result sets (`more_results`, e.g. a CALL that
 * returns several SELECTs). Returns {rows, kind} or null when unknown.
 * @param {Array<{is_result_set?: boolean, rows?: any[], affected?: number, error?: string, more_results?: object[]}>} items
 */
export function summarizeRows(items) {
  let returned = 0;
  let affected = 0;
  let sets = 0;
  let writes = 0;
  const add = (q) => {
    if (q.is_result_set) { returned += (q.rows || []).length; sets++; } else if (Number.isFinite(q.affected)) { affected += q.affected; writes++; }
  };
  for (const q of items || []) {
    if (!q || q.error) continue;
    add(q);
    (Array.isArray(q.more_results) ? q.more_results : []).forEach((m) => { if (m) add(m); });
  }
  if (sets) return { rows: returned, kind: 'returned' };
  if (writes) return { rows: affected, kind: 'affected' };
  return null;
}

/** Build a history entry. */
export function makeEntry({ sql, db, ok, ms, items, now = Date.now() }) {
  const e = { sql, db, ok: !!ok, ms: Math.max(0, Math.round(ms || 0)), at: now };
  const s = summarizeRows(items);
  if (s) { e.rows = s.rows; e.kind = s.kind; }
  return e;
}

/** Nearest-rank percentile (p in 0..100) of a numeric list; null for an empty list. */
export function percentile(values, p) {
  const v = values.filter((x) => Number.isFinite(x)).sort((a, b) => a - b);
  if (!v.length) return null;
  const rank = Math.min(v.length, Math.max(1, Math.ceil((p / 100) * v.length)));
  return v[rank - 1];
}

/**
 * Stats over the runs of one statement. Durations of failed runs are left out of avg/p95.
 * @param {Array<{ms?: number, ok?: boolean}>} runs
 * @returns {{runs: number, timed: number, avg: number|null, p95: number|null}}
 */
export function runStats(runs) {
  const ms = runs.filter((r) => r.ok !== false && Number.isFinite(r.ms)).map((r) => r.ms);
  return {
    runs: runs.length,
    timed: ms.length,
    avg: ms.length ? ms.reduce((a, b) => a + b, 0) / ms.length : null,
    p95: percentile(ms, 95),
  };
}

/**
 * Group history (newest first) by normalized SQL (+ database). The newest entry represents the
 * group; order of first appearance is kept.
 * @returns {Array<{entry: object, stats: ReturnType<typeof runStats>}>}
 */
export function groupHistory(list) {
  const groups = new Map();
  for (const e of list) {
    if (!e || typeof e.sql !== 'string') continue;
    const k = `${e.db || ''}\u0000${normalizeSql(e.sql)}`;
    if (!groups.has(k)) groups.set(k, { entry: e, runs: [] });
    groups.get(k).runs.push(e);
  }
  return [...groups.values()].map((g) => ({ entry: g.entry, stats: runStats(g.runs) }));
}
