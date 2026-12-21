/**
 * Automatic ER diagram layout (pure): connected components are layered by FK dependency, ordered
 * with barycenter sweeps, tall layers wrapped, and the components shelf-packed.
 * @module views/_erd-layout
 */

const GAP_X = 96;
export const GAP_Y = 32;

/** @typedef {Map<string, {w: number, h: number}>} Sizes */
/** @typedef {Map<string, Set<string>>} Graph */

/**
 * @param {string[]} names
 * @param {{from_table: string, to_table: string}[]} rels
 * @param {Sizes} size
 * @returns {Map<string, [number, number]>}
 */
export function autoLayout(names, rels, size) {
  const { parents, adj } = buildGraph(names, rels);
  const blocks = components(names, adj).map((comp) => {
    const layers = layerByDependency(comp, parents);
    orderLayers(layers, adj);
    return { n: comp.length, ...placeColumns(wrapLayers(layers, comp, size), adj, size) };
  });
  return packShelves(blocks);
}

/** @returns {{parents: Graph, adj: Graph}} referenced tables / neighbours of each table (no self references) */
function buildGraph(names, rels) {
  const parents = new Map(names.map((n) => [n, new Set()]));
  const adj = new Map(names.map((n) => [n, new Set()]));
  for (const r of rels) {
    if (r.from_table === r.to_table || !adj.has(r.from_table) || !adj.has(r.to_table)) continue;
    parents.get(r.from_table).add(r.to_table);
    adj.get(r.from_table).add(r.to_table);
    adj.get(r.to_table).add(r.from_table);
  }
  return { parents, adj };
}

/** Connected components, as lists of table names. */
function components(names, adj) {
  const comps = [];
  const seen = new Set();
  for (const n of names) {
    if (seen.has(n)) continue;
    const stack = [n];
    const c = [];
    seen.add(n);
    while (stack.length) {
      const x = stack.pop();
      c.push(x);
      for (const y of adj.get(x)) if (!seen.has(y)) { seen.add(y); stack.push(y); }
    }
    comps.push(c);
  }
  return comps;
}

/** Layer = longest path to a referenced root (cycle-safe). */
function layerByDependency(comp, parents) {
  const layer = new Map();
  const visiting = new Set();
  const depth = (n) => {
    if (layer.has(n)) return layer.get(n);
    if (visiting.has(n)) return 0;
    visiting.add(n);
    let d = 0;
    for (const p of parents.get(n)) d = Math.max(d, depth(p) + 1);
    visiting.delete(n);
    layer.set(n, d);
    return d;
  };
  comp.forEach(depth);
  const layers = [];
  for (const n of [...comp].sort()) (layers[layer.get(n)] ||= []).push(n);
  for (let i = 0; i < layers.length; i++) layers[i] ||= [];
  return layers;
}

/** Barycenter ordering sweeps: sorts each layer in place to follow its neighbour layers. */
function orderLayers(layers, adj) {
  const bary = (layerArr, ref) => {
    const idx = new Map(ref.map((n, i) => [n, i]));
    const cur = new Map(layerArr.map((n, i) => [n, i]));
    const val = (n) => {
      const ns = [...adj.get(n)].filter((x) => idx.has(x));
      return ns.length ? ns.reduce((a, x) => a + idx.get(x), 0) / ns.length : cur.get(n);
    };
    const v = new Map(layerArr.map((n) => [n, val(n)]));
    layerArr.sort((a, b) => v.get(a) - v.get(b) || cur.get(a) - cur.get(b));
  };
  for (let it = 0; it < 4; it++) {
    for (let d = 1; d < layers.length; d++) bary(layers[d], layers[d - 1]);
    for (let d = layers.length - 2; d >= 0; d--) bary(layers[d], layers[d + 1]);
  }
}

/** Wrap tall layers into several columns. */
function wrapLayers(layers, comp, size) {
  const area = comp.reduce((a, n) => a + (size.get(n).w + GAP_X) * (size.get(n).h + GAP_Y), 0);
  const maxH = Math.max(640, Math.sqrt(area) * 1.1);
  const cols = [];
  for (const layerArr of layers) {
    let col = [];
    let hgt = 0;
    for (const n of layerArr) {
      const hh = size.get(n).h;
      if (col.length && hgt + hh > maxH) { cols.push(col); col = []; hgt = 0; }
      col.push(n);
      hgt += hh + GAP_Y;
    }
    if (col.length) cols.push(col);
  }
  return cols;
}

/**
 * Vertical placement: align each card with its already placed neighbours, then push down to
 * resolve overlaps (keeps relation lines short and mostly horizontal).
 * @returns {{w: number, h: number, pos: Map<string, [number, number]>}}
 */
function placeColumns(cols, adj, size) {
  const pos = new Map();
  let x = 0;
  for (const col of cols) {
    let w = 0;
    let bottom = -Infinity;
    for (const n of col) {
      const { h: hh } = size.get(n);
      const ns = [...adj.get(n)].filter((m) => pos.has(m));
      const want = ns.length ? ns.reduce((a, m) => a + pos.get(m)[1] + size.get(m).h / 2, 0) / ns.length - hh / 2 : 0;
      const y = Math.max(want, bottom + GAP_Y);
      pos.set(n, [x, y]);
      bottom = y + hh;
      w = Math.max(w, size.get(n).w);
    }
    x += w + GAP_X;
  }
  const minY = Math.min(...[...pos.values()].map((p) => p[1]));
  let H = 0;
  pos.forEach((p, n) => { p[1] -= minY; H = Math.max(H, p[1] + size.get(n).h); });
  return { w: x - GAP_X, h: H, pos };
}

/** Shelf-pack components: big ones first, single tables last (by height). */
function packShelves(blocks) {
  blocks.sort((a, b) => (b.n > 1) - (a.n > 1) || b.n - a.n || b.h - a.h);
  const total = blocks.reduce((a, b) => a + (b.w + GAP_X) * (b.h + GAP_Y * 2), 0);
  const maxW = Math.max(Math.sqrt(total * 1.9), ...blocks.map((b) => b.w));
  const out = new Map();
  let x = 0;
  let y = 0;
  let shelf = 0;
  for (const b of blocks) {
    if (x > 0 && x + b.w > maxW) { x = 0; y += shelf + GAP_Y * 2; shelf = 0; }
    for (const [n, [px, py]] of b.pos) out.set(n, [Math.round(x + px), Math.round(y + py)]);
    x += b.w + GAP_X;
    shelf = Math.max(shelf, b.h);
  }
  return out;
}
