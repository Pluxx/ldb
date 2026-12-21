/**
 * Glue between the pure pin/recent store (nav/pins.js) and the running app: resolves the
 * server hint of a connection id, persists to localStorage and notifies the sidebar.
 * @module nav/live
 */
import { storage, bus } from '../store.js';
import { connections } from '../session.js';
import { serverHint } from '../share.js';
import { loadRecent, loadPinned, recordRecent, togglePin, forget, isPinned } from './pins.js';

const hintOf = (conn) => serverHint(connections().find((c) => String(c.id) === String(conn)));

export const recentTables = (conn) => loadRecent(storage, hintOf(conn));
export const pinnedTables = (conn) => loadPinned(storage, hintOf(conn));
export const isTablePinned = (conn, ref) => isPinned(pinnedTables(conn), ref);

/** Remember that a table was opened (names only). */
export function noteTableOpened(conn, ref) {
  recordRecent(storage, hintOf(conn), ref);
}

/** Pin or unpin; returns true when now pinned. */
export function toggleTablePin(conn, ref) {
  const res = togglePin(storage, hintOf(conn), ref);
  bus.emit('pins:changed', { conn });
  return res.pinned;
}

/** Drop a table from the recent and pinned lists (it no longer exists). */
export function forgetTable(conn, ref) {
  forget(storage, hintOf(conn), ref);
  bus.emit('pins:changed', { conn });
}
