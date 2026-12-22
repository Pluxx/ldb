/**
 * Browser-local settings per table: one storage entry holds {"driver|server|db|schema|table": value}.
 * @module views/_table-storage
 */
import { storage } from '../store.js';
import { connections } from '../session.js';

const MAX_TABLES = 200;

/** Key of a table, the same after the next login. */
export function tableScope({ conn, db, schema, table }) {
  const meta = connections().find((c) => String(c.id) === String(conn));
  return [meta?.driver || '', meta?.server || meta?.preset || conn, db || '', schema || '', table].join('|');
}

/** The table's list; [] when there is none. */
export function readTableList(key, scope) {
  const list = (storage.get(key, {}) || {})[scope];
  return Array.isArray(list) ? list : [];
}

/** Save the table's list (empty: forget it). @returns {boolean} false when the browser storage is full or disabled */
export function saveTableList(key, scope, list) {
  const all = { ...(storage.get(key, {}) || {}) };
  delete all[scope]; // re-insert last: the oldest tables are dropped first
  if (list.length) all[scope] = list;
  const keys = Object.keys(all);
  keys.slice(0, Math.max(0, keys.length - MAX_TABLES)).forEach((k) => { delete all[k]; });
  return storage.set(key, all);
}
