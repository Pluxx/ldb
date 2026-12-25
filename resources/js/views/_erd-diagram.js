/**
 * The drawn ER diagram: table cards and relation lines as SVG, their placement and routing.
 * Knows nothing about the viewport, input or storage (views/erd.js wires those).
 * @module views/_erd-diagram
 */
import { s } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { t, plural } from '../i18n/index.js';
import { routeAll, routeEdge, pathD, freeSpot } from './_erd-route.js';
import { autoLayout, GAP_Y } from './_erd-layout.js';

/** Height of a card's title bar. */
export const HEAD = 30;
/** Height of a column row. */
export const ROW = 22;
const PAD = 10;
const MIN_W = 168;
const MAX_W = 300;

/* Scoped stylesheet; var() tokens are resolved to literal colours for exports. */
export const CSS = `
.erd{font-family:var(--o-font-sans)}
.erd-bg{fill:var(--o-bg)}
.erd-card{fill:var(--o-surface);stroke:var(--o-border-strong);stroke-width:1}
.erd-head{fill:var(--o-surface-3);stroke-linejoin:round}
.erd-sep{stroke:var(--o-border);stroke-width:1}
.erd-title{font-size:13px;font-weight:600;fill:var(--o-fg)}
.erd-col{font-size:12px;fill:var(--o-fg)}
.erd-pkc{font-weight:600}
.erd-type{font-family:var(--o-font-mono);font-size:11px;fill:var(--o-muted)}
.erd-null{font-family:var(--o-font-mono);font-size:11px;fill:var(--o-warning)}
.erd-more{font-size:12px;fill:var(--o-muted);font-style:italic}
.erd-pk{color:var(--o-warning)}
.erd-fk{color:var(--o-accent)}
.erd-rowbg{fill:transparent}
.erd-r.is-hl .erd-rowbg{fill:var(--o-accent-soft)}
.erd-edge{fill:none;stroke:var(--o-subtle);stroke-width:1.4}
.erd-hit{fill:none;stroke:transparent;stroke-width:14;pointer-events:stroke}
.erd-e{cursor:pointer}
.erd-e:focus{outline:none}
.erd-e:focus-visible .erd-edge{stroke:var(--o-focus);stroke-width:3.2;stroke-dasharray:6 3}
.erd-hd{opacity:0;cursor:crosshair;transition:opacity .3s cubic-bezier(.4,0,.2,1)}
.erd-hh{fill:transparent}
.erd-h{fill:var(--o-surface);stroke:var(--o-accent);stroke-width:1.5}
.erd-t:hover .erd-hd,.erd-t:focus-within .erd-hd,.erd.is-link .erd-hd{opacity:1}
.erd-r.is-drop .erd-rowbg,.erd-r.is-src .erd-rowbg{fill:var(--o-accent-soft)}
.erd-r.is-src .erd-h{fill:var(--o-accent)}
.erd-t.is-drop .erd-card{stroke:var(--o-accent);stroke-width:2;stroke-dasharray:5 3}
.erd-tmp{fill:none;stroke:var(--o-accent);stroke-width:1.6;stroke-dasharray:5 4;pointer-events:none}
.erd-t{cursor:grab}
.erd-btn:focus{outline:none}
.erd-t.is-hl .erd-card{stroke:var(--o-accent);stroke-width:2}
.erd-btn:focus-visible .erd-head{stroke:var(--o-focus);stroke-width:3}
.erd-e.is-hl .erd-edge{stroke:var(--o-accent);stroke-width:2.2}
.erd.is-dim .erd-t:not(.is-hl) .erd-head{fill:var(--o-surface-2)}
.erd.is-dim .erd-t:not(.is-hl) :is(.erd-title,.erd-col,.erd-type){fill:var(--o-subtle)}
.erd.is-dim .erd-e:not(.is-hl) .erd-edge{stroke:var(--o-border-strong);stroke-width:1;stroke-dasharray:3 3}
`;

/** Text measurement through a shared 2D canvas context. */
let mctx = null;
function measure(text, font) {
  if (!mctx) mctx = document.createElement('canvas').getContext('2d');
  mctx.textRendering = 'geometricPrecision'; // as in app.css
  mctx.font = font;
  return mctx.measureText(text).width;
}
function fit(text, font, max) {
  if (measure(text, font) <= max) return text;
  let lo = 0;
  let hi = text.length;
  while (lo < hi) {
    const mid = (lo + hi + 1) >> 1;
    if (measure(`${text.slice(0, mid)}…`, font) <= max) lo = mid; else hi = mid - 1;
  }
  return `${text.slice(0, lo)}…`;
}

/** The web fonts have to be there before the first measurement. */
export const loadCardFonts = () => Promise.all(Object.values(cardFonts()).map((font) => document.fonts.load(font))).catch(() => {});

