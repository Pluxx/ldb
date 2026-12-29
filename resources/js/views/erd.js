/**
 * Database ER diagram (db.erd), rendered as plain SVG without libraries.
 *
 * - table cards (PK / FK / nullable markers, muted types), relations as smooth paths attached
 *   to the exact column rows with crow's-foot ends (many) and bars (one / exactly one)
 * - automatic layout: connected components are layered by FK dependency (referenced tables to
 *   the left), ordered with barycenter sweeps, tall layers wrapped; components are shelf-packed
 * - pan (drag background / one finger), zoom (wheel, pinch, buttons, keyboard), fit to screen
 * - drag tables (positions + viewport persisted per connection/database in localStorage);
 *   only the dragged card and its edges are touched per animation frame
 * - hover / focus highlights connected tables and relations; click / Enter opens a table menu
 * - keyboard: tables are the tab stops (in layout order); R / Shift+R on a table cycles through its
 *   relations (Esc goes back); a visually hidden summary + relation list is the text alternative
 * - find table, "keys only" toggle, export as SVG or PNG (canvas from the serialized SVG)
 * - relations routed orthogonally around the cards (views/_erd-route.js); while dragging only the
 *   moved card's edges are rerouted, everything on drop
 * - editing (writable connections): drag a column handle onto another column / table header (or
 *   "link mode": tap source, tap target) to add a foreign key; relation menu with details, edit,
 *   drop; table menu with add column, rename, drop. All changes go through the SQL review dialog
 *   (views/_table-editor.js, loaded on demand); the diagram reloads keeping card positions.
 * The canvas is always LTR; the toolbar follows the page direction.
 *
 * This file wires the page; drawing and routing: _erd-diagram.js, _erd-layout.js, _erd-route.js;
 * pan / zoom: _erd-viewport.js; pointer and keyboard: _erd-input.js; files: _erd-export.js.
 */
import { h, s } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { openMenu, bindMenu } from '../ui/menu.js';
import { emptyState, errorState, spinner } from '../ui/feedback.js';
import { toast, toastError } from '../ui/toast.js';
import { t, plural } from '../i18n/index.js';
import { api } from '../api.js';
import { storage } from '../store.js';
import { invalidate } from '../data.js';
import { href, navigate } from '../router.js';
import { CSS, createDiagram, loadCardFonts, relEnds, relText } from './_erd-diagram.js';
import { createViewport, clampZoom } from './_erd-viewport.js';
import { createLinkMode, bindPointer, bindKeyboard } from './_erd-input.js';
import { downloadSvg, downloadPng } from './_erd-export.js';

let cleanup = [];
let gen = 0; // render generation: a render that awaited past its destroy() stops there

/** Card positions (once the user moved something) and viewport, kept per connection / database. */
function createLayoutStore(key, diagram, viewport) {
  const saved = storage.get(key, {}) || {};
  let userMoved = !!(saved.pos && Object.keys(saved.pos).length) && !saved.auto;
  let timer = 0;
  const { view } = viewport;
  /** @param {string[]} [renamed]  [old, new] table name */
  const positions = (renamed) => {
    const pos = {};
    diagram.nodes.forEach((n, name) => { pos[renamed && renamed[0] === name ? renamed[1] : name] = [Math.round(n.x), Math.round(n.y)]; });
    return pos;
  };
  return {
    saved,
    get userMoved() { return userMoved; },
    markMoved() { userMoved = true; },
    /** Back to the automatic layout. @returns {object|null} the positions chosen by the user, for place() */
    forgetPositions() {
      const moved = userMoved ? positions() : null;
      userMoved = false;
      return moved;
    },
    /** Store soon (debounced). */
    save() {
      clearTimeout(timer);
      timer = setTimeout(() => storage.set(key, { pos: userMoved ? positions() : undefined, view: { ...view } }), 250);
    },
    /** Store all current positions now, also automatic ones, so they survive a reload of the diagram. */
    saveNow(renamed) {
      clearTimeout(timer);
      storage.set(key, { pos: positions(renamed), auto: !userMoved, view: { ...view } });
    },
    cancel: () => clearTimeout(timer),
  };
}

