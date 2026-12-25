/**
 * Context menus of the sidebar tree and the drop / empty actions behind them.
 * Items marked `write: true` are dropped for read-only connections (session.js withoutWrites).
 * @module layout/_tree-menu
 */
import { confirmDialog } from '../ui/modal.js';
import { copyWithToast, toast, toastError } from '../ui/toast.js';
import { t } from '../i18n/index.js';
import { api } from '../api.js';
import { href, navigate, currentRoute } from '../router.js';
import { invalidate } from '../data.js';
import { isSystemDatabase } from '../session.js';
import { isTablePinned, toggleTablePin, forgetTable } from '../nav/live.js';

/**
 * Menu of a tree row.
 * @param {HTMLElement} row  see treeRow
 * @param {import('./_tree-data.js').TreeData} data
 * @returns {import('../ui/menu.js').MenuItem[]|null}
 */
export function treeMenu(row, data) {
  const { kind, db, name } = row.dataset;
  const { conn } = data; // the actions stay on this connection, also when the tree shows another one by then
  const target = { kind, db, schema: row.dataset.schema || undefined, name };
  switch (kind) {
    case 'db':
    case 'schema':
      return databaseMenu(conn, target);
    case 'table':
    case 'view':
    case 'relation':
      return tableMenu(conn, target);
    case 'group':
      return groupMenu(conn, target, row.dataset.key.split('|').pop());
    case 'routine':
    case 'trigger':
    case 'event':
      return objectMenu(conn, target, row.getAttribute('href'));
    default:
      return null;
  }
}

const copyName = (name) => copyWithToast(name);

function databaseMenu(conn, { kind, db, schema, name }) {
  return [
    { label: t('sidebar.menu.open'), icon: 'database', onSelect: () => navigate(href.db(conn, db, schema)) },
    { label: t('sidebar.menu.newQuery'), icon: 'terminal', onSelect: () => navigate(href.sql(conn, { db, schema })) },
    { label: t('sidebar.menu.search'), icon: 'text-search', onSelect: () => navigate(href.dbSearch(conn, db, schema)) },
    { label: t('sidebar.menu.erd'), icon: 'network', onSelect: () => navigate(href.erd(conn, db, schema)) },
    { label: t('dbOps.menu'), icon: 'settings', onSelect: () => navigate(href.dbSettings(conn, db, schema)) },
    { label: t('diff.compareMenu'), icon: 'git-compare', onSelect: () => navigate(href.diff(conn, db, schema)) },
    { label: t('insights.menu'), icon: 'chart-line', onSelect: () => navigate(href.insights(conn, db, schema)) },
    { label: t('sidebar.menu.createTable'), icon: 'plus', write: true, onSelect: () => navigate(href.createTable(conn, db, schema)) },
    { separator: true },
    { label: t('sidebar.menu.import'), icon: 'upload', write: true, onSelect: () => navigate(href.import(conn, { db, schema })) },
    { label: t('sidebar.menu.export'), icon: 'download', onSelect: () => navigate(href.export(conn, { db, schema })) },
    { label: t('sidebar.menu.refresh'), icon: 'refresh', onSelect: () => invalidate(conn, db) },
    { label: t('common.copyName'), icon: 'copy', onSelect: () => copyName(name) },
    ...(kind === 'db' && !isSystemDatabase(conn, db) ? [{ separator: true }, { label: t('server.dropDb'), icon: 'trash', danger: true, write: true, onSelect: () => dropDb(conn, db) }] : []),
  ];
}

function tableMenu(conn, target) {
  const { kind, db, schema, name } = target;
  const ref = { db, schema, name };
  const tbl = (tab) => () => navigate(href.table(conn, db, schema, name, tab));
  return [
    { label: t('table.tab.browse'), icon: 'table-2', onSelect: tbl('browse') },
    { label: t('table.tab.structure'), icon: 'columns', onSelect: tbl('structure') },
    { label: t('table.tab.sql'), icon: 'terminal', onSelect: tbl('sql') },
    { label: t('table.tab.search'), icon: 'text-search', onSelect: tbl('search') },
    ...(kind === 'table' ? [{ label: t('table.tab.insert'), icon: 'plus', write: true, onSelect: tbl('insert') }] : []),
    { label: t('table.tab.ddl'), icon: 'file-code', onSelect: tbl('ddl') },
    { label: t('table.tab.stats'), icon: 'chart-line', onSelect: tbl('stats') },
    ...(kind === 'table' ? [{ label: t('table.tab.ops'), icon: 'wrench', onSelect: tbl('ops') }] : []),
    { label: t('common.copyName'), icon: 'copy', onSelect: () => copyName(name) },
    isTablePinned(conn, ref)
      ? { label: t('sidebar.menu.unpin'), icon: 'pin-off', onSelect: () => toggleTablePin(conn, ref) }
      : { label: t('sidebar.menu.pin'), icon: 'pin', onSelect: () => toggleTablePin(conn, ref) },
    ...(kind === 'relation' ? [] : [{ separator: true }]),
    ...(kind === 'table' ? [{ label: t('db.bulk.empty'), icon: 'eraser', danger: true, write: true, onSelect: () => tableAction(conn, 'table.empty', target) }] : []),
    ...(kind === 'relation' ? [] : [{ label: kind === 'view' ? t('sidebar.menu.dropView') : t('sidebar.menu.dropTable'), icon: 'trash', danger: true, write: true, onSelect: () => tableAction(conn, 'table.drop', target) }]),
  ];
}

