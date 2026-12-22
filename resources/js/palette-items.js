/**
 * Items of the command palette: actions, saved queries, databases and tables of the current connection.
 * @module palette-items
 */
import { appStore, storage } from './store.js';
import { loadSaved } from './sql/saved-queries.js';
import { t, LOCALES, locale } from './i18n/index.js';
import { cycleTheme } from './ui/theme.js';
import { openShortcuts } from './ui/shortcuts.js';
import { toast } from './ui/toast.js';
import { navigate, href, currentRoute } from './router.js';
import { getCaps, getDatabases, getObjects } from './data.js';
import { recentTables, pinnedTables, toggleTablePin } from './nav/live.js';
import { refKey } from './nav/pins.js';
import { logout, changeLocale, isReadOnly } from './session.js';

/** @typedef {import('./ui/palette.js').PaletteItem} PaletteItem */

/** Item of the "Actions" group; `extra`: keywords, children … */
const action = (id, icon, label, run, extra) => ({ id: `a:${id}`, group: t('palette.group.actions'), icon, label, run, ...extra });

/** Action that first asks for a database; `target(name)` is the hash it leads to. */
const databaseAction = (conn, id, prefix, icon, label, keywords, target) => action(id, icon, label, undefined, {
  keywords,
  children: () => getDatabases(conn).then((dbs) => dbs.map((d) => ({ id: `${prefix}:${d.name}`, icon: 'database', label: d.name, dir: 'auto', run: () => navigate(target(d.name)) }))),
});

/** Pin or unpin a table and say so. */
function togglePin(conn, ref) {
  const now = toggleTablePin(conn, ref);
  toast.success(t(now ? 'palette.pinnedToast' : 'palette.unpinnedToast', { name: ref.name }));
}

/** Editor, server page, import and export. */
function connectionActions({ conn, db, schema }, readOnly) {
  return [
    action('sql', 'terminal', t('palette.action.newQuery'), () => navigate(href.sql(conn, { db, schema, new: 1 }))),
    action('server', 'server', t('palette.action.server'), () => navigate(href.server(conn))),
    readOnly ? null : action('import', 'upload', t('nav.import'), () => navigate(href.import(conn, { db, schema }))),
    action('export', 'download', t('nav.export'), () => navigate(href.export(conn, { db, schema }))),
    readOnly ? null : databaseAction(conn, 'importInto', 'ii', 'upload', t('palette.action.importInto'), 'import upload csv sql', (name) => href.import(conn, { db: name })),
    databaseAction(conn, 'exportOf', 'eo', 'download', t('palette.action.exportOf'), 'export download dump backup', (name) => href.export(conn, { db: name })),
  ];
}

/** Actions on the table of the current route. */
function tableActions({ conn, db, schema, table }) {
  if (!db || !table) return [];
  const ref = { db, schema, name: table };
  const pinned = pinnedTables(conn).some((r) => refKey(r) === refKey(ref));
  return [
    action('exportTable', 'download', t('palette.action.exportTable', { name: table }), () => navigate(href.export(conn, { db, schema, tables: table }))),
    action('pinTable', 'pin', t(pinned ? 'palette.action.unpinTable' : 'palette.action.pinTable', { name: table }), () => togglePin(conn, ref), { keywords: 'pin favorite star bookmark' }),
  ];
}

