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

/** What identifies the server of a connection in storage keys (not the per-session connection id). */
function serverOf(conn) {
  const c = connections().find((x) => String(x.id) === String(conn));
  return c ? `${c.driver}:${c.server ?? c.host ?? ''}` : `conn:${conn}`;
}

/**
 * Storage key of a database. The default schema has one history, whether the page names it or not;
 * up to LDB 0.2.0 it had another one without the name, which is taken over.
 */
function growthKey({ conn, db, schema }, usedSchema) {
  const key = historyKey(serverOf(conn), db, usedSchema);
  if (schema || !usedSchema || storage.get(key, null)) return key;
  const formerKey = historyKey(serverOf(conn), db);
  const former = storage.get(formerKey, null);
  if (former && storage.set(key, former)) storage.remove(formerKey);
  return key;
}

/** Base tables of a db.objects result → [{name, rows, bytes}] (bytes = data + index, as in the table list). */
const sizesOf = (tables) => (tables || [])
  .filter((x) => x && x.type !== 'view' && (x.data_size !== null && x.data_size !== undefined))
  .map((x) => ({ name: x.name, rows: x.rows ?? null, bytes: (Number(x.data_size) || 0) + (Number(x.index_size) || 0) }));

/**
 * Store today's snapshot.
 * @param {{conn: string, db: string, schema?: string}} place
 * @param {{schema?: string|null, tables?: object[]}} objects  answer of db.objects
 * @param {{onlyOncePerDay?: boolean}} [o] `onlyOncePerDay` skips the work when today was recorded already.
 * @returns {object|null} the history now in effect (null when nothing was recorded)
 */
export function recordSizes(place, objects, { onlyOncePerDay = false } = {}) {
  try {
    const sizes = sizesOf(objects.tables);
    if (!sizes.length) return null;
    const key = growthKey(place, objects.schema);
    const today = dayKey();
    if (onlyOncePerDay && storage.get(dayMarkerKey(key), null) === today) return null;
    const { history, saved } = record(storage, key, today, sizes);
    if (saved) storage.set(dayMarkerKey(key), today);
    return history;
  } catch {
    return null;
  }
}