function cardFonts() {
  const rootCs = getComputedStyle(document.documentElement);
  const sans = rootCs.getPropertyValue('--o-font-sans').trim() || 'sans-serif';
  const mono = rootCs.getPropertyValue('--o-font-mono').trim() || 'monospace';
  return { head: `600 13px ${sans}`, col: `12px ${sans}`, pk: `600 12px ${sans}`, type: `11px ${mono}` };
}

function markerIcon(name, cls, x, y) {
  const ic = icon(name);
  ic.removeAttribute('class');
  for (const [k, v] of Object.entries({ class: cls, x, y, width: 12, height: 12, 'stroke-width': 2.25 })) ic.setAttribute(k, String(v));
  return ic;
}

/** Both ends of a relation as text: ["table.columns", "table.columns"]. */
export const relEnds = (r) => [`${r.from_table}.${r.from_columns.join(', ')}`, `${r.to_table}.${r.to_columns.join(', ')}`];
/** Relation as one line of text, with its constraint name. */
export const relText = (r) => `${relEnds(r).join(' → ')}${r.name ? ` (${r.name})` : ''}`;

/**
 * @typedef {object} ErdNode  a table card
 * @property {{name: string, columns: object[]}} tb  db.erd table
 * @property {number} x
 * @property {number} y
 * @property {number} w
 * @property {number} h
 * @property {Map<string, {i: number, el: SVGElement}>} rows  visible column rows
 * @property {ErdEdge[]} edges
 * @property {SVGElement} g    the card
 * @property {SVGElement} btn  its title bar: the focusable button
 */
/** @typedef {{r: object, from: ErdNode, to: ErdNode, g: SVGElement}} ErdEdge  a drawn relation (r = db.erd relation) */

/**
 * @param {object} o
 * @param {object[]} o.tables  db.erd tables
 * @param {object[]} o.rels    db.erd relations between those tables
 * @param {boolean} o.canFk    draw the column handles for new relations
 * @param {boolean} o.keysOnly show only key columns
 */