/** Emphasis of the hovered / focused table or relation, else of the pinned table, with everything connected to it. */
function createHighlight(svg) {
  let pinned = null;  // node
  let hovered = null; // node or edge
  let lit = [];
  function light(nodes, edges) {
    lit.forEach((x) => x.classList.remove('is-hl'));
    lit = [];
    svg.classList.toggle('is-dim', !!nodes);
    if (!nodes) return;
    const add = (x) => { x.classList.add('is-hl'); lit.push(x); };
    nodes.forEach((n) => add(n.g));
    for (const e of edges) {
      add(e.g);
      e.r.from_columns.forEach((c) => { const row = e.from.rows.get(c); if (row) add(row.el); });
      e.r.to_columns.forEach((c) => { const row = e.to.rows.get(c); if (row) add(row.el); });
    }
  }
  function refresh() {
    const item = hovered || pinned;
    if (!item) light(null);
    else if (item.r) light([item.from, item.to], [item]);
    else light(new Set([item, ...item.edges.flatMap((e) => [e.from, e.to])]), item.edges);
  }
  // refresh after every redraw: the cards are new elements then
  return {
    refresh,
    get pinned() { return pinned; },
    pin(n) { pinned = n; refresh(); },
    hover(item) { if (item !== hovered) { hovered = item; refresh(); } },
  };
}

const createTableLink = (ctx) => href.createTable(ctx.conn, ctx.db, ctx.schema);

/** Page skeleton: toolbar (title, counts) and the canvas area. */
function pageShell({ conn, db, schema }) {
  const stats = h('span', { class: 'hidden whitespace-nowrap text-xs text-muted lg:inline' });
  const titleBar = h('div', { class: 'flex min-w-0 items-center gap-2 max-sm:hidden' },
    icon('network', 'text-muted'), h('h1', { class: 'truncate text-[15px] font-semibold', dir: 'auto' }, t('nav.erd')),
    h('a', { href: href.db(conn, db, schema), class: 'truncate text-[13px] text-muted hover:text-fg', dir: 'auto' }, schema ? `${db}.${schema}` : db));
  return {
    stats,
    toolbar: h('div', { class: 'flex flex-wrap items-center gap-1.5 border-b border-border bg-surface px-3 py-2', role: 'toolbar', 'aria-label': t('nav.erd') }, titleBar, stats),
    body: h('div', { class: 'relative min-h-0 flex-1 overflow-hidden bg-bg', dir: 'ltr' }, h('div', { class: 'flex h-full items-center justify-center' }, spinner())),
  };
}

/** Text alternative: counts + key help, and every relation as a list (also read in browse mode). */
function textSummary(id, tables, rels) {
  return h('div', { class: 'sr-only' },
    h('p', { id }, `${t('a11y.erdSummary', { tables: plural('erd.tables', tables.length), relations: plural('erd.relations', rels.length) })} ${t('a11y.erdKeys')}`),
    rels.length ? h('h2', {}, t('a11y.erdRelations')) : null,
    rels.length ? h('ul', {}, rels.map((r) => h('li', {}, relText(r)))) : null);
}

function legend() {
  return h('div', { class: 'pointer-events-none absolute bottom-3 start-3 hidden items-center gap-3 rounded-lg border border-border bg-surface/90 px-2.5 py-1.5 text-xs text-muted shadow-pop sm:flex', dir: 'auto' },
    h('span', { class: 'inline-flex items-center gap-1' }, icon('key-round', 'size-3 text-warning'), t('erd.legend.pk')),
    h('span', { class: 'inline-flex items-center gap-1' }, icon('link', 'size-3 text-fg'), t('erd.legend.fk')),
    h('span', { class: 'inline-flex items-center gap-1' }, h('span', { class: 'font-mono text-warning' }, '?'), t('erd.legend.nullable')));
}

/**
 * Table and relation menus. `actions` are the editing actions of _erd-edit.js.
 * @returns {{tableMenu: (n: object, point: object) => void, relMenu: (e: object, point: object) => void}}
 */
