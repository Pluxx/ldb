/**
 * The stored editor tabs of the SQL view (no DOM): one list per server, shared by all windows.
 * @module sql/tabs
 */

/**
 * @typedef {object} SqlTab
 * @property {string} id
 * @property {string} title
 * @property {string} sql
 * @property {string|null} db
 * @property {string|null} schema
 * @property {string} [savedId]  saved query it belongs to
 */

/** Unique across windows and visits (crypto.randomUUID is missing on plain http). */
export function newTabId() {
  const bytes = crypto.getRandomValues(new Uint8Array(12));
  return `q-${Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('')}`;
}

/** Tabs from storage; ids used twice (written by LDB 0.2.0 and older) are replaced. @returns {SqlTab[]} */
export function readTabs(stored) {
  const seen = new Set();
  return (Array.isArray(stored?.tabs) ? stored.tabs : []).filter((tab) => tab && typeof tab === 'object').map((tab) => {
    const id = tab.id && !seen.has(tab.id) ? tab.id : newTabId();
    seen.add(id);
    return { ...tab, id };
  });
}

/**
 * Bring together what this window and other windows did since `base`, the list both started from.
 * Tabs changed here win; a tab closed on one side stays closed unless its text changed here.
 * @param {SqlTab[]} base  as last read from or written to the storage
 * @param {SqlTab[]} mine  its objects are kept and updated: the view holds on to them
 * @param {SqlTab[]} stored
 * @param {string} [keepId]  tab that stays even if it was closed elsewhere
 * @returns {SqlTab[]}
 */
export function mergeTabs(base, mine, stored, keepId) {
  const find = (list, id) => list.find((tab) => tab.id === id);
  const changedHere = (tab) => JSON.stringify(tab) !== JSON.stringify(find(base, tab.id));
  const merged = mine.filter((tab) => find(stored, tab.id) || tab.id === keepId || changedHere(tab));
  for (const tab of merged) {
    const other = find(stored, tab.id);
    if (!other || changedHere(tab)) continue;
    for (const key of Object.keys(tab)) if (!(key in other)) delete tab[key];
    Object.assign(tab, other);
  }
  const openedElsewhere = stored.filter((tab) => !find(mine, tab.id) && !find(base, tab.id));
  return [...merged, ...openedElsewhere.map((tab) => ({ ...tab }))];
}

const LEGACY_KEY = 'sql.tabs';

/**
 * Storage key of the tabs of a connection's server (SQLite: of its file, as `server` is only the name).
 * @param {{driver?: string, server?: string, file_id?: string}} [connection]
 */
export const tabsKey = (connection) => `${LEGACY_KEY}.${connection?.driver || ''}:${connection?.server || ''}${connection?.file_id ? `:${connection.file_id}` : ''}`;

/**
 * Up to LDB 0.2.0 all servers shared one list. Nobody knows which tab belongs where, so every
 * server that is connected now and has no list yet gets all of them.
 * @param {{get: Function, set: Function, remove: Function}} storage
 * @param {string[]} keys  tabsKey() of the open connections
 */
export function migrateSharedTabs(storage, keys) {
  const shared = storage.get(LEGACY_KEY, null);
  if (!shared) return;
  const missing = keys.filter((key) => !storage.get(key, null));
  if (missing.length && missing.every((key) => storage.set(key, shared))) storage.remove(LEGACY_KEY);
}
