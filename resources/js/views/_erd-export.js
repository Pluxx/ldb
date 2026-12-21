/**
 * ER diagram as a standalone SVG or PNG file.
 * @module views/_erd-export
 */
import { s, downloadText } from '../ui/dom.js';
import { toast } from '../ui/toast.js';
import { t } from '../i18n/index.js';
import { CSS } from './_erd-diagram.js';

const svgBlob = (text) => new Blob([text], { type: 'image/svg+xml;charset=utf-8' });

/** Serialize the whole diagram with literal colours and without editing / focus helpers. */
function serialize(diagram) {
  const b = diagram.bounds();
  const m = 24;
  const W = Math.ceil(b.w + m * 2);
  const H = Math.ceil(b.h + m * 2);
  const cs = getComputedStyle(document.documentElement);
  const css = CSS.replace(/var\((--[\w-]+)\)/g, (_, v) => cs.getPropertyValue(v).trim() || '#888');
  const out = s('svg', { class: 'erd', width: W, height: H, viewBox: `${b.x - m} ${b.y - m} ${W} ${H}` },
    s('style', {}, css), s('rect', { class: 'erd-bg', x: b.x - m, y: b.y - m, width: W, height: H }), diagram.edgeLayer.cloneNode(true), diagram.tableLayer.cloneNode(true));
  out.querySelectorAll('.is-hl,.is-src,.is-drop').forEach((x) => x.classList.remove('is-hl', 'is-src', 'is-drop'));
  out.querySelectorAll('.erd-hit,.erd-hd,.erd-tmp').forEach((x) => x.remove());
  out.querySelectorAll('[tabindex]').forEach((x) => { x.removeAttribute('tabindex'); x.removeAttribute('role'); x.removeAttribute('aria-haspopup'); });
  return { text: `<?xml version="1.0" encoding="UTF-8"?>\n${new XMLSerializer().serializeToString(out)}`, W, H };
}

export function downloadSvg(diagram, fileBase) {
  downloadText(`${fileBase}.svg`, svgBlob(serialize(diagram).text));
}

/** PNG via a canvas, at up to 2× (at most 8000 px on the longer side). */
export function downloadPng(diagram, fileBase) {
  const { text, W, H } = serialize(diagram);
  const scale = Math.max(0.25, Math.min(2, 8000 / Math.max(W, H)));
  const url = URL.createObjectURL(svgBlob(text));
  const img = new Image();
  const fail = () => { URL.revokeObjectURL(url); toast.error(t('erd.exportFailed')); };
  img.onerror = fail;
  img.onload = () => {
    try {
      const canvas = document.createElement('canvas');
      canvas.width = Math.round(W * scale);
      canvas.height = Math.round(H * scale);
      const c2 = canvas.getContext('2d');
      c2.scale(scale, scale);
      c2.drawImage(img, 0, 0, W, H);
      URL.revokeObjectURL(url);
      canvas.toBlob((blob) => (blob ? downloadText(`${fileBase}.png`, blob) : toast.error(t('erd.exportFailed'))), 'image/png');
    } catch { fail(); }
  };
  img.src = url;
}
