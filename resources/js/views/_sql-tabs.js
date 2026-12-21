/**
 * Editor tabs of the SQL view: the list {id, title, sql, db, schema, savedId?} persisted in
 * localStorage, and what a visit opens (shared link, SQL handed over by another view, ?new, ?db).
 * No DOM; the view keeps editor and tab strip in step.
 * @module views/_sql-tabs
 */
import { uid } from '../ui/dom.js';
import { toast } from '../ui/toast.js';
import { t } from '../i18n/index.js';
import { appStore, storage } from '../store.js';
import { decodeSqlParam } from '../share.js';
import { href } from '../router.js';

/**
 * @param {object} o
 * @param {string} o.key  storage key
 * @param {string} o.initialSql  text of the first tab when nothing is stored
 * @param {string} [o.db]  database / schema of the route: default for new tabs
 * @param {string} [o.schema]
 */
export function createTabStore({ key, initialSql, db: routeDb, schema: routeSchema }) {
  let store = storage.get(key, null);
  if (!store || !Array.isArray(store.tabs) || !store.tabs.length) {
    store = { tabs: [{ id: uid('q'), title: t('sql.untitled', { n: 1 }), sql: initialSql, db: routeDb || null, schema: routeSchema || null }], active: null };
  }
  store.active = store.tabs.some((x) => x.id === store.active) ? store.active : store.tabs[0].id;
  let counter = store.tabs.length;

  const save = () => storage.set(key, store);
  const find = (id) => store.tabs.find((x) => x.id === id);
  const active = () => find(store.active);

  return {
    save,
    find,
    active,
    all: () => store.tabs,
    activeId: () => store.active,
    /** Open a tab and make it the active one. */
    add(sql = '', db = routeDb || active()?.db || null, schema = routeSchema || null) {
      counter++;
      const tab = { id: uid('q'), title: t('sql.untitled', { n: counter }), sql, db, schema };
      store.tabs.push(tab);
      store.active = tab.id;
      save();
      return tab;
    },
    activate(id) {
      store.active = id;
      save();
    },
    /** @returns {boolean} false: unknown, or the last tab (stays) */
    remove(id) {
      const i = store.tabs.findIndex((x) => x.id === id);
      if (i < 0 || store.tabs.length === 1) return false;
      store.tabs.splice(i, 1);
      if (store.active === id) store.active = store.tabs[Math.max(0, i - 1)].id;
      save();
      return true;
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
    // Shared link: always a NEW tab, never run. Strip the params so a re-render doesn't add another.
    const shared = decodeSqlParam(params.q);
    if (shared) {
      tabs.add(shared, params.db || tabs.active()?.db || null, params.schema || null);
      toast.info(t('share.sqlOpened'));
    } else toast.error(t('share.sqlInvalid'));
    history.replaceState(history.state, '', href.sql(conn, { db: params.db, schema: params.schema }));
  } else if (pending) {
    appStore.set({ pendingSql: null });
    const cur = tabs.active();
    if (cur && !cur.sql.trim()) { cur.sql = pending.sql; cur.db = pending.db ?? cur.db; cur.schema = pending.schema ?? null; tabs.save(); }
    else tabs.add(pending.sql, pending.db ?? null, pending.schema ?? null);
  } else if (params.new && tabs.active().sql.trim()) {
    tabs.add('', params.db || tabs.active().db, params.schema || null);
  } else if (params.db && tabs.active()) {
    tabs.active().db = params.db;
    tabs.active().schema = params.schema || null;
  }
}