export function createDiagram({ tables, rels, canFk, keysOnly }) {
  const fonts = cardFonts();
  const edgeLayer = s('g', { class: 'erd-edges' });
  const tableLayer = s('g', { class: 'erd-tables' });

  const columnSets = (table, columns) => {
    const sets = new Map(tables.map((x) => [x.name, new Set()]));
    rels.forEach((r) => r[columns].forEach((c) => sets.get(r[table]).add(c)));
    return sets;
  };
  const fkCols = columnSets('from_table', 'from_columns');
  const refCols = columnSets('to_table', 'to_columns');

  /** @type {Map<string, ErdNode>} */
  const nodes = new Map(tables.map((tb) => [tb.name, { tb, fk: fkCols.get(tb.name), w: cardWidth(tb), x: 0, y: 0, h: 0, rows: new Map(), edges: [], g: null }]));
  const edges = rels.map(createEdge);

  /* ------------------------------------------------------------------ cards */

  function cardWidth(tb) {
    let w = measure(tb.name, fonts.head) + PAD * 2 + 8;
    for (const c of tb.columns) w = Math.max(w, measure(c.name, c.primary ? fonts.pk : fonts.col) + measure(c.type + (c.nullable ? ' ?' : ''), fonts.type) + PAD * 2 + 28);
    return Math.round(Math.min(MAX_W, Math.max(MIN_W, w)));
  }
  const shown = (n) => (keysOnly ? n.tb.columns.filter((c) => c.primary || n.fk.has(c.name) || refCols.get(n.tb.name).has(c.name)) : n.tb.columns);
  const heightOf = (n) => {
    const vis = shown(n).length;
    return HEAD + vis * ROW + (vis < n.tb.columns.length ? ROW : 0) + 6;
  };

  function buildRow(n, c, i) {
    const avail = n.w - PAD * 2 - 16;
    const y = HEAD + i * ROW;
    const isFk = n.fk.has(c.name);
    const typeText = c.type || '';
    const nameFont = c.primary ? fonts.pk : fonts.col;
    const nullW = c.nullable ? measure(' ?', fonts.type) : 0;
    let tW = measure(typeText, fonts.type);
    const nW = measure(c.name, nameFont);
    let type = typeText;
    if (nW + 10 + tW + nullW > avail) { type = fit(typeText, fonts.type, Math.max(avail - nW - 10 - nullW, avail * 0.38)); tW = measure(type, fonts.type); }
    const name = fit(c.name, nameFont, avail - tW - nullW - 10);
    return s('g', { class: 'erd-r', role: 'listitem', dataset: { col: c.name } },
      s('title', {}, `${c.name} · ${c.type}${c.nullable ? ' · NULL' : ''}${c.primary ? ` · ${t('erd.legend.pk')}` : ''}${isFk ? ` · ${t('erd.legend.fk')}` : ''}`),
      s('rect', { class: 'erd-rowbg', x: 1, y, width: n.w - 2, height: ROW }),
      c.primary ? markerIcon('key-round', 'erd-pk', PAD - 2, y + 5) : isFk ? markerIcon('link', 'erd-fk', PAD - 2, y + 5) : null,
      s('text', { class: c.primary ? 'erd-col erd-pkc' : 'erd-col', x: PAD + 14, y: y + 15 }, name),
      s('text', { class: 'erd-type', x: n.w - PAD - nullW, y: y + 15, 'text-anchor': 'end' }, type),
      c.nullable ? s('text', { class: 'erd-null', x: n.w - PAD, y: y + 15, 'text-anchor': 'end' }, ' ?') : null,
      canFk ? s('g', { class: 'erd-hd' }, s('title', {}, t('erd.linkHandle')), s('rect', { class: 'erd-hh', x: n.w - 12, y: y + ROW / 2 - 12, width: 24, height: 24 }), s('rect', { class: 'erd-h', x: n.w - 4.5, y: y + ROW / 2 - 4.5, width: 9, height: 9, rx: 4.5 })) : null);
  }

  function buildCard(n) {
    const cols = shown(n);
    n.h = heightOf(n);
    n.rows = new Map(cols.map((c, i) => [c.name, { i, el: buildRow(n, c, i) }]));
    const hidden = n.tb.columns.length - cols.length;
    // The title is the button (menu, moving); the columns are a list beside it, so both can be read.
    n.btn = s('g', { class: 'erd-btn', tabindex: '0', role: 'button', 'aria-haspopup': 'menu', 'aria-label': t('erd.tableLabel', { name: n.tb.name }) },
      s('path', { class: 'erd-head', d: `M.5 ${HEAD}V8.5a8 8 0 0 1 8-8H${n.w - 8.5}a8 8 0 0 1 8 8V${HEAD}z` }),
      s('text', { class: 'erd-title', x: PAD, y: 19 }, fit(n.tb.name, fonts.head, n.w - PAD * 2)));
    const g = s('g', { class: 'erd-t', dataset: { name: n.tb.name } },
      s('rect', { class: 'erd-card', x: 0, y: 0, width: n.w, height: n.h, rx: 8 }),
      s('line', { class: 'erd-sep', x1: 0, y1: HEAD, x2: n.w, y2: HEAD }),
      n.btn,
      cols.length ? s('g', { role: 'list', 'aria-label': t('structure.columns') }, [...n.rows.values()].map((row) => row.el)) : null,
      hidden > 0 ? s('text', { class: 'erd-more', x: PAD + 14, y: HEAD + cols.length * ROW + 15 }, plural('erd.hiddenColumns', hidden)) : null);
    g.setAttribute('transform', `translate(${n.x} ${n.y})`);
    if (n.g) n.g.replaceWith(g);
    n.g = g;
    return g;
  }

  /** DOM (= tab) order of the cards follows the layout: left to right, then top to bottom. */
  function sortTabOrder() {
    const f = document.activeElement;
    [...nodes.values()].sort((a, b) => a.x - b.x || a.y - b.y).forEach((n) => tableLayer.appendChild(n.g));
    if (f && tableLayer.contains(f) && document.activeElement !== f) f.focus({ preventScroll: true });
  }

  /* ------------------------------------------------------------------ relations */

  function createEdge(r, i) {
    const from = nodes.get(r.from_table);
    const to = nodes.get(r.to_table);
    const mandatory = r.from_columns.every((c) => from.tb.columns.find((x) => x.name === c)?.nullable === false);
    const hit = s('path', { class: 'erd-hit' });
    const line = s('path', { class: 'erd-edge' });
    const [a, b] = relEnds(r);
    const g = s('g', { class: 'erd-e', dataset: { i }, tabindex: '-1', role: 'button', 'aria-haspopup': 'menu', 'aria-label': t('erd.relationLabel', { from: a, to: b }) },
      s('title', {}, relText(r)), hit, line);
    const e = { r, from, to, mandatory, g, hit, line };
    from.edges.push(e);
    if (to !== from) to.edges.push(e);
    return e;
  }

  /** Vertical centre of a column row (title bar when the column is not shown). */
  const anchorY = (n, col) => {
    const row = n.rows.get(col);
    return n.y + (row ? HEAD + row.i * ROW + ROW / 2 : HEAD / 2);
  };
  const setAnchors = (e) => { e.A = e.from; e.B = e.to; e.ya = anchorY(e.from, e.r.from_columns[0]); e.yb = anchorY(e.to, e.r.to_columns[0]); };

  function paint(e, { pts, sa, sb }) {
    const d = pathD(pts);
    const [xa, ya] = pts[0];
    const [xb, yb] = pts[pts.length - 1];
    e.hit.setAttribute('d', d);
    // crow's foot (many) at the referencing side, bar(s) (one) at the referenced side
    let m = `M${xa + sa * 13} ${ya}L${xa} ${ya - 5}M${xa + sa * 13} ${ya}L${xa} ${ya + 5}M${xa + sa * 15} ${ya - 5}v10`;
    m += `M${xb + sb * 8} ${yb - 5}v10`;
    if (e.mandatory) m += `M${xb + sb * 12} ${yb - 5}v10`;
    e.line.setAttribute('d', d + m);
  }

  /** Full reroute (side choice, spreading, nudging). */
  function routeEdges() {
    cancelAnimationFrame(raf); // its simpler routes would replace these
    raf = 0;
    dirty.forEach(moveCard);
    dirty.clear();
    edges.forEach(setAnchors);
    routeAll([...nodes.values()], edges).forEach((r, i) => paint(edges[i], r));
  }
  let fullTimer = 0;

  /* ------------------------------------------------------------------ moving */

  // rAF-batched: only the moved cards and their edges are rerouted
  const dirty = new Set();
  let raf = 0;
  const moveCard = (n) => n.g.setAttribute('transform', `translate(${n.x} ${n.y})`);
  const flush = () => {
    raf = 0;
    const boxes = [...nodes.values()];
    dirty.forEach((n) => {
      moveCard(n);
      n.edges.forEach((e) => { setAnchors(e); paint(e, routeEdge(boxes, { ...e, sa: 0 })); });
    });
    dirty.clear();
  };

  /* ------------------------------------------------------------------ placement */

  /**
   * Place all cards: at the stored positions, or by the automatic layout when there are none.
   * @param {Record<string, [number, number]>|null} [stored]
   */
  function place(stored) {
    const pos = stored || {};
    const isStored = (name) => Array.isArray(pos[name]);
    const size = new Map([...nodes].map(([name, n]) => [name, { w: n.w, h: heightOf(n) }]));
    const names = [...nodes.keys()];
    if (!names.some(isStored)) {
      const auto = autoLayout(names, rels, size);
      nodes.forEach((n, name) => { [n.x, n.y] = auto.get(name); });
      return;
    }
    const placed = [];
    nodes.forEach((n, name) => {
      if (!isStored(name)) return;
      n.x = Number(pos[name][0]) || 0;
      n.y = Number(pos[name][1]) || 0;
      placed.push({ x: n.x, y: n.y, ...size.get(name) });
    });
    // tables without a stored position (e.g. just created): free spot near their relations
    nodes.forEach((n, name) => {
      if (isStored(name)) return;
      const rel = n.edges.map((e) => (e.from === n ? e.to : e.from)).filter((m) => m !== n && isStored(m.tb.name));
      const target = rel.length ? [rel.reduce((a, m) => a + m.x + m.w / 2, 0) / rel.length, rel.reduce((a, m) => a + m.y + size.get(m.tb.name).h / 2, 0) / rel.length] : null;
      const sz = size.get(name);
      [n.x, n.y] = freeSpot(placed, sz.w, sz.h, target, GAP_Y * 1.5);
      placed.push({ x: n.x, y: n.y, ...sz });
    });
  }

  return {
    edgeLayer, tableLayer, nodes,
    /** Card / relation an event target belongs to (undefined when outside). */
    nodeAt: (target) => nodes.get(target.closest?.('.erd-t')?.dataset.name),
    edgeAt: (target) => edges[Number(target.closest?.('.erd-e')?.dataset.i)],
    anchorY, place, routeEdges, sortTabOrder,
    draw() {
      tableLayer.replaceChildren(...[...nodes.values()].map(buildCard));
      edgeLayer.replaceChildren(...edges.map((e) => e.g));
      sortTabOrder();
      routeEdges();
    },
    get keysOnly() { return keysOnly; },
    /** Takes effect with the next place() / draw(). */
    set keysOnly(v) { keysOnly = v; },
    /** Redraw a card and its relations on the next frame, after its x / y changed. */
    moved(n) { dirty.add(n); if (!raf) raf = requestAnimationFrame(flush); },
    routeLater() { clearTimeout(fullTimer); fullTimer = setTimeout(routeEdges, 160); },
    bounds() {
      let x1 = Infinity; let y1 = Infinity; let x2 = -Infinity; let y2 = -Infinity;
      nodes.forEach((n) => { x1 = Math.min(x1, n.x); y1 = Math.min(y1, n.y); x2 = Math.max(x2, n.x + n.w + 60); y2 = Math.max(y2, n.y + n.h); });
      return { x: x1, y: y1, w: x2 - x1, h: y2 - y1 };
    },
    destroy() { clearTimeout(fullTimer); cancelAnimationFrame(raf); },
  };
}
