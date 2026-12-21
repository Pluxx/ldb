/**
 * Pan / zoom state of the ER diagram.
 * @module views/_erd-viewport
 */

const ZMIN = 0.1;
const ZMAX = 2.5;

export const clampZoom = (k) => Math.min(ZMAX, Math.max(ZMIN, k));

/**
 * @param {object} o
 * @param {SVGSVGElement} o.svg
 * @param {SVGGElement} o.layer        gets the transform
 * @param {HTMLElement} o.zoomLabel    shows the zoom in percent
 * @param {() => {x: number, y: number, w: number, h: number}} o.bounds  extent of the diagram
 * @param {() => void} o.onChange      after zoomAt / fit / centerOn (not after moveTo, which runs per pointer move)
 */
export function createViewport({ svg, layer, zoomLabel, bounds, onChange }) {
  const view = { tx: 0, ty: 0, k: 1 };

  function moveTo(tx, ty, k = view.k) {
    view.tx = tx;
    view.ty = ty;
    view.k = k;
    layer.setAttribute('transform', `translate(${view.tx} ${view.ty}) scale(${view.k})`);
    zoomLabel.textContent = `${Math.round(view.k * 100)}%`;
  }

  /** Zoom, keeping the diagram point under (px, py) in place. */
  function zoomAt(px, py, zoom) {
    const k = clampZoom(zoom);
    const wx = (px - view.tx) / view.k;
    const wy = (py - view.ty) / view.k;
    moveTo(px - wx * k, py - wy * k, k);
    onChange();
  }

  return {
    /** @type {{tx: number, ty: number, k: number}} read only */
    view,
    moveTo, zoomAt,
    zoomBy(factor) {
      const r = svg.getBoundingClientRect();
      zoomAt(r.width / 2, r.height / 2, view.k * factor);
    },
    /** Fit the diagram into the viewport. `readable`: on phones never zoom out below a legible
     *  scale on first paint — start at the top-start corner and let the user pan instead. */
    fit(readable = false) {
      const r = svg.getBoundingClientRect();
      if (!r.width || !r.height) return;
      const b = bounds();
      const m = r.width < 640 ? 16 : 40;
      const k = clampZoom(Math.min((r.width - m * 2) / b.w, (r.height - m * 2) / b.h, 1.1));
      const minReadable = 0.55;
      if (readable && r.width < 640 && k < minReadable) {
        const rtl = document.documentElement.dir === 'rtl';
        moveTo(rtl ? r.width - m - (b.x + b.w) * minReadable : m - b.x * minReadable, m - b.y * minReadable, minReadable);
      } else {
        moveTo((r.width - b.w * k) / 2 - b.x * k, (r.height - b.h * k) / 2 - b.y * k, k);
      }
      onChange();
    },
    /** Centre a card, zooming in to at most 100%. */
    centerOn(n) {
      const r = svg.getBoundingClientRect();
      const k = Math.max(view.k, Math.min(1, r.width / (n.w + 80)));
      moveTo(r.width / 2 - (n.x + n.w / 2) * k, r.height / 2 - (n.y + n.h / 2) * k, k);
      onChange();
    },
  };
}
