/**
 * Keyboard access to scroll boxes (WCAG 2.1.1): a box that scrolls and holds nothing focusable
 * (wide static tables, long SQL) becomes a tab stop, named after the heading above it, so the arrow
 * keys can scroll it. Boxes that fit stay out of the tab order.
 * @module ui/scrollfocus
 */
const BOXES = '.overflow-auto, .overflow-x-auto';
const FOCUSABLE = 'a[href], button:not([disabled], [tabindex="-1"]), input:not([disabled], [tabindex="-1"]), select:not([disabled]), textarea:not([disabled]), summary, [tabindex="0"]';
const MARK = 'data-scroll-stop';

const scrolls = (el) => el.scrollWidth > el.clientWidth + 1 || el.scrollHeight > el.clientHeight + 1;

/** Text of the last heading before the box within its dialog or view. */
function headingOf(el) {
  let text = '';
  for (const x of (el.closest('dialog, main') || document.body).querySelectorAll('h1, h2, h3')) {
    if (!(x.compareDocumentPosition(el) & (Node.DOCUMENT_POSITION_FOLLOWING | Node.DOCUMENT_POSITION_CONTAINS))) break;
    text = x.textContent.trim() || text;
  }
  return text;
}

let timer = 0;
const later = () => { clearTimeout(timer); timer = setTimeout(update, 200); };
const sizes = new ResizeObserver(later); // e.g. the sidebar became wider
const observed = new WeakSet();

function update() {
  for (const el of document.querySelectorAll(BOXES)) {
    if (!observed.has(el)) { observed.add(el); sizes.observe(el); }
    const ours = el.hasAttribute(MARK);
    if (!ours && el.hasAttribute('tabindex')) continue;
    const needed = el.clientWidth > 0 && scrolls(el) && !el.querySelector(FOCUSABLE);
    if (needed === ours || (!needed && el === document.activeElement)) continue;
    if (needed) {
      el.setAttribute(MARK, el.hasAttribute('role') ? '' : 'region');
      el.tabIndex = 0;
      if (!el.hasAttribute('role')) {
        el.setAttribute('role', 'region');
        el.setAttribute('aria-label', headingOf(el));
      }
    } else {
      if (el.getAttribute(MARK)) { el.removeAttribute('role'); el.removeAttribute('aria-label'); }
      el.removeAttribute('tabindex');
      el.removeAttribute(MARK);
    }
  }
}

/** Keep the tab stops up to date while views, dialogs and sizes change. */
export function initScrollFocus() {
  new MutationObserver(later).observe(document.body, { childList: true, subtree: true });
  window.addEventListener('resize', later);
  document.fonts.addEventListener('loadingdone', later); // other text widths in a box of the same size
  document.addEventListener('toggle', later, true); // <details>
}
