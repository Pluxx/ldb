/**
 * Sidebar: database tree (databases → [schemas →] tables / views / routines), filter box,
 * counts, active highlight, per-item context menus, keyboard tree navigation, resizable on
 * desktop and an off-canvas drawer below the lg breakpoint.
 * @module layout/sidebar
 */
import { h, cls, debounce, on, setChildren } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { bindContextMenu } from '../ui/menu.js';
import { t } from '../i18n/index.js';
import { appStore, bus } from '../store.js';
import { href } from '../router.js';
import { invalidate } from '../data.js';
import { isReadOnly, withoutWrites } from '../session.js';
import { pinnedTables } from '../nav/live.js';
import { createSidebarResizer } from './_sidebar-resizer.js';
import { TreeData, isLoaded } from './_tree-data.js';
import { treeMenu } from './_tree-menu.js';
import { bindTreeKeys, noObjectsRow, rowId, rowsOf, statusRow, treeRow } from './_tree-rows.js';

/** Object groups of a database / schema in display order. */
const objectGroups = (objects) => [
  { id: 'tables', items: (objects.tables || []).filter((x) => x.type !== 'view'), icon: 'table', kind: 'table' },
  { id: 'views', items: [...(objects.views || []), ...(objects.tables || []).filter((x) => x.type === 'view')], icon: 'eye', kind: 'view' },
  { id: 'routines', items: objects.routines || [], icon: 'function', kind: 'routine' },
  { id: 'triggers', items: objects.triggers || [], icon: 'zap', kind: 'trigger', label: t('routines.groupTriggers') },
  { id: 'events', items: objects.events || [], icon: 'calendar', kind: 'event', label: t('routines.groupEvents') },
];

/** Items of a group without duplicates (views may be listed both in tables and views). */
function distinctItems({ kind, items }) {
  // routines: PostgreSQL overloads share a name (one row per signature)
  const keyOf = (x) => (kind === 'routine' ? `${x.type}|${x.name}|${x.arguments ?? ''}` : kind === 'trigger' ? `${x.table}|${x.name}` : x.name);
  const seen = new Set();
  return items.filter((x) => { const k = keyOf(x); if (seen.has(k)) return false; seen.add(k); return true; });
}

/**
 * Create the sidebar.
 * @returns {{el: HTMLElement, resizer: HTMLElement, update: (route: object) => void, destroy: () => void}}
 */