/** Pages of the current route's database, then the same pages for a database to choose. */
function databaseActions({ conn, db, schema, table }, readOnly) {
  const items = [];
  if (db) {
    items.push(
      action('erd', 'network', `${t('nav.erd')} · ${db}`, () => navigate(href.erd(conn, db, schema)), { keywords: 'erd diagram relations schema' }),
      action('dbSearch', 'text-search', `${t('dbSearch.title')} · ${db}`, () => navigate(href.dbSearch(conn, db, schema)), { keywords: 'find search' }),
      action('dbSettings', 'settings', t('dbOps.palette', { db }), () => navigate(href.dbSettings(conn, db, schema)), { keywords: 'database settings collation charset rename copy owner pragma' }),
      action('diff', 'git-compare', t('diff.palette', { db }), () => navigate(href.diff(conn, db, schema)), { keywords: 'compare diff schema migration sync' }),
      action('insights', 'chart-line', t('insights.palette', { db }), () => navigate(href.insights(conn, db, schema)), { keywords: 'insights size growth index health unused duplicate redundant primary key statistics' }),
    );
    if (table) items.push(action('tableSearch', 'text-search', t('table.title.search', { table }), () => navigate(href.table(conn, db, schema, table, 'search')), { keywords: 'query by example filter' }));
  }
  items.push(
    databaseAction(conn, 'dbSettingsOf', 'ds', 'settings', t('dbOps.paletteIn'), 'database settings collation charset rename copy', (name) => href.dbSettings(conn, name)),
    databaseAction(conn, 'diffOf', 'df', 'git-compare', t('diff.paletteIn'), 'compare diff schema migration sync', (name) => href.diff(conn, name)),
    databaseAction(conn, 'insightsOf', 'in', 'chart-line', t('insights.paletteIn'), 'insights size growth index health statistics', (name) => href.insights(conn, name)),
  );
  if (!readOnly) {
    if (db) items.push(action('createTable', 'plus', t('createTable.paletteCreate', { db }), () => navigate(href.createTable(conn, db, schema)), { keywords: 'new create table' }));
    items.push(databaseAction(conn, 'createTableIn', 'ct', 'plus', t('createTable.paletteCreateIn'), 'new create table', (name) => href.createTable(conn, name)));
  }
  return items;
}

/** Edit a routine, trigger or event of the current database; new procedure / function. */
function routineActions({ conn, db, schema }, readOnly) {
  const items = [];
  if (db) {
    const editor = (kind, name, params) => () => navigate(href.dbObject(conn, db, schema, kind, name, params));
    const isOverloaded = (r, routines) => routines.filter((x) => x.name === r.name).length > 1;
    const editable = (objects) => [
      ...(objects.routines || []).map((r) => ({
        id: `er:${r.type}:${r.name}:${r.arguments ?? ''}`, icon: 'function', label: r.arguments !== undefined ? `${r.name}(${r.arguments})` : r.name, hint: r.type, dir: 'auto',
        run: editor('routine', r.name, { type: String(r.type).toLowerCase(), sig: isOverloaded(r, objects.routines) ? r.arguments : undefined }),
      })),
      ...(objects.triggers || []).map((r) => ({ id: `et:${r.table}:${r.name}`, icon: 'zap', label: r.name, hint: r.table, dir: 'auto', run: editor('trigger', r.name, { table: r.table }) })),
      ...(objects.events || []).map((r) => ({ id: `ee:${r.name}`, icon: 'calendar', label: r.name, hint: r.schedule, dir: 'auto', run: editor('event', r.name) })),
    ];
    items.push(action('editRoutine', 'function', t('routines.paletteEdit', { db }), undefined, {
      keywords: 'routine procedure function trigger event edit',
      children: () => getObjects(conn, db, schema).then(editable),
    }));
  }
  if (!readOnly) {
    const create = (kind) => (name) => href.dbObject(conn, name, name === db ? schema : undefined, 'routine', null, { new: kind });
    items.push(
      databaseAction(conn, 'newProcIn', 'np', 'plus', t('routines.paletteNewProcedure'), 'new create procedure routine', create('procedure')),
      databaseAction(conn, 'newFuncIn', 'nf', 'plus', t('routines.paletteNewFunction'), 'new create function routine', create('function')),
    );
  }
  return items;
}

/** Server pages the connection has the capability for. */
function serverActions({ conn }, caps) {
  const page = (tab, icon, label, keywords) => (caps[tab] ? action(`srv:${tab}`, icon, label, () => navigate(href.serverTab(conn, tab)), { keywords }) : null);
  return [
    page('monitor', 'chart-line', t('monitor.palette'), 'server monitor metrics dashboard performance slow queries'),
    page('processes', 'activity', t('palette.action.processes'), 'server admin'),
    page('users', 'users', t('palette.action.users'), 'server admin'),
    page('variables', 'sliders', t('palette.action.variables'), 'server admin'),
    page('status', 'gauge', t('palette.action.status'), 'server admin'),
  ];
}

/** Theme, language, add connection, log out. */
function appActions() {
  return [
    action('theme', 'moon', t('palette.action.toggleTheme'), () => cycleTheme(), { keywords: 'dark light' }),
    action('lang', 'languages', t('palette.action.language'), undefined, {
      keywords: 'language locale',
      children: () => LOCALES.map((l) => ({ id: `l:${l.code}`, label: l.name, lang: l.code, icon: l.code === locale() ? 'check' : 'languages', run: () => changeLocale(l.code) })),
    }),
    action('shortcuts', 'command', t('shortcuts.title'), () => openShortcuts(), { shortcut: 'F1', keywords: 'keyboard keys help' }),
    action('add', 'plug', t('topbar.addConnection'), () => navigate(href.login({ add: 1 }))),
    action('logout', 'log-out', t('topbar.logout'), () => logout()),
  ];
}