function createMenus({ conn, db, schema, caps = {} }, { canEdit, canFk, actions, onPin, onMove }) {
  const openTable = (name, tab) => navigate(href.table(conn, db, schema, name, tab));
  return {
    tableMenu(n, point) {
      const { name } = n.tb;
      openMenu(point, [
        { header: name },
        { label: t('table.tab.browse'), icon: 'table-2', onSelect: () => openTable(name, 'browse') },
        { label: t('table.tab.structure'), icon: 'columns', onSelect: () => openTable(name, 'structure') },
        { label: t('table.tab.search'), icon: 'text-search', onSelect: () => openTable(name, 'search') },
        { label: t('table.tab.ddl'), icon: 'file-code', onSelect: () => openTable(name, 'ddl') },
        { separator: true },
        { label: t('erd.highlight'), icon: 'network', onSelect: () => onPin(n) },
        { label: t('erd.move'), icon: 'move', onSelect: () => onMove(n) },
        ...(canEdit ? [{ separator: true },
          canFk ? { label: t('erd.addRelation'), icon: 'link', onSelect: () => actions.relate(n) } : null,
          { label: t('erd.addColumn'), icon: 'plus', onSelect: () => actions.addColumn(n) },
          caps.rename_table !== false ? { label: t('erd.renameTable'), icon: 'pencil', onSelect: () => actions.renameTable(n) } : null,
          { label: t('erd.dropTable'), icon: 'trash', danger: true, onSelect: () => actions.dropTable(n) }] : []),
      ].filter(Boolean), { minWidth: 200, label: name });
    },
    relMenu(e, point) {
      const { r } = e;
      const [a, b] = relEnds(r);
      const open = (name) => ({ label: t('erd.openTable', { name }), icon: 'columns', dir: 'auto', onSelect: () => openTable(name, 'structure') });
      openMenu(point, [
        { header: r.name || `${a} → ${b}` },
        { label: t('erd.relationDetails'), icon: 'info', onSelect: () => actions.relDetails(e) },
        open(r.from_table),
        r.to_table !== r.from_table ? open(r.to_table) : null,
        ...(canFk ? [{ separator: true },
          { label: t('erd.relationEdit'), icon: 'pencil', disabled: !r.name, onSelect: () => actions.editRel(e) },
          { label: t('erd.relationDrop'), icon: 'trash', danger: true, disabled: !r.name, onSelect: () => actions.dropRel(e) }] : []),
      ].filter(Boolean), { minWidth: 220, label: t('erd.relationLabel', { from: a, to: b }) });
    },
  };
}

/** "Find table" input: exact name, else prefix, else substring; empty clears the highlight. */
function findBox({ diagram, viewport, highlight }) {
  const listId = `erd-tables-${Math.random().toString(36).slice(2, 8)}`;
  const names = [...diagram.nodes.keys()];
  const input = h('input', {
    type: 'search', class: 'input input-sm w-full', placeholder: t('erd.find'), 'aria-label': t('erd.find'), list: listId, dir: 'auto', enterkeyhint: 'search',
    onChange: () => find(), onKeydown: (e) => { if (e.key === 'Enter') { e.preventDefault(); find(); } },
  });
  function find() {
    const q = input.value.trim().toLowerCase();
    if (!q) { highlight.pin(null); return; }
    const hit = names.find((n) => n.toLowerCase() === q) || names.find((n) => n.toLowerCase().startsWith(q)) || names.find((n) => n.toLowerCase().includes(q));
    if (!hit) { toast.warning(t('erd.notFound', { name: input.value.trim() })); return; }
    const n = diagram.nodes.get(hit);
    viewport.centerOn(n);
    highlight.pin(n);
    n.btn.focus({ preventScroll: true });
  }
  return h('div', { class: 'min-w-[8.5rem] flex-1 sm:max-w-[14rem]' }, input, h('datalist', { id: listId }, names.map((name) => h('option', { value: name }))));
}

/**
 * Toolbar controls right of the title (small screens: most of them in the "more" menu).
 * @returns {HTMLElement[]}
 */
