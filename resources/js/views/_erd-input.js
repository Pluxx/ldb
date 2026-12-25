/**
 * Pointer and keyboard input of the ER diagram: pan, pinch, wheel zoom, dragging tables, drawing
 * relations (column handle or link mode), keyboard navigation.
 * @module views/_erd-input
 */
import { h, s } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { announce } from '../ui/toast.js';
import { t } from '../i18n/index.js';
import { HEAD, ROW } from './_erd-diagram.js';
import { clampZoom } from './_erd-viewport.js';

/** Rows drawn smaller than this (px) are hard to hit with a finger (WCAG 2.5.8). */
const MIN_TOUCH_ROW = 24;

/**
 * Link mode, the touch / click / keyboard alternative to dragging a handle: pick the source column,
 * then the target. A single tap on a handle also picks a source while the mode is off.
 * @param {object} o
 * @param {SVGSVGElement} o.svg
 * @param {(from: object, fromCol: string|null, to: object, toCol: string|null) => void} o.relate
 */
export function createLinkMode({ svg, relate }) {
  let on = false;
  let source = null; // {n, col}
  let moving = null; // table waiting for its new place
  const hint = h('div', { class: 'pointer-events-none absolute inset-x-0 top-3 mx-auto popover w-fit max-w-[calc(100%-2rem)] px-3 py-1.5 text-[12.5px]', role: 'status', hidden: true, dir: 'auto' });
  const button = h('button', { type: 'button', class: 'btn btn-sm', 'aria-pressed': 'false', title: t('erd.linkModeHint'), onClick: () => set(!on) }, icon('link'), h('span', { class: 'hidden md:inline' }, t('erd.linkMode')));

  const markSource = (marked) => source?.n.rows.get(source.col)?.el.classList.toggle('is-src', marked);
  function setSource(v) {
    markSource(false);
    source = v;
    markSource(true);
    hint.hidden = !on && !v;
    hint.textContent = t(v ? 'erd.linkPickTarget' : 'erd.linkPickSource');
  }
  function set(v) {
    on = v;
    moving = null;
    svg.classList.toggle('is-link', v);
    button.setAttribute('aria-pressed', String(v));
    button.classList.toggle('btn-primary', v);
    setSource(null);
  }
  function takeSource() {
    const src = source;
    setSource(null);
    return src;
  }

  return {
    hint, button, set,
    get on() { return on; },
    /** The mode is on, or a source is picked. */
    get active() { return on || !!source || !!moving; },
    /** Table picked with "Move": the next click on the canvas places it (the alternative to dragging). */
    get moving() { return moving; },
    startMove(n) {
      set(false);
      moving = n;
      hint.hidden = false;
      hint.textContent = t('erd.movePick');
    },
    get hasSource() { return !!source; },
    clearSource: () => setSource(null),
    /** The cards were redrawn: mark the picked column again. */
    refresh: () => markSource(true),
    /** Pointer: pick a column (or, as target, a whole table). */
    tap(n, col) {
      if (!source) { if (col) setSource({ n, col }); return; }
      const src = takeSource();
      if (src.n !== n || src.col !== col) relate(src.n, src.col, n, col || null);
    },
    /** Keyboard: Enter on the source table, then on the target table. */
    pickTable(n) {
      if (!source) { setSource({ n, col: null }); return; }
      const src = takeSource();
      relate(src.n, src.col, n, null);
    },
  };
}

/**
 * The parts of the view that input acts on.
 * @typedef {object} ErdParts
 * @property {SVGSVGElement} svg
 * @property {SVGGElement} layer      transformed layer (diagram coordinates)
 * @property {ReturnType<import('./_erd-diagram.js').createDiagram>} diagram
 * @property {ReturnType<import('./_erd-viewport.js').createViewport>} viewport
 * @property {ReturnType<typeof createLinkMode>} link
 * @property {{pinned: object|null, pin: (n: object|null) => void, hover: (item: object|null) => void}} highlight
 * @property {{markMoved: () => void, save: () => void}} layout  stored card positions + viewport
 * @property {(from: object, fromCol: string|null, to: object, toCol: string|null) => void} relate
 * @property {(n: object, point: {x: number, y: number}) => void} tableMenu
 * @property {(e: object, point: {x: number, y: number}) => void} relMenu
 */

/**
 * Pointer gestures. A gesture has move() (called once the pointer travelled a few pixels), drop()
 * after moving, tap() otherwise. When it is cancelled or turns into a pinch, interrupt() runs
 * instead; cleanup() runs in every case. `focus` gets the keyboard focus when the gesture starts.
 * @param {ErdParts} parts
 */
