/**
 * Database overview: tables & views with rows / size / engine / collation / comment, search
 * filter, multi-select bulk actions (empty, drop, export, optimize), create-table entry point,
 * routines & triggers lists.
 */
import { h, setChildren } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { skeleton, errorState, refreshButton } from '../ui/feedback.js';
import { bindMenu } from '../ui/menu.js';
import { t, plural, fmtNumber, fmtBytes } from '../i18n/index.js';
import { href, navigate } from '../router.js';
import { getObjects, invalidate } from '../data.js';
import { recordSizes } from './_insights-record.js';
import { createTableList } from './_database-tables.js';

/** Heading with totals over the base tables. */
function heading({ db, schema }, objects) {
  const tables = (objects.tables || []).filter((x) => x.type !== 'view');
  const totalRows = tables.reduce((s, x) => s + (Number(x.rows) || 0), 0);
  const totalSize = tables.reduce((s, x) => s + (Number(x.data_size) || 0) + (Number(x.index_size) || 0), 0);
  return h('div', { class: 'min-w-0' },
    h('h1', { class: 'flex items-center gap-2 text-xl font-semibold tracking-tight' }, icon('database', 'size-5 text-muted'), h('span', { class: 'truncate', dir: 'auto' }, schema ? `${db}.${schema}` : db)),
    h('p', { class: 'mt-0.5 text-[13px] text-muted' }, `${plural('db.tableCount', tables.length)} · ${t('db.totalRows', { n: fmtNumber(totalRows) })} · ${fmtBytes(totalSize)}`));
}

/** Links to the tools for this database; on phones most of them are in the "more" menu. */
function databaseActions({ conn, db, schema, readOnly }) {
  const tools = [
    { label: t('nav.dbSearch'), icon: 'text-search', href: href.dbSearch(conn, db, schema) },
    { label: t('nav.erd'), icon: 'network', href: href.erd(conn, db, schema) },
    readOnly ? null : { label: t('nav.import'), icon: 'upload', href: href.import(conn, { db, schema }) },
    { label: t('nav.export'), icon: 'download', href: href.export(conn, { db, schema }) },
    { label: t('dbOps.menu'), icon: 'settings', href: href.dbSettings(conn, db, schema) },
    { label: t('diff.compareMenu'), icon: 'git-compare', href: href.diff(conn, db, schema) },
    { label: t('insights.menu'), icon: 'chart-line', href: href.insights(conn, db, schema) },
  ].filter(Boolean);
  const more = h('button', { type: 'button', class: 'btn btn-sm btn-icon sm:hidden', 'aria-label': t('common.more') }, icon('ellipsis'));
  bindMenu(more, () => tools.map((x) => ({ label: x.label, icon: x.icon, onSelect: () => navigate(x.href) })), { align: 'end' });
  return h('div', { class: 'flex flex-wrap gap-2' },
    h('a', { href: href.sql(conn, { db, schema }), class: 'btn btn-sm' }, icon('terminal'), t('nav.sql')),
    tools.map((x) => h('a', { href: x.href, class: 'btn btn-sm max-sm:hidden' }, icon(x.icon), x.label)),
    more,
    readOnly ? null : h('a', { href: href.createTable(conn, db, schema), class: 'btn btn-primary btn-sm' }, icon('plus'), t('db.createTable')));
}

/** Lists of routines, triggers and events (each with "new" buttons), as far as the engine has them. */
function objectSections({ conn, db, schema, caps, readOnly }, objects) {
  const routines = objects.routines || [];
  const overloaded = (r) => r.signature !== undefined && routines.filter((x) => x.name === r.name).length > 1;
  const objHref = (k, name, params) => href.dbObject(conn, db, schema, k, name, params);
  const newBtn = (label, k, params) => (readOnly ? null : h('a', { href: objHref(k, null, params), class: 'btn btn-sm' }, icon('plus'), label));
  const section = (title, items, ic, makeHref, actions = [], meta = () => null) => (items.length || actions.some(Boolean) ? h('section', { class: 'space-y-2' },
    h('div', { class: 'flex flex-wrap items-center gap-2' },
      h('h2', { class: 'me-auto text-[14px] font-semibold' }, title, h('span', { class: 'ms-2 text-xs font-normal text-muted' }, fmtNumber(items.length))),
      ...actions),
    items.length ? h('div', { class: 'card divide-y divide-border' }, items.map((r) => h('a', { href: makeHref(r), class: 'flex items-center gap-3 px-4 py-2.5 text-[13px] hover:bg-surface-2' },
      icon(ic, 'text-muted'), h('span', { class: 'min-w-0 flex-1 truncate font-medium', dir: 'auto' }, overloaded(r) ? r.signature : r.name),
      r.type ? h('span', { class: 'badge' }, String(r.type)) : null,
      meta(r)))) : null) : null);
  const routineHref = (r) => objHref('routine', r.name, { type: String(r.type || '').toLowerCase() || undefined, sig: overloaded(r) ? r.arguments : undefined });
  return [
    caps.routines ? section(t('db.routines'), routines, 'function', routineHref, [newBtn(t('routines.newProcedure'), 'routine', { new: 'procedure' }), newBtn(t('routines.newFunction'), 'routine', { new: 'function' })],
      (r) => (r.returns ? h('span', { class: 'hidden max-w-[12rem] truncate font-mono text-xs text-muted sm:inline', dir: 'ltr' }, r.returns) : null)) : null,
    caps.triggers ? section(t('db.triggers'), objects.triggers || [], 'zap', (r) => objHref('trigger', r.name, { table: r.table }), [newBtn(t('routines.newTrigger'), 'trigger', { new: 1 })],
      (r) => h('span', { class: 'truncate text-xs text-muted', dir: 'auto' }, `${r.timing || ''} ${r.event || ''} · ${r.table}`)) : null,
    caps.events ? section(t('routines.events'), objects.events || [], 'calendar', (r) => objHref('event', r.name), [newBtn(t('routines.newEvent'), 'event', { new: 1 })],
      (r) => h('span', { class: 'flex min-w-0 items-center gap-2 truncate text-xs text-muted', dir: 'ltr' }, r.schedule || '', r.status && !/^enabled?$/i.test(r.status) ? h('span', { class: 'badge badge-warning' }, r.status) : null)) : null,
  ];
}

export default {
  title: (ctx) => ctx.db,

  async render(el, ctx) {
    const { conn, db, schema } = ctx;
    const content = h('div', { class: 'w-full space-y-4 p-4 sm:p-6' }, skeleton({ rows: 8 }));
    el.replaceChildren(h('div', { class: 'min-h-0 flex-1 overflow-auto' }, content));
    const tableList = createTableList(ctx, () => load(true));

    const load = async (force) => {
      try {
        const objects = await getObjects(conn, db, schema, force);
        draw(objects);
        // Growth history for the insights page: at most once a day, off the rendering path.
        const tables = objects.tables;
        setTimeout(() => recordSizes(conn, db, schema, tables, { onlyOncePerDay: true }), 1500);
      } catch (e) {
        setChildren(content, errorState(e, { onRetry: () => load(true) }));
      }
    };

    function draw(objects) {
      setChildren(content,
        h('div', { class: 'flex flex-wrap items-end justify-between gap-3' }, heading(ctx, objects), databaseActions(ctx)),
        h('div', { class: 'flex flex-wrap items-center gap-2' }, tableList.filterInput, h('div', { class: 'flex-1' }),
          refreshButton(() => { invalidate(conn, db); load(true); })),
        tableList.bulkBar,
        tableList.box,
        ...objectSections(ctx, objects));
      tableList.show(objects);
    }

    await load(false);
  },
};