function toolbarControls(ctx, { diagram, viewport, link, highlight, layout }, { canEdit, canFk, zoomLabel }) {
  const redraw = () => { diagram.draw(); highlight.refresh(); link.refresh(); };
  const button = (ic, label, onClick, extra = '') => h('button', { type: 'button', class: `btn btn-sm btn-icon ${extra}`, 'aria-label': label, title: label, onClick }, icon(ic));

  const keysBtn = h('button', { type: 'button', class: 'btn btn-sm max-sm:hidden', 'aria-pressed': String(diagram.keysOnly), title: t('erd.keysOnlyHint'), onClick: () => toggleKeysOnly() }, icon('key-round'), h('span', { class: 'hidden md:inline' }, t('erd.keysOnly')));
  keysBtn.classList.toggle('btn-primary', diagram.keysOnly);
  function toggleKeysOnly() {
    const v = !diagram.keysOnly;
    diagram.keysOnly = v;
    storage.set('erd.keysOnly', v);
    keysBtn.setAttribute('aria-pressed', String(v));
    keysBtn.classList.toggle('btn-primary', v);
    if (!layout.userMoved) diagram.place();
    redraw();
  }

  const zoomOut = () => viewport.zoomBy(1 / 1.25);
  const zoomIn = () => viewport.zoomBy(1.25);
  const placeAll = (positions) => { diagram.place(positions); redraw(); viewport.fit(); };
  const arrange = () => {
    const moved = layout.forgetPositions();
    placeAll();
    if (moved) toast.info(t('erd.arranged'), { action: { label: t('structure.undo'), onClick: () => { layout.markMoved(); placeAll(moved); } } });
  };

  const fileBase = `${ctx.db}${ctx.schema ? `.${ctx.schema}` : ''}-erd`;
  const exportItems = () => [
    { label: t('erd.exportSvg'), icon: 'file-code', onSelect: () => downloadSvg(diagram, fileBase) },
    { label: t('erd.exportPng'), icon: 'file-down', onSelect: () => downloadPng(diagram, fileBase) },
  ];
  const exportBtn = h('button', { type: 'button', class: 'btn btn-sm max-sm:hidden', title: t('erd.export') }, icon('download'), h('span', { class: 'hidden md:inline' }, t('erd.export')));
  bindMenu(exportBtn, exportItems, { align: 'end' });

  // keep current card positions so they survive the round trip through the create-table view
  const keepLayout = () => layout.saveNow();
  const newBtn = canEdit ? h('a', { href: createTableLink(ctx), class: 'btn btn-sm max-sm:hidden', title: t('db.createTable'), onClick: keepLayout }, icon('plus'), h('span', { class: 'hidden lg:inline' }, t('db.createTable'))) : null;

  const moreBtn = h('button', { type: 'button', class: 'btn btn-sm btn-icon sm:hidden', 'aria-label': t('common.more') }, icon('ellipsis'));
  bindMenu(moreBtn, () => [
    ...(canEdit ? [{ label: t('db.createTable'), icon: 'plus', onSelect: () => { keepLayout(); navigate(createTableLink(ctx)); } }, { separator: true }] : []),
    { label: t('erd.keysOnly'), icon: 'key-round', checked: diagram.keysOnly, toggle: true, onSelect: toggleKeysOnly },
    { label: t('erd.zoomIn'), icon: 'zoom-in', onSelect: zoomIn },
    { label: t('erd.zoomOut'), icon: 'zoom-out', onSelect: zoomOut },
    { label: t('erd.arrange'), icon: 'wand', onSelect: arrange },
    { separator: true },
    ...exportItems(),
  ], { align: 'end' });

  return [
    h('div', { class: 'flex-1 max-sm:hidden' }),
    findBox({ diagram, viewport, highlight }),
    canFk ? link.button : null, newBtn, keysBtn,
    h('div', { class: 'flex items-center gap-0.5', role: 'group', 'aria-label': t('erd.zoomLevel') },
      button('zoom-out', t('erd.zoomOut'), zoomOut, 'max-sm:hidden'), zoomLabel, button('zoom-in', t('erd.zoomIn'), zoomIn, 'max-sm:hidden'),
      button('maximize', t('erd.fit'), () => viewport.fit())),
    button('wand', t('erd.arrange'), arrange, 'max-sm:hidden'),
    exportBtn, moreBtn,
  ].filter(Boolean);
}

/** Restore the stored viewport, or fit the diagram as soon as the canvas has a size. */
function initialView(svg, viewport, saved) {
  if (saved && Number.isFinite(saved.k)) {
    viewport.moveTo(Number(saved.tx) || 0, Number(saved.ty) || 0, clampZoom(Number(saved.k)));
    return;
  }
  viewport.moveTo(0, 0, 1);
  let fitted = false;
  const fitOnce = () => {
    if (!fitted && svg.clientWidth && svg.clientHeight) { fitted = true; viewport.fit(true); }
  };
  const ro = new ResizeObserver(fitOnce);
  ro.observe(svg);
  cleanup.push(() => ro.disconnect());
  requestAnimationFrame(fitOnce);
}