export function bindPointer({ svg, layer, diagram, viewport, link, highlight, layout, tableMenu, relMenu, relate }) {
  const { view } = viewport;
  const pointers = new Map();
  let gesture = null;
  const itemAt = (target) => diagram.nodeAt(target) || diagram.edgeAt(target) || null;
  const rowsTooSmall = (point) => point.touch && ROW * view.k < MIN_TOUCH_ROW - 0.5;
  const local = (e) => { const r = svg.getBoundingClientRect(); return [e.clientX - r.left, e.clientY - r.top]; };

  /** Card / column under a viewport point (pointer capture retargets events to the svg). */
  function dropTarget(e) {
    const at = document.elementFromPoint(e.clientX, e.clientY);
    const tg = at?.closest?.('.erd-t');
    if (!tg || !svg.contains(tg)) return null;
    const row = at.closest('.erd-r');
    return { n: diagram.nodeAt(tg), col: row?.dataset.col || null, el: row || tg };
  }

  function linkGesture(n, col) {
    let line = null;
    let over = null;
    return {
      move(dx, dy, e) {
        if (!line) { line = s('path', { class: 'erd-tmp' }); layer.appendChild(line); svg.classList.add('is-link'); }
        const [px, py] = local(e);
        line.setAttribute('d', `M${n.x + n.w} ${diagram.anchorY(n, col)}L${(px - view.tx) / view.k} ${(py - view.ty) / view.k}`);
        const next = dropTarget(e);
        if (next?.el !== over?.el) { over?.el.classList.remove('is-drop'); next?.el.classList.add('is-drop'); over = next; }
      },
      cleanup() {
        line?.remove();
        over?.el.classList.remove('is-drop');
        svg.classList.toggle('is-link', link.on);
      },
      tap() { link.tap(n, col); },
      drop(e) {
        const target = dropTarget(e);
        if (target && (target.n !== n || target.col !== col)) relate(n, col, target.n, target.col);
      },
    };
  }

  function keepPosition() {
    layout.markMoved();
    layout.save();
    diagram.routeEdges();
    diagram.sortTabOrder();
  }

  function dragGesture(n, col) {
    const ox = n.x;
    const oy = n.y;
    return {
      focus: n.btn,
      move(dx, dy) {
        n.x = Math.round(ox + dx / view.k);
        n.y = Math.round(oy + dy / view.k);
        diagram.moved(n);
      },
      interrupt() { if (this.moved) keepPosition(); },
      tap(point) {
        if (!link.active) { tableMenu(n, point); return; }
        if (rowsTooSmall(point)) { // the next tap picks the column
          const r = svg.getBoundingClientRect();
          viewport.zoomAt(point.x - r.left, point.y - r.top, MIN_TOUCH_ROW / ROW);
          return;
        }
        link.tap(n, col);
      },
      drop: keepPosition,
    };
  }

  function panGesture(edge) {
    const { tx, ty } = view;
    return {
      focus: svg,
      move(dx, dy) { viewport.moveTo(tx + dx, ty + dy); },
      tap(point) {
        if (edge) relMenu(edge, point);
        else if (link.hasSource) link.clearSource();
        else if (highlight.pinned) highlight.pin(null);
      },
      interrupt() { if (this.moved) layout.save(); },
      drop() { layout.save(); },
    };
  }

  /** Two fingers: zoom and pan at once (no tap / drop; ends when a finger is lifted). */
  function pinchGesture() {
    const { tx, ty, k: k0 } = view;
    const measure = () => {
      const [a, b] = [...pointers.values()];
      return { d: Math.hypot(a.x - b.x, a.y - b.y), mx: (a.x + b.x) / 2, my: (a.y + b.y) / 2 };
    };
    const start = measure();
    const d0 = start.d || 1;
    return {
      pinch: true,
      move() {
        const { d, mx, my } = measure();
        const r = svg.getBoundingClientRect();
        const k = clampZoom(k0 * (d / d0));
        const wx = (start.mx - r.left - tx) / k0;
        const wy = (start.my - r.top - ty) / k0;
        viewport.moveTo(mx - r.left - wx * k, my - r.top - wy * k, k);
      },
    };
  }

  /** Place the table picked with "Move" at the clicked point; dragging still pans. */
  function placeGesture(n) {
    return {
      ...panGesture(null),
      tap(point) {
        const r = svg.getBoundingClientRect();
        n.x = Math.round((point.x - r.left - view.tx) / view.k);
        n.y = Math.round((point.y - r.top - view.ty) / view.k);
        diagram.moved(n);
        keepPosition();
        link.set(false);
        n.btn.focus({ preventScroll: true });
      },
    };
  }

  function gestureFor(e) {
    if (link.moving) return placeGesture(link.moving);
    const n = diagram.nodeAt(e.target);
    const col = n && e.target.closest('.erd-r')?.dataset.col;
    if (n && e.target.closest('.erd-hd')) return linkGesture(n, col);
    if (n) {
      diagram.tableLayer.appendChild(n.g); // bring to front
      return dragGesture(n, col);
    }
    return panGesture(diagram.edgeAt(e.target));
  }

  svg.addEventListener('pointerdown', (e) => {
    if (e.pointerType === 'mouse' && e.button !== 0) return;
    pointers.set(e.pointerId, { x: e.clientX, y: e.clientY });
    try { svg.setPointerCapture(e.pointerId); } catch { /* ignore */ }
    if (pointers.size === 2) {
      gesture?.interrupt?.();
      gesture?.cleanup?.();
      gesture = pinchGesture();
      return;
    }
    if (pointers.size > 2) return;
    gesture = Object.assign(gestureFor(e), { sx: e.clientX, sy: e.clientY, moved: false });
    gesture.focus?.focus({ preventScroll: true });
  });

  svg.addEventListener('pointermove', (e) => {
    if (!pointers.has(e.pointerId)) {
      if (!gesture) highlight.hover(itemAt(e.target));
      return;
    }
    pointers.set(e.pointerId, { x: e.clientX, y: e.clientY });
    if (!gesture) return;
    if (gesture.pinch) {
      if (pointers.size >= 2) gesture.move();
      return;
    }
    const dx = e.clientX - gesture.sx;
    const dy = e.clientY - gesture.sy;
    if (!gesture.moved && Math.hypot(dx, dy) < 4) return;
    gesture.moved = true;
    gesture.move(dx, dy, e);
  });

  const endPointer = (e) => {
    if (!pointers.delete(e.pointerId)) return;
    const g = gesture;
    if (!g) return;
    if (g.pinch) { if (pointers.size < 2) { gesture = null; layout.save(); } return; }
    gesture = null;
    g.cleanup?.();
    if (e.type === 'pointercancel') { g.interrupt?.(); return; }
    if (g.moved) g.drop(e); else g.tap({ x: e.clientX, y: e.clientY, touch: e.pointerType === 'touch' });
  };
  svg.addEventListener('pointerup', endPointer);
  svg.addEventListener('pointercancel', endPointer);
  svg.addEventListener('pointerleave', (e) => { if (e.pointerType === 'mouse') highlight.hover(null); });
  svg.addEventListener('wheel', (e) => {
    e.preventDefault();
    const [px, py] = local(e);
    const delta = e.deltaMode === 1 ? e.deltaY * 16 : e.deltaY;
    viewport.zoomAt(px, py, view.k * Math.exp(-delta * (e.ctrlKey ? 0.01 : 0.0018)));
  }, { passive: false });
  svg.addEventListener('focusin', (e) => {
    const item = itemAt(e.target);
    if (!gesture && item) highlight.hover(item);
  });
  svg.addEventListener('focusout', () => highlight.hover(null));
}