function savedQueryItems(conn) {
  const group = t('savedQueries.palette');
  return loadSaved(storage).slice(0, 200).map((e) => ({
    id: `sq:${e.id}`, group, icon: 'bookmark', label: e.name, hint: e.db || undefined, dir: 'auto', keywords: `sql query ${e.sql.slice(0, 200)}`,
    run: () => { appStore.set({ pendingSql: { sql: e.sql, db: e.db || undefined } }); navigate(href.sql(conn, { db: e.db || undefined })); },
  }));
}

const browse = (conn, ref) => () => navigate(href.table(conn, ref.db, ref.schema, ref.name, 'browse'));

/** Recently opened and pinned tables, listed while nothing is typed. */
function shortcutItems(conn) {
  const item = (prefix, group, icon) => (ref) => ({
    id: `${prefix}:${ref.db}.${ref.name}`, group, icon, label: ref.name, hint: ref.db, emptyOnly: true,
    run: browse(conn, ref), alt: () => togglePin(conn, ref),
  });
  return [
    ...recentTables(conn).map(item('r', t('palette.group.recent'), 'clock')),
    ...pinnedTables(conn).map(item('p', t('palette.group.pinned'), 'pin')),
  ];
}

/** Tables and views of the current database and the first others (pinned and recent ones rank higher). */
async function tableItems(route, databases) {
  const { conn } = route;
  const group = t('palette.group.tables');
  const pinned = new Set(pinnedTables(conn).map(refKey));
  const recentRank = new Map(recentTables(conn).map((r, i) => [refKey(r), i]));
  const schemaOf = (db) => (db === route.db ? route.schema : undefined);
  const wanted = [...new Set([route.db, ...databases.map((d) => d.name)].filter(Boolean))].slice(0, 12);
  const loaded = await Promise.all(wanted.map((db) => getObjects(conn, db, schemaOf(db)).then((o) => [db, o], () => [db, null])));
  const items = [];
  for (const [db, objects] of loaded) {
    if (!objects) continue;
    const seen = new Set();
    for (const tb of [...(objects.tables || []), ...(objects.views || [])]) {
      if (seen.has(tb.name)) continue;
      seen.add(tb.name);
      const ref = { db, schema: schemaOf(db), name: tb.name };
      const isPinned = pinned.has(refKey(ref));
      const rank = recentRank.get(refKey(ref));
      items.push({
        id: `t:${db}.${tb.name}`, group, icon: isPinned ? 'pin' : tb.type === 'view' ? 'eye' : 'table', label: tb.name, hint: db,
        boost: isPinned ? 40 : rank !== undefined ? 20 - rank : 0,
        run: browse(conn, ref), alt: () => togglePin(conn, ref),
      });
      if (db === route.db) items.push({ id: `s:${db}.${tb.name}`, group, icon: 'columns', label: t('structure.paletteStructure', { name: tb.name }), hint: db, keywords: 'structure columns alter', run: () => navigate(href.table(conn, db, ref.schema, tb.name, 'structure')) });
    }
  }
  return items;
}

/**
 * All items, collected on every opening of the palette.
 * @returns {Promise<PaletteItem[]>}
 */
export async function paletteItems() {
  const route = currentRoute();
  const conn = route?.conn;
  if (!conn) return appActions();
  const readOnly = isReadOnly(conn);
  const actions = [...connectionActions(route, readOnly), ...tableActions(route), ...databaseActions(route, readOnly)];
  const caps = await getCaps(conn);
  if (caps.routines) actions.push(...routineActions(route, readOnly));
  actions.push(...serverActions(route, caps), ...appActions());
  const items = [...actions.filter(Boolean), ...savedQueryItems(conn)];
  try {
    const databases = await getDatabases(conn);
    const group = t('palette.group.databases');
    const shortcuts = shortcutItems(conn);
    const databaseItems = databases.map((d) => ({ id: `d:${d.name}`, group, icon: 'database', label: d.name, run: () => navigate(href.db(conn, d.name)) }));
    return [...shortcuts, ...items, ...databaseItems, ...await tableItems(route, databases)];
  } catch { return items; /* the palette still shows actions */ }
}
