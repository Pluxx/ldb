/**
 * Growth tracking for the database insights: one size snapshot per day and database, kept in
 * localStorage of this browser only (nothing is sent to the server). Pure functions (no DOM, no
 * storage access) so they run under node:test; callers pass storage get/set.
 *
 * History format (compact, names stored once):
 *   { v: 1, names: [table…], days: [{ d: 'YYYY-MM-DD', r: [rows|null…], b: [bytes|null…] }] }
 * `r`/`b` are parallel to `names`; days are sorted ascending. Limits: MAX_DAYS days back from the
 * newest snapshot, MAX_TABLES tables per snapshot (the largest ones).
 * @module views/_insights-growth
 */

export const MAX_DAYS = 90;
const MAX_TABLES = 200;
const DAY_MS = 86400000;

/** Local calendar date 'YYYY-MM-DD' of a Date / timestamp. */
export function dayKey(date = new Date()) {
  const d = date instanceof Date ? date : new Date(date);
  const p = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
}

/** Whole days between two 'YYYY-MM-DD' keys (b - a). */
export function daysBetween(a, b) {
  const t = (k) => Date.UTC(Number(k.slice(0, 4)), Number(k.slice(5, 7)) - 1, Number(k.slice(8, 10)));
  return Math.round((t(b) - t(a)) / DAY_MS);
}

/** localStorage key (without the `ldb.` prefix) for one server + database (+ schema); an "@" in a name is escaped. */
export function historyKey(server, db, schema) {
  const name = (s) => String(s).replace(/[%@]/g, encodeURIComponent);
  return `insights.growth.${server || ''}|${name(db)}${schema ? `@${name(schema)}` : ''}`;
}

/**
 * Key of the "recorded on" day marker that belongs to a historyKey(). A separate prefix, so it can
 * never equal the history key of another database (`<key>.day` would for a database named "x.day").
 */
export const dayMarkerKey = (key) => key.replace(/^insights\.growth\./, 'insights.growthDay.');

/** Local Date (midnight) of a 'YYYY-MM-DD' day key, for display (new Date(key) would be UTC). */
export function dayDate(key) {
  return new Date(Number(key.slice(0, 4)), Number(key.slice(5, 7)) - 1, Number(key.slice(8, 10)));
}

const empty = () => ({ v: 1, names: [], days: [] });

/** Validate whatever came out of storage; anything unexpected becomes an empty history. */
export function normalize(raw) {
  if (!raw || raw.v !== 1 || !Array.isArray(raw.names) || !Array.isArray(raw.days)) return empty();
  const n = raw.names.length;
  const days = raw.days.filter((x) => x && typeof x.d === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(x.d)
    && Array.isArray(x.r) && Array.isArray(x.b) && x.r.length <= n && x.b.length <= n);
  days.sort((a, b) => (a.d < b.d ? -1 : a.d > b.d ? 1 : 0));
  return { v: 1, names: raw.names.map(String), days };
}

/**
 * Add (or replace) the snapshot of `day` and prune. Returns a new history object.
 * @param {object|null} history
 * @param {string} day  'YYYY-MM-DD'
 * @param {{name: string, rows: number|null, bytes: number|null}[]} tables
 * @param {{maxDays?: number, maxTables?: number}} [o]
 */
export function addSnapshot(history, day, tables, o = {}) {
  const maxDays = o.maxDays ?? MAX_DAYS;
  const maxTables = o.maxTables ?? MAX_TABLES;
  const h = normalize(history);
  const top = tables
    .filter((x) => x && x.name !== undefined && x.name !== null)
    .map((x) => ({ name: String(x.name), rows: num(x.rows), bytes: num(x.bytes) }))
    .sort((a, b) => (b.bytes ?? -1) - (a.bytes ?? -1) || (a.name < b.name ? -1 : a.name > b.name ? 1 : 0))
    .slice(0, maxTables);
  // Decode the stored days into maps, add the new one, prune, re-encode.
  const decoded = h.days.filter((x) => x.d !== day).map((x) => ({ d: x.d, m: decodeDay(h.names, x) }));
  decoded.push({ d: day, m: new Map(top.map((x) => [x.name, [x.rows, x.bytes]])) });
  decoded.sort((a, b) => (a.d < b.d ? -1 : a.d > b.d ? 1 : 0));
  const newest = decoded[decoded.length - 1].d;
  const kept = decoded.filter((x) => daysBetween(x.d, newest) < maxDays).slice(-maxDays);
  return encode(kept);
}

/** Drop the oldest half of the days (used when the storage quota is exceeded). */
export function shrink(history) {
  const h = normalize(history);
  if (h.days.length <= 1) return empty();
  return encode(h.days.slice(Math.ceil(h.days.length / 2)).map((x) => ({ d: x.d, m: decodeDay(h.names, x) })));
}