export function createSidebar() {
  const data = new TreeData(() => render());
  let filter = '';
  let route = null;
  const offs = [];

  const filterInput = h('input', {
    type: 'search', class: 'input input-sm ps-8', placeholder: t('sidebar.filter'), 'aria-label': t('sidebar.filter'),
    onInput: debounce(() => { filter = filterInput.value.trim().toLowerCase(); render(); }, 120),
    onKeydown: (e) => { if (e.key === 'ArrowDown') { e.preventDefault(); rowsOf(tree)[0]?.focus(); } },
  });
  const tree = h('ul', { role: 'tree', class: 'flex flex-col gap-px px-2 pb-4', 'aria-label': t('sidebar.databases') });
  const footer = h('div', { class: 'flex items-center gap-1 border-t border-border p-2' });
  const el = h('aside', {
    id: 'sidebar',
    tabindex: '-1',
    class: cls(
      'fixed inset-y-0 start-0 z-50 flex w-[86vw] max-w-[320px] flex-col border-e border-border bg-surface shadow-modal drawer',
      '-translate-x-full rtl:translate-x-full',
      'lg:relative lg:z-auto lg:w-[var(--o-sidebar-w)] lg:max-w-none lg:translate-x-0 lg:shadow-none rtl:lg:translate-x-0',
    ),
    'aria-label': t('sidebar.label'),
  },
  h('div', { class: 'flex items-center gap-1.5 p-2 pt-[max(0.5rem,env(safe-area-inset-top))] lg:pt-2' },
    h('div', { class: 'relative min-w-0 flex-1' },
      icon('search', 'pointer-events-none absolute start-2.5 top-1/2 size-3.5 -translate-y-1/2 text-subtle'),
      filterInput),
    h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon', title: t('sidebar.refresh'), 'aria-label': t('sidebar.refresh'), onClick: () => invalidate(data.conn) }, icon('refresh')),
    h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon lg:hidden', 'aria-label': t('common.close'), onClick: () => appStore.set({ sidebarOpen: false }) }, icon('x'))),
  h('nav', { class: 'min-h-0 flex-1 overflow-auto', 'aria-label': t('sidebar.databases') }, tree),
  footer);

  // ----- drawer behaviour
  const backdrop = h('div', { class: 'drawer-backdrop fixed inset-0 z-40 bg-black/40 lg:hidden', onClick: () => appStore.set({ sidebarOpen: false }) });
  document.body.appendChild(backdrop);
  offs.push(appStore.select('sidebarOpen', (open) => {
    el.classList.toggle('-translate-x-full', !open);
    el.classList.toggle('rtl:translate-x-full', !open);
    el.classList.toggle('translate-x-0', open);
    el.classList.toggle('is-open', open);
    backdrop.classList.toggle('is-open', open);
    // on touch screens focusing the filter would raise the keyboard over the opening drawer
    if (open) setTimeout(() => (window.matchMedia('(pointer: coarse)').matches ? el : filterInput).focus(), 50);
  }));
  offs.push(on(el, 'keydown', (e) => { if (e.key === 'Escape' && appStore.get().sidebarOpen) appStore.set({ sidebarOpen: false }); }));
  offs.push(on(window, 'hashchange', () => { if (appStore.get().sidebarOpen) appStore.set({ sidebarOpen: false }); }));

  const resizer = createSidebarResizer();
  el.appendChild(resizer); // inside the <aside> landmark, pinned to its inline end

  // ----- rendering
  const match = (name) => !filter || String(name).toLowerCase().includes(filter);

  let toggled = null; // key just opened / closed by the user: animated once
  function toggle(key, load) {
    data.toggle(key, load);
    toggled = key.replace(/\|closed$/, '');
    render();
    toggled = null;
  }
  const expandableRow = (o) => treeRow({ ...o, expandable: true, animate: toggled === o.key });

  /** Heading with rows below it; open unless closed by the user (always open while filtering). */
  function groupRow(o) {
    const closedKey = `${o.key}|closed`;
    return expandableRow({ ...o, kind: 'group', open: filter ? true : !data.isExpanded(closedKey), onToggle: () => toggle(closedKey) });
  }

  const inRoute = (db, schema) => route?.db === db && (route.schema ?? '') === (schema ?? '');

  /** Row of a table or view. */
  const tableRow = (o) => treeRow({
    ...o,
    current: inRoute(o.db, o.schema) && route.table === o.name,
    href: href.table(data.conn, o.db, o.schema, o.name, 'browse'),
  });

  /** Row of a routine, trigger or event; `overloaded`: other routines share its name. */
  function objectRow(o, it, overloaded) {
    let params;
    if (o.kind === 'routine') params = { type: String(it.type || '').toLowerCase() || undefined, sig: overloaded ? it.arguments : undefined };
    else if (o.kind === 'trigger') params = { table: it.table };
    return treeRow({
      ...o,
      label: overloaded ? `${it.name}(${it.arguments})` : it.name,
      title: o.kind === 'trigger' ? `${it.timing || ''} ${it.event || ''} · ${it.table}` : (it.comment || it.name),
      current: inRoute(o.db, o.schema) && route.name === 'dbObject' && route.kind === o.kind && route.object === it.name && (!overloaded || route.params?.sig === it.arguments),
      href: href.dbObject(data.conn, o.db, o.schema, o.kind, it.name, params),
    });
  }

  /** Tables, views, routines … of a database or schema. */
  function groupsFor(db, schema, level) {
    const objects = data.objectsOf(db, schema);
    if (!isLoaded(objects)) return [statusRow(objects, level, () => data.retryObjects(db, schema))];
    const out = [];
    for (const g of objectGroups(objects)) {
      const items = distinctItems(g).filter((x) => match(x.name) || match(db));
      if (!items.length && (filter || g.id !== 'tables')) continue;
      out.push(groupRow({
        db, schema, level, key: `g|${db}|${schema ?? ''}|${g.id}`, icon: g.id === 'tables' ? 'layers' : g.icon,
        label: g.label || t(`sidebar.group.${g.id}`), count: items.length,
        children: items.map((it) => {
          const o = { kind: g.kind, db, schema, name: it.name, level: level + 1, icon: g.icon };
          if (g.kind === 'table' || g.kind === 'view') return tableRow({ ...o, label: it.name, title: it.comment || it.name });
          const overloaded = g.kind === 'routine' && it.arguments !== undefined && items.filter((x) => x.name === it.name).length > 1;
          return objectRow(o, it, overloaded);
        }),
      }));
    }
    return out.length ? out : [noObjectsRow(level)];
  }

  /** "Pinned" section for the database of the current route (current server only). */
  function pinnedSection() {
    const { conn, caps } = data;
    const r = route || {};
    if (!conn || !r.db || String(r.conn) !== String(conn)) return null;
    // schema engines: the route's schema, or every schema while the route names none (database page)
    const allSchemas = !!caps.schemas && !r.schema;
    const list = pinnedTables(conn).filter((x) => x.db === r.db && (allSchemas || (x.schema || '') === (caps.schemas ? (r.schema || '') : '')) && match(x.name));
    if (!list.length) return null;
    return groupRow({
      db: r.db, schema: r.schema, level: 1, key: 'pinned', icon: 'pin', label: t('sidebar.pinned'), count: list.length,
      children: list.map((x) => {
        const qualified = x.schema ? `${x.schema}.${x.name}` : x.name;
        return tableRow({ kind: 'table', db: x.db, schema: x.schema, name: x.name, level: 2, icon: 'table', label: allSchemas ? qualified : x.name, title: qualified });
      }),
    });
  }

  function schemaRow(db, schema) {
    const key = `sc|${db}|${schema}`;
    const open = data.isExpanded(key);
    return expandableRow({
      kind: 'schema', db, schema, name: schema, level: 2, key, icon: 'layers', label: schema, open,
      current: route?.db === db && route.schema === schema && !route.table,
      href: href.db(data.conn, db, schema),
      onToggle: () => toggle(key, () => data.ensureObjects(db, schema)),
      children: open ? groupsFor(db, schema, 3) : null,
    });
  }

  function databaseChildren(db) {
    if (!data.caps.schemas) return groupsFor(db, undefined, 2);
    const schemas = data.schemasOf(db);
    if (!Array.isArray(schemas)) return [statusRow(schemas, 1, () => data.retrySchemas(db))];
    return schemas.map((s) => schemaRow(db, s));
  }

  /** Does the filter match an object of the database (as far as loaded; not on schema engines)? */
  function objectMatches(db) {
    if (!filter || data.caps.schemas) return false;
    const objects = data.objectsOf(db);
    return isLoaded(objects) && [objects.tables, objects.views, objects.routines, objects.triggers, objects.events].some((list) => (list || []).some((x) => match(x.name)));
  }

  /** Row of a database, or null when the filter hides it. */
  function databaseRow(d) {
    const childMatch = objectMatches(d.name);
    if (!match(d.name) && !childMatch) return null;
    const key = `db|${d.name}`;
    const open = data.isExpanded(key) || childMatch;
    return expandableRow({
      kind: 'db', db: d.name, name: d.name, level: 1, key, icon: 'database', label: d.name, count: d.tables, open,
      current: route?.db === d.name && !route.table && route.name === 'db',
      href: href.db(data.conn, d.name),
      onToggle: () => toggle(key, () => data.ensureDb(d.name)),
      children: open ? databaseChildren(d.name) : null,
    });
  }

  function render() {
    const focused = document.activeElement?.closest?.('[data-tree-row]');
    const focusedKey = focused ? rowId(focused) : null;
    const { databases } = data;
    tree.replaceChildren();
    if (!data.conn) return;
    if (databases === 'loading' || databases === null) {
      tree.append(...Array.from({ length: 6 }, () => h('li', { role: 'none', class: 'px-2 py-1.5' }, h('div', { class: 'skeleton h-4 w-3/4' }))));
      return;
    }
    if (databases instanceof Error) {
      tree.appendChild(h('li', { role: 'none', class: 'p-3 text-[13px] text-danger' }, databases.message,
        h('button', { type: 'button', class: 'ms-2 underline', onClick: () => data.loadDatabases(true) }, t('common.retry'))));
      return;
    }
    setChildren(tree, pinnedSection(), databases.map(databaseRow));
    if (!tree.children.length) tree.appendChild(h('li', { role: 'none', class: 'p-3 text-[13px] text-muted' }, filter ? t('sidebar.noMatches') : t('sidebar.noDatabases')));
    // keep one row tabbable (roving tabindex)
    const rows = rowsOf(tree);
    const target = (focusedKey && rows.find((x) => rowId(x) === focusedKey)) || rows.find((x) => x.getAttribute('aria-current') === 'page') || rows[0];
    if (target) {
      target.tabIndex = 0;
      if (focusedKey && rowId(target) === focusedKey) target.focus({ preventScroll: true });
    }
  }

  bindTreeKeys(tree, () => filterInput.focus());
  bindContextMenu(tree, (e) => {
    const row = e.target?.closest?.('[data-tree-row]');
    return row ? withoutWrites(treeMenu(row, data), data.conn) : null;
  });

  offs.push(bus.on('pins:changed', (p) => { if (p && String(p.conn) === String(data.conn)) render(); }));
  offs.push(bus.on('data:changed', (p) => { if (p && String(p.conn) === String(data.conn)) data.refresh(p.db); }));

  function renderFooter() {
    const link = (hrefStr, ic, label) => h('a', { href: hrefStr, class: 'btn btn-ghost btn-sm btn-icon', title: label, 'aria-label': label }, icon(ic));
    setChildren(footer,
      link(href.server(data.conn), 'server', t('nav.server')),
      link(href.sql(data.conn), 'terminal', t('nav.sql')),
      isReadOnly(data.conn) ? null : link(href.import(data.conn), 'upload', t('nav.import')),
      link(href.export(data.conn), 'download', t('nav.export')),
      data.caps.status !== false ? link(href.serverTab(data.conn, 'status'), 'gauge', t('nav.status')) : null,
      data.caps.processes ? link(href.serverTab(data.conn, 'processes'), 'activity', t('nav.processes')) : null,
      data.caps.users ? link(href.serverTab(data.conn, 'users'), 'users', t('nav.users')) : null,
    );
  }

  return {
    el,
    backdrop,
    resizer,
    /** Sync with the current route (connection switch, active item, auto-expand). */
    async update(r) {
      route = r;
      if (r.conn !== data.conn) {
        await data.connect(r.conn);
        if (r.conn !== data.conn) return; // switched again meanwhile: that update draws
        renderFooter();
        await data.loadDatabases(false);
        data.loadExpanded();
      }
      if (r.db) data.reveal(r.db, r.schema);
      render();
      requestAnimationFrame(() => tree.querySelector('[aria-current="page"]')?.scrollIntoView({ block: 'nearest' }));
    },
    focusFilter: () => filterInput.focus(),
    destroy() { offs.forEach((f) => f()); backdrop.remove(); },
  };
}
