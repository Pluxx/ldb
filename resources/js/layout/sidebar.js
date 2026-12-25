/**
 * Sidebar: logo, database tree (databases → [schemas →] tables / views / routines), filter box,
 * counts, active highlight, per-item context menus, keyboard tree navigation. On desktop it is resizable
 * and closes to a rail, below the lg breakpoint it is an off-canvas drawer. Dark in both themes.
 * @module layout/sidebar
 */
import { h, debounce, on, reducedMotion, setChildren } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { logo } from '../ui/logo.js';
import { bindContextMenu } from '../ui/menu.js';
import { t } from '../i18n/index.js';
import { appStore, bus, storage } from '../store.js';
import { href } from '../router.js';
import { invalidate } from '../data.js';
import { isReadOnly, withoutWrites } from '../session.js';
import { pinnedTables } from '../nav/live.js';
import { createSidebarResizer } from './_sidebar-resizer.js';
import { TreeData, treeKey, isLoaded } from './_tree-data.js';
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
  const { version } = appStore.get().auth || {};
  let filter = '';
  let route = null;
  const offs = [];

  const filterInput = h('input', {
    type: 'search', class: 'input input-sm ps-8', placeholder: t('sidebar.filter'), 'aria-label': t('sidebar.filter'),
    onInput: debounce(() => { filter = filterInput.value.trim().toLowerCase(); delete tree.dataset.glide; render(); }, 120),
    onKeydown: (e) => { if (e.key === 'ArrowDown') { e.preventDefault(); rowsOf(tree)[0]?.focus(); } },
  });
  const tree = h('ul', { role: 'tree', class: 'tree flex flex-col gap-0.5 px-2.5 pt-1 pb-4', 'aria-label': t('sidebar.databases') });
  const footer = h('div', { class: 'sidebar-part sidebar-word flex shrink-0 items-center gap-1 border-t border-border p-2' });

  // ----- closed to a rail (wide screens)
  const switchBtn = h('button', { type: 'button', class: 'btn btn-ghost btn-icon is-plain shrink-0 max-lg:hidden', 'aria-label': t('topbar.toggleSidebar'), title: t('topbar.toggleSidebar'), 'aria-controls': 'sidebar', onClick: () => setNarrow(!narrow) });
  const findBtn = h('button', { type: 'button', class: 'sidebar-rail btn btn-ghost btn-icon absolute start-2.5 top-0 max-lg:hidden', 'aria-label': t('sidebar.filter'), title: t('sidebar.filter'), onClick: () => { setNarrow(false); filterInput.focus(); } }, icon('search'));
  let narrow = storage.get('sidebar') === 'narrow';
  function showNarrow() {
    el.classList.toggle('is-narrow', narrow);
    switchBtn.setAttribute('aria-expanded', String(!narrow));
    switchBtn.replaceChildren(icon(narrow ? 'panel-left-open' : 'panel-left-close'));
  }
  function setNarrow(value) {
    narrow = value;
    storage.set('sidebar', narrow ? 'narrow' : 'wide');
    el.classList.toggle('is-moving', !reducedMotion()); // only now: dragging the edge must follow the pointer at once
    showNarrow();
  }

  const el = h('aside', {
    id: 'sidebar',
    tabindex: '-1',
    'data-theme': 'dark',
    class: 'sidebar drawer fixed inset-y-0 start-0 z-50 shrink-0 border-e border-border bg-bg text-fg shadow-modal lg:relative lg:z-auto lg:shadow-none',
    'aria-label': t('sidebar.label'),
    onTransitionend: (e) => { if (e.target === el && e.propertyName === 'width') el.classList.remove('is-moving'); },
  },
  h('div', { class: 'flex h-full flex-col overflow-clip pt-[env(safe-area-inset-top)] lg:pt-0' },
    h('div', { class: 'sidebar-part flex h-14 shrink-0 items-center gap-1.5 px-2.5' },
      switchBtn,
      h('a', { href: '#/', class: 'sidebar-word flex min-w-0 items-center gap-2.5 rounded-md whitespace-nowrap' },
        logo('size-[28px]'),
        h('span', {}, h('span', { class: 'block text-[15px] leading-5 font-semibold tracking-tight' }, 'LDB'),
          version ? h('span', { class: 'block text-xs leading-4 text-subtle', dir: 'ltr' }, `v ${version}`) : null)),
      h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon ms-auto lg:hidden', 'aria-label': t('common.close'), onClick: () => appStore.set({ sidebarOpen: false }) }, icon('x'))),
    h('div', { class: 'relative shrink-0 pb-1.5' },
      findBtn,
      h('div', { class: 'sidebar-part sidebar-word flex items-center gap-1 px-2.5' },
        h('div', { class: 'relative min-w-0 flex-1' },
          icon('search', 'pointer-events-none absolute start-2.5 top-1/2 size-3.5 -translate-y-1/2 text-subtle'),
          filterInput),
        h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon', title: t('sidebar.refresh'), 'aria-label': t('sidebar.refresh'), onClick: () => invalidate(data.conn) }, icon('refresh')))),
    h('nav', { class: 'sidebar-part sidebar-word min-h-0 flex-1 overflow-x-hidden overflow-y-auto', 'aria-label': t('sidebar.databases') }, tree),
    footer));
  showNarrow();

  // ----- drawer behaviour
  const backdrop = h('div', { class: 'drawer-backdrop fixed inset-0 z-40 bg-black/40 lg:hidden', onClick: () => appStore.set({ sidebarOpen: false }) });
  document.body.appendChild(backdrop);
  offs.push(appStore.select('sidebarOpen', (open) => {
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

  let marked = null; // row that has the marker
  let toggled = null; // key just opened / closed by the user: animated, also when its rows arrive a moment later
  let toggledTimer;
  function toggle(key, load) {
    data.toggle(key, load);
    toggled = key.replace(/\|closed$/, '');
    delete tree.dataset.glide;
    render();
    clearTimeout(toggledTimer);
    toggledTimer = setTimeout(() => { toggled = null; }, 300);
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
      key: overloaded ? it.arguments : undefined,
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
        db, schema, level, key: treeKey('g', db, schema, g.id), icon: g.id === 'tables' ? 'layers' : g.icon,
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

  /** A pin is only a name: 'relation' until the objects are loaded, its menu then offers nothing that differs. */
  function kindOf({ db, schema, name }) {
    const objects = data.objectsOf(db, schema);
    const found = isLoaded(objects) && objectGroups(objects).find((g) => ['table', 'view'].includes(g.kind) && g.items.some((x) => x.name === name));
    return found ? found.kind : 'relation';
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
        const kind = kindOf(x);
        return tableRow({ kind, db: x.db, schema: x.schema, name: x.name, level: 2, icon: kind === 'view' ? 'eye' : 'table', label: allSchemas ? qualified : x.name, title: qualified });
      }),
    });
  }

  function schemaRow(db, schema) {
    const key = treeKey('sc', db, schema);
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
    const key = treeKey('db', d.name);
    const open = data.isExpanded(key) || childMatch;
    return expandableRow({
      kind: 'db', db: d.name, name: d.name, level: 1, key, icon: 'database', label: d.name, count: d.tables, open,
      current: route?.db === d.name && !route.schema && !route.table && route.name === 'db',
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
    const current = tree.querySelector('.is-current');
    const currentId = current && rowId(current);
    if (currentId !== marked) { // the marker glides to another row, but not after one that moves
      if (marked && current) tree.dataset.glide = '';
      marked = currentId;
    }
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
        const connected = data.connect(r.conn);
        render(); // the rows of the other connection must not stay: their menus would act on this one
        await connected;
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
