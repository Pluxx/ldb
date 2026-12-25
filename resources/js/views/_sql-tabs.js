/**
 * Editor tabs of the SQL view: the list persisted in localStorage and kept in step with other
 * windows (sql/tabs.js), and what a visit opens (shared link, SQL handed over by another view, ?new, ?db).
 * No DOM; the view keeps editor and tab strip in step.
 * @module views/_sql-tabs
 */
import { toast } from '../ui/toast.js';
import { t } from '../i18n/index.js';
import { appStore, storage } from '../store.js';
import { decodeSqlParam } from '../share.js';
import { mergeTabs, newTabId, readTabs } from '../sql/tabs.js';
import { href } from '../router.js';

/**
 * @param {object} o
 * @param {string} o.key  storage key
 * @param {string} o.initialSql  text of the first tab when nothing is stored
 * @param {string} [o.db]  database / schema of the route: default for new tabs
 * @param {string} [o.schema]
 * @param {string} [o.onlyTabId]  the view has a single tab: windows that open it first must not add one each
 */
export function createTabStore({ key, initialSql, db: routeDb, schema: routeSchema, onlyTabId }) {
  const stored = storage.get(key, null);
  let list = readTabs(stored);
  if (!list.length) list = [{ id: onlyTabId || newTabId(), title: t('sql.untitled', { n: 1 }), sql: initialSql, db: routeDb || null, schema: routeSchema || null }];
  let activeId = list.some((x) => x.id === stored?.active) ? stored.active : list[0].id;
  let counter = list.length;
  let base = structuredClone(list); // what this window and the storage have in common

  const find = (id) => list.find((x) => x.id === id);
  const active = () => find(activeId);
  const write = () => {
    base = structuredClone(list);
    storage.set(key, { tabs: list, active: activeId });
  };
  function save() {
    const current = storage.get(key, null);
    if (current) list = mergeTabs(base, list, readTabs(current), activeId);
    write();
  }
  if (stored?.tabs?.some((x, i) => x?.id !== list[i]?.id)) write(); // repaired: the new ids must last

  return {
    save,
    find,
    active,
    all: () => list,
    activeId: () => activeId,
    /**
     * Take over what other windows save.
     * @param {() => void} onChange  the tabs changed; the active one may be another now
     * @returns {() => void} stop
     */
    follow: (onChange) => storage.onExternalChange(key, () => {
      const others = readTabs(storage.get(key, null));
      if (!others.length) return; // removed: this window writes its tabs again
      const merged = mergeTabs(base, list, others);
      list = merged.length ? merged : others;
      base = others;
      if (!find(activeId)) activeId = list[0].id;
      onChange();
    }),
    /** Open a tab and make it the active one. */
    add(sql = '', db = routeDb || active()?.db || null, schema = routeSchema || null) {
      counter++;
      const tab = { id: newTabId(), title: t('sql.untitled', { n: counter }), sql, db, schema };
      list.push(tab);
      activeId = tab.id;
      save();
      return tab;
    },
    activate(id) {
      activeId = id;
      save();
    },
    /** @returns {(() => void)|null} puts the tab back; null: unknown, or the last tab (stays) */
    remove(id) {
      const i = list.findIndex((x) => x.id === id);
      if (i < 0 || list.length === 1) return null;
      const [tab] = list.splice(i, 1);
      if (activeId === id) activeId = list[Math.max(0, i - 1)].id;
      save();
      return () => {
        list.splice(i, 0, tab);
        activeId = id;
        save();
      };
    },
  };
}

/**
 * Open what the route or another view asks for.
 * @param {ReturnType<typeof createTabStore>} tabs
 * @param {object} ctx  view context (conn, params)
 */
export function openRequested(tabs, { conn, params }) {
  const pending = appStore.get().pendingSql;
  if (params.q) {
    // Shared link: always a NEW tab, never run.
    const shared = decodeSqlParam(params.q);
    if (shared) {
      tabs.add(shared, params.db || tabs.active()?.db || null, params.schema || null);
      toast.info(t('share.sqlOpened'));
    } else toast.error(t('share.sqlInvalid'));
  } else if (pending) {
    appStore.set({ pendingSql: null });
    const cur = tabs.active();
    if (cur && !cur.sql.trim()) { cur.sql = pending.sql; cur.db = pending.db ?? cur.db; cur.schema = pending.schema ?? null; }
    else tabs.add(pending.sql, pending.db ?? null, pending.schema ?? null);
    if (pending.saved) Object.assign(tabs.active(), { title: pending.saved.name, savedId: pending.saved.id });
    tabs.save();
  } else if (params.new && tabs.active().sql.trim()) {
    tabs.add('', params.db || tabs.active().db, params.schema || null);
  } else if (params.db && tabs.active()) {
    tabs.active().db = params.db;
    tabs.active().schema = params.schema || null;
    tabs.save();
  }
  // Done once: a re-render must not open another tab or undo what the user selected since.
  if (params.q || params.new || params.db) history.replaceState(history.state, '', href.sql(conn));
}
