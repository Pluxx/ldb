/**
 * Glue between the growth history (_insights-growth.js) and the browser: storage key per server +
 * database, and recording a day's sizes from a db.objects table list. Used by the insights view
 * (always records) and the database page (at most once per day, deferred to idle time so the page
 * does not get slower). Never throws.
 * @module views/_insights-record
 */
import { storage } from '../store.js';
import { connections } from '../session.js';
import { dayKey, historyKey, dayMarkerKey, record } from './_insights-growth.js';

/** Storage key of a connection's database (server identity, not the per-session connection id). */
export function growthKey(conn, db, schema) {
  const c = connections().find((x) => String(x.id) === String(conn));
  return historyKey(c ? `${c.driver}:${c.server ?? c.host ?? ''}` : `conn:${conn}`, db, schema);
}

/** Base tables of a db.objects result → [{name, rows, bytes}] (bytes = data + index, as in the table list). */
export const sizesOf = (tables) => (tables || [])
  .filter((x) => x && x.type !== 'view' && (x.data_size !== null && x.data_size !== undefined))
  .map((x) => ({ name: x.name, rows: x.rows ?? null, bytes: (Number(x.data_size) || 0) + (Number(x.index_size) || 0) }));

/**
 * Store today's snapshot. `onlyOncePerDay` skips the work when today was recorded already.
 * @returns {object|null} the history now in effect (null when nothing was recorded)
 */
export function recordSizes(conn, db, schema, tables, { onlyOncePerDay = false } = {}) {
  try {
    const sizes = sizesOf(tables);
    if (!sizes.length) return null;
    const key = growthKey(conn, db, schema);
    const today = dayKey();
    if (onlyOncePerDay && storage.get(dayMarkerKey(key), null) === today) return null;
    const h = record(storage, key, today, sizes);
    storage.set(dayMarkerKey(key), today);
    return h;
  } catch {
    return null;
  }
}
