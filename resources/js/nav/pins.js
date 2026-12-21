/**
 * Recently opened and pinned tables, per server. Only object names are stored (never data),
 * keyed by the non-secret server hint (see share.js `serverHint`) so the lists survive
 * reconnects and new connection ids. Pure logic over an injected `storage` ({get, set}).
 * @module nav/pins
 */

export const MAX_RECENT = 15;
export const MAX_PINNED = 50;

/** @typedef {{db: string, schema?: string, name: string}} TableRef */

export const recentKey = (hint) => `recent.${hint || 'default'}`;
export const pinnedKey = (hint) => `pins.${hint || 'default'}`;

/** Stable identity of a table reference. */
export const refKey = (r) => `${r.db}\u0000${r.schema || ''}\u0000${r.name}`;

/** Validate and trim a stored/incoming reference; null when unusable. */
export function normalizeRef(r) {
  if (!r || typeof r !== 'object' || typeof r.db !== 'string' || typeof r.name !== 'string' || !r.db || !r.name) return null;
  const out = { db: r.db, name: r.name };
  if (typeof r.schema === 'string' && r.schema) out.schema = r.schema;
  return out;
}

function cleanList(raw, max) {
  if (!Array.isArray(raw)) return [];
  const seen = new Set();
  const out = [];
  for (const x of raw) {
    const r = normalizeRef(x);
    if (!r || seen.has(refKey(r))) continue;
    seen.add(refKey(r));
    out.push(r);
    if (out.length >= max) break;
  }
  return out;
}

export const loadRecent = (storage, hint) => cleanList(storage.get(recentKey(hint), []), MAX_RECENT);
export const loadPinned = (storage, hint) => cleanList(storage.get(pinnedKey(hint), []), MAX_PINNED);

/** New recent list with `ref` moved to the front (pure). */
export function withRecent(list, ref, max = MAX_RECENT) {
  const r = normalizeRef(ref);
  if (!r) return list;
  return [r, ...list.filter((x) => refKey(x) !== refKey(r))].slice(0, max);
}

/** Record a table as just opened; returns the new list. */
export function recordRecent(storage, hint, ref) {
  const next = withRecent(loadRecent(storage, hint), ref);
  storage.set(recentKey(hint), next);
  return next;
}

export const isPinned = (list, ref) => list.some((x) => refKey(x) === refKey(ref));

/** New pinned list with `ref` added (at the end) or removed (pure). */
export function withToggledPin(list, ref, max = MAX_PINNED) {
  const r = normalizeRef(ref);
  if (!r) return list;
  if (isPinned(list, r)) return list.filter((x) => refKey(x) !== refKey(r));
  return [...list, r].slice(-max);
}

/** Toggle a pin; returns {pinned: boolean, list}. */
export function togglePin(storage, hint, ref) {
  const cur = loadPinned(storage, hint);
  const list = withToggledPin(cur, ref);
  storage.set(pinnedKey(hint), list);
  return { pinned: list.length > cur.length || (list.length === cur.length && !isPinned(cur, ref)), list };
}

/** Drop a table from both lists (e.g. after it was dropped). */
export function forget(storage, hint, ref) {
  storage.set(recentKey(hint), loadRecent(storage, hint).filter((x) => refKey(x) !== refKey(ref)));
  storage.set(pinnedKey(hint), loadPinned(storage, hint).filter((x) => refKey(x) !== refKey(ref)));
}