const ARROWS = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] };

/**
 * Keyboard: tables are the tab stops; R cycles through relations, Enter opens the menu, arrows move
 * the focused table or pan, + / - / 0 zoom.
 * @param {ErdParts} parts
 */
export function bindKeyboard({ svg, diagram, viewport, link, highlight, layout, tableMenu, relMenu }) {
  let relOrigin = null; // table whose relations are being cycled

  /** Focus the next relation of the focused table (or of the table we came from). */
  function cycleRelations(n, edge, back) {
    const origin = n || relOrigin;
    const list = origin?.edges || [];
    if (!list.length) { announce(t('a11y.erdNoRelations', { name: origin?.tb.name || '' })); return; }
    const cur = edge ? list.indexOf(edge) : back ? 0 : -1; // from the table: the last or the first one
    const next = list[(cur + (back ? -1 : 1) + list.length) % list.length];
    relOrigin = origin;
    next.g.focus({ preventScroll: true });
  }

  function activate(n, edge) {
    if (n && link.on) { link.pickTable(n); return; }
    const r = (n || edge).g.getBoundingClientRect();
    if (n) tableMenu(n, { x: r.left + 12, y: r.top + HEAD * viewport.view.k });
    else relMenu(edge, { x: r.left + r.width / 2, y: r.top + r.height / 2 });
  }

  function arrow(n, [ax, ay], step) {
    if (n) {
      n.x += ax * step;
      n.y += ay * step;
      layout.markMoved();
      diagram.moved(n);
      layout.save();
      diagram.routeLater();
    } else {
      const { tx, ty } = viewport.view;
      viewport.moveTo(tx - ax * step * 3, ty - ay * step * 3);
      layout.save();
    }
  }

  function escape(e, edge) {
    if (edge && relOrigin) {
      e.preventDefault();
      relOrigin.btn.focus({ preventScroll: true });
    } else if (link.active) link.set(false);
    else if (highlight.pinned) highlight.pin(null);
  }

  const zoomKeys = {
    '+': () => viewport.zoomBy(1.2),
    '=': () => viewport.zoomBy(1.2),
    '-': () => viewport.zoomBy(1 / 1.2),
    0: () => viewport.fit(),
  };

  svg.addEventListener('keydown', (e) => {
    const n = diagram.nodeAt(e.target);
    const edge = diagram.edgeAt(e.target);
    const onItem = !!(n || edge);
    if ((e.key === 'r' || e.key === 'R') && !e.ctrlKey && !e.metaKey && !e.altKey && onItem) {
      e.preventDefault();
      cycleRelations(n, edge, e.shiftKey);
    } else if ((e.key === 'Enter' || e.key === ' ') && onItem) {
      e.preventDefault();
      activate(n, edge);
    } else if (e.key === 'Escape') {
      escape(e, edge);
    } else if (ARROWS[e.key]) {
      e.preventDefault();
      arrow(n, ARROWS[e.key], e.shiftKey ? 48 : 12);
    } else if (zoomKeys[e.key]) {
      e.preventDefault();
      zoomKeys[e.key]();
    }
  });
}