/** "New …" entries of a group heading (tables, routines, triggers, events). */
function groupMenu(conn, { db, schema }, group) {
  const newObj = (kind, params) => () => navigate(href.dbObject(conn, db, schema, kind, null, params));
  switch (group) {
    case 'tables':
      return [{ label: t('sidebar.menu.createTable'), icon: 'plus', write: true, onSelect: () => navigate(href.createTable(conn, db, schema)) }];
    case 'routines':
      return [
        { label: t('routines.newProcedure'), icon: 'plus', write: true, onSelect: newObj('routine', { new: 'procedure' }) },
        { label: t('routines.newFunction'), icon: 'plus', write: true, onSelect: newObj('routine', { new: 'function' }) },
      ];
    case 'triggers':
      return [{ label: t('routines.newTrigger'), icon: 'plus', write: true, onSelect: newObj('trigger', { new: 1 }) }];
    case 'events':
      return [{ label: t('routines.newEvent'), icon: 'plus', write: true, onSelect: newObj('event', { new: 1 }) }];
    default:
      return null;
  }
}

/** Routine, trigger or event; `link` is its editor, whose parameters tell overloads apart. */
function objectMenu(conn, target, link) {
  const { kind, db, schema, name } = target;
  const params = new URLSearchParams(link.split('?')[1] || '');
  const type = kind === 'routine' ? (params.get('type') || 'routine') : kind;
  return [
    { label: t('routines.edit'), icon: 'pencil', onSelect: () => navigate(link) },
    { label: t('table.tab.ddl'), icon: 'file-code', onSelect: () => navigate(href.table(conn, db, schema, name, 'ddl', { type })) },
    { label: t('common.copyName'), icon: 'copy', onSelect: () => copyName(name) },
    { separator: true },
    { label: t('common.drop'), icon: 'trash', danger: true, write: true, onSelect: () => dropObject(conn, target, params) },
  ];
}

async function dropDb(conn, db) {
  const ok = await confirmDialog({ title: t('server.dropDbTitle', { name: db }), message: t('server.dropDbMessage'), requireText: db, danger: true, confirmLabel: t('server.dropDb') });
  if (!ok) return;
  try {
    await api('db.drop', { conn, name: db });
    toast.success(t('server.dbDropped', { name: db }));
    invalidate(conn);
    if (currentRoute()?.db === db) navigate(href.server(conn));
  } catch (e) { toastError(e); }
}

async function dropObject(conn, { kind, db, schema, name }, params) {
  const ok = await confirmDialog({ title: t('routines.dropTitle', { name }), message: t('routines.dropMessage'), requireText: name, danger: true, confirmLabel: t('common.drop') });
  if (!ok) return;
  try {
    const p = { conn, db, schema, name };
    if (params.get('type')) p.type = params.get('type');
    if (params.has('sig')) p.signature = params.get('sig');
    if (params.get('table')) p.table = params.get('table');
    await api(`${kind}.drop`, p);
    toast.success(t('routines.dropped', { name }));
    invalidate(conn, db);
    const cur = currentRoute();
    if (cur?.name === 'dbObject' && cur.kind === kind && cur.object === name && cur.db === db) navigate(href.db(conn, db, schema));
  } catch (e) { toastError(e); }
}

async function tableAction(conn, action, { db, schema, name }) {
  const drop = action === 'table.drop';
  const ok = await confirmDialog({
    title: drop ? t('db.confirm.dropTitle', { n: 1 }) : t('db.confirm.emptyTitle', { n: 1 }),
    message: drop ? t('db.confirm.dropMessage', { names: name }) : t('db.confirm.emptyMessage', { names: name }),
    danger: true, confirmLabel: drop ? t('common.drop') : t('db.bulk.empty'),
  });
  if (!ok) return;
  try {
    await api(action, { conn, db, schema, tables: [name] });
    toast.success(drop ? t('db.dropped', { n: 1 }) : t('db.emptied', { n: 1 }));
    if (drop) forgetTable(conn, { db, schema, name });
    invalidate(conn, db);
    const cur = currentRoute();
    if (drop && cur?.table === name && cur?.db === db) navigate(href.db(conn, db, schema));
  } catch (e) { toastError(e); }
}