/**
 * Time series of one table: [{d, rows, bytes}] (days where the table was recorded).
 * @param {object} history
 * @param {string} name
 */
export function series(history, name) {
  const h = normalize(history);
  const i = h.names.indexOf(name);
  if (i < 0) return [];
  const out = [];
  for (const x of h.days) {
    const rows = x.r[i] ?? null;
    const bytes = x.b[i] ?? null;
    if (rows !== null || bytes !== null) out.push({ d: x.d, rows, bytes });
  }
  return out;
}

/**
 * Relative change of `key` over the last `days` days: compares the newest point with the oldest
 * point that is at most `days` old (relative to the newest). Null without two such points or
 * when the base is 0 / missing.
 * @param {{d: string, rows: number|null, bytes: number|null}[]} points  ascending (see series())
 * @param {number} days
 * @param {'bytes'|'rows'} [key]
 * @returns {{pct: number, from: string, to: string, span: number}|null}
 */
export function growth(points, days, key = 'bytes') {
  if (!points || points.length < 2) return null;
  const last = points[points.length - 1];
  const base = points.find((p) => p !== last && daysBetween(p.d, last.d) <= days && p[key] !== null);
  if (!base || last[key] === null || !base[key]) return null;
  return { pct: ((last[key] - base[key]) / base[key]) * 100, from: base.d, to: last.d, span: daysBetween(base.d, last.d) };
}

/**
 * Changes to show for a table's series: over 7 and over 30 days, each compared with the oldest
 * snapshot inside the window. `exact` is false when that snapshot is younger than the window
 * (short history), so the caller labels it "since <date>" instead of "in N days". The 30-day
 * entry is left out when it compares with the same snapshot as the 7-day one.
 * @param {{d: string, rows: number|null, bytes: number|null}[]} points
 * @returns {{days: number, pct: number, from: string, span: number, exact: boolean}[]}
 */
export function growthLines(points) {
  const out = [];
  for (const days of [7, 30]) {
    const g = growth(points, days);
    if (!g || out.some((x) => x.from === g.from)) continue;
    out.push({ days, pct: g.pct, from: g.from, span: g.span, exact: g.span >= days });
  }
  return out;
}

/**
 * Record today's sizes for one database: read, add, write; on a quota error shrink and retry,
 * then give up: the stored history stays as it is.
 * @param {{get: (k: string, fb: any) => any, set: (k: string, v: any) => boolean}} store
 * @param {string} key  historyKey()
 * @param {string} day
 * @param {{name: string, rows: number|null, bytes: number|null}[]} tables
 * @returns {{history: object, saved: boolean}} with today's sizes, also when they could not be saved
 */
export function record(store, key, day, tables) {
  const history = addSnapshot(store.get(key, null), day, tables);
  let h = history;
  for (let i = 0; i < 4; i++) {
    let ok = false;
    try { ok = store.set(key, h) !== false; } catch { ok = false; }
    if (ok) return { history: h, saved: true };
    h = shrink(h);
    if (!h.days.length) break;
  }
  return { history, saved: false };
}

/** SVG polyline points for a sparkline of `values` inside w×h (padding p); '' for < 2 values. */
export function sparkPoints(values, w, h, p = 1.5) {
  const v = values.filter((x) => Number.isFinite(x));
  if (v.length < 2) return '';
  const lo = Math.min(...v);
  const hi = Math.max(...v);
  const span = hi - lo || 1;
  return v.map((x, i) => {
    const px = p + (i * (w - 2 * p)) / (v.length - 1);
    const py = hi === lo ? h / 2 : h - p - ((x - lo) * (h - 2 * p)) / span;
    return `${px.toFixed(1)},${py.toFixed(1)}`;
  }).join(' ');
}

/** [{d, m: Map(name → [rows, bytes])}] → stored form with a fresh name list (unused names dropped). */
function encode(decoded) {
  const names = [...new Set(decoded.flatMap((x) => [...x.m.keys()]))];
  const idx = new Map(names.map((n, i) => [n, i]));
  return {
    v: 1,
    names,
    days: decoded.map((x) => {
      const r = new Array(names.length).fill(null);
      const b = new Array(names.length).fill(null);
      for (const [n, [rows, bytes]] of x.m) { r[idx.get(n)] = rows; b[idx.get(n)] = bytes; }
      return { d: x.d, r: trimNulls(r), b: trimNulls(b) };
    }),
  };
}

function decodeDay(names, x) {
  const m = new Map();
  names.forEach((n, i) => {
    const r = x.r[i] ?? null;
    const b = x.b[i] ?? null;
    if (r !== null || b !== null) m.set(n, [r, b]);
  });
  return m;
}

function trimNulls(a) {
  let n = a.length;
  while (n > 0 && a[n - 1] === null) n--;
  return a.slice(0, n);
}

function num(v) {
  if (v === null || v === undefined || v === '') return null;
  const n = Number(v);
  return Number.isFinite(n) ? n : null;
}
