/**
 * Pixel position of the SQL editor's caret (a <textarea> doesn't expose it) and keeping it in view.
 * @module ui/_sqled-caret
 */
import { INDENT } from './_sqled-edits.js';

/**
 * @param {HTMLTextAreaElement} ta
 * @param {HTMLElement} scroll  scroll container around the gutter and the text
 * @param {HTMLElement} gutter
 */
export function createCaret(ta, scroll, gutter) {
  let measureCtx = null;
  function metrics() {
    const cs = getComputedStyle(ta);
    if (!measureCtx) measureCtx = document.createElement('canvas').getContext('2d');
    measureCtx.textRendering = cs.textRendering; // other widths than with 'auto'
    measureCtx.font = `${cs.fontStyle} ${cs.fontWeight} ${cs.fontSize} ${cs.fontFamily}`;
    return { lh: parseFloat(cs.lineHeight) || 20, pt: parseFloat(cs.paddingTop) || 0, pl: parseFloat(cs.paddingLeft) || 0 };
  }

  /** Position (px) relative to the text's top-left, and the line height. */
  function xy(pos = ta.selectionStart) {
    const m = metrics();
    const v = ta.value;
    const lineStart = v.lastIndexOf('\n', pos - 1) + 1;
    let line = 0;
    for (let i = v.indexOf('\n'); i >= 0 && i < pos; i = v.indexOf('\n', i + 1)) line++;
    const prefix = v.slice(lineStart, pos).replace(/\t/g, INDENT);
    const x = m.pl + measureCtx.measureText(prefix).width;
    return { x, y: m.pt + line * m.lh, lh: m.lh };
  }

  return {
    xy,
    scrollIntoView() {
      const { x, y, lh } = xy(ta.selectionEnd);
      const gw = gutter.offsetWidth;
      const viewH = scroll.clientHeight;
      const viewW = scroll.clientWidth - gw;
      if (y < scroll.scrollTop) scroll.scrollTop = y - 4;
      else if (y + lh > scroll.scrollTop + viewH) scroll.scrollTop = y + lh - viewH + 8;
      if (x < scroll.scrollLeft + 16) scroll.scrollLeft = Math.max(0, x - 32);
      else if (x > scroll.scrollLeft + viewW - 16) scroll.scrollLeft = x - viewW + 48;
    },
    inView() {
      const { x, y, lh } = xy();
      return y + lh > scroll.scrollTop && y < scroll.scrollTop + scroll.clientHeight && x > scroll.scrollLeft && x < scroll.scrollLeft + scroll.clientWidth;
    },
  };
}