export default {
  title: (ctx) => `${t('nav.erd')} · ${ctx.db}`,

  /** @param {{data?: object, focus?: string, link?: boolean}} [opts]  reload after an edit: new db.erd data, table to focus, link mode */
  async render(el, ctx, opts = {}) {
    this.destroy();
    const myGen = gen;
    const { conn, db, schema, caps = {} } = ctx;
    const canEdit = !ctx.readOnly;
    const canFk = canEdit && caps.foreign_keys !== false;
    const base = { conn, db, schema };

    const { toolbar, stats, body } = pageShell(ctx);
    el.replaceChildren(toolbar, body);

    let data;
    try {
      [data] = await Promise.all([opts.data || api('db.erd', base), loadCardFonts()]);
    } catch (e) {
      if (myGen !== gen) return;
      body.replaceChildren(errorState(e, { onRetry: () => this.render(el, ctx) }));
      return;
    }
    if (myGen !== gen) return;
    const tables = data.tables || [];
    const rels = (data.relations || []).filter((r) => tables.some((x) => x.name === r.from_table) && tables.some((x) => x.name === r.to_table));
    stats.textContent = `${plural('erd.tables', tables.length)} · ${plural('erd.relations', rels.length)}`;
    if (!tables.length) {
      body.replaceChildren(emptyState({ icon: 'network', title: t('erd.empty'), actions: !canEdit ? [] : [h('a', { href: createTableLink(ctx), class: 'btn btn-primary btn-sm' }, icon('plus'), t('db.createTable'))] }));
      return;
    }

    const diagram = createDiagram({ tables, rels, canFk, keysOnly: !!storage.get('erd.keysOnly', false) });
    const layer = s('g', {}, diagram.edgeLayer, diagram.tableLayer);
    const summaryId = `erd-sum-${Date.now().toString(36)}`;
    const svg = s('svg', {
      class: 'erd absolute inset-0 block size-full touch-none select-none focus-visible:-outline-offset-2', tabindex: '0', role: 'application',
      'aria-label': t('erd.canvasLabel', { db }), 'aria-describedby': summaryId,
    }, s('style', {}, CSS), layer);
    const zoomLabel = h('span', { class: 'w-11 text-center text-xs tabular-nums text-muted max-sm:hidden', 'aria-live': 'polite', title: t('erd.zoomLevel') });

    const viewport = createViewport({ svg, layer, zoomLabel, bounds: diagram.bounds, onChange: () => layout.save() });
    const layout = createLayoutStore(`erd.${conn}.${db}${schema ? `@${schema}` : ''}`, diagram, viewport);
    const highlight = createHighlight(svg);
    cleanup.push(layout.cancel, diagram.destroy);

    /** After an edit: reload db.erd and redraw, keeping card positions (renamed: [old, new]) and the viewport. */
    const done = async (msg, focus, renamed) => {
      toast.success(msg);
      invalidate(conn, db);
      const next = await api('db.erd', base);
      if (!svg.isConnected) return;
      layout.saveNow(renamed);
      await this.render(el, ctx, { data: next, focus, link: link.on });
    };
    // editing actions and the table editor are loaded on demand
    const editCtx = { base, caps, nodes: diagram.nodes, rels, done };
    const actions = Object.fromEntries(['relate', 'editRel', 'dropRel', 'relDetails', 'addColumn', 'renameTable', 'dropTable'].map((name) => (
      [name, (...args) => import('./_erd-edit.js').then((m) => m[name](editCtx, ...args)).catch((e) => toastError(e))])));

    const link = createLinkMode({ svg, relate: actions.relate });
    const parts = {
      svg, layer, diagram, viewport, link, highlight, layout, relate: actions.relate,
      ...createMenus(ctx, { canEdit, canFk, actions, onPin: highlight.pin, onMove: link.startMove }),
    };
    bindPointer(parts);
    bindKeyboard(parts);
    body.replaceChildren(svg, legend(), textSummary(summaryId, tables, rels), link.hint);
    toolbar.append(...toolbarControls(ctx, parts, { canEdit, canFk, zoomLabel }));

    // ----- first paint
    diagram.place(layout.saved.pos);
    diagram.draw();
    highlight.refresh();
    initialView(svg, viewport, layout.saved.view);
    if (opts.link) link.set(true);
    if (opts.focus && diagram.nodes.has(opts.focus)) diagram.nodes.get(opts.focus).btn.focus({ preventScroll: true });
  },

  destroy() {
    gen++;
    cleanup.forEach((fn) => { try { fn(); } catch { /* ignore */ } });
    cleanup = [];
  },
};
