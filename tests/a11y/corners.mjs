/**
 * Runs in the page: visible elements (and pseudo-elements) whose corners are not from the design scale (DESIGN.md):
 * square, 4, 6, 7, 8, 10 or 12 px, or fully round.
 * @returns {string[]}
 */
export function oddCorners() {
  const scale = new Set([0, 4, 6, 7, 8, 10, 12]);
  const fits = (value) => value === '50%' || scale.has(parseFloat(value)) || parseFloat(value) > 1000; // rounded-full
  const odd = (cs) => ['TopLeft', 'TopRight', 'BottomLeft', 'BottomRight'].some((c) => !cs[`border${c}Radius`].split(' ').every(fits));
  const oddRect = (el) => { const rx = parseFloat(getComputedStyle(el).rx) || 0; return !fits(String(rx)) && rx * 2 < el.width.baseVal.value; };
  const out = new Set();
  for (const el of document.querySelectorAll('body *')) {
    if (!el.getClientRects().length) continue;
    const pseudo = (p) => { const cs = getComputedStyle(el, p); return cs.content !== 'none' && odd(cs); };
    if (odd(getComputedStyle(el)) || pseudo('::before') || pseudo('::after') || (el.matches('.erd rect') && oddRect(el))) {
      out.add(`${el.tagName.toLowerCase()}.${el.getAttribute('class') || ''}`);
    }
  }
  return [...out];
}
