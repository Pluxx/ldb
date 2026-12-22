/**
 * Autocomplete popup of the SQL editor: a listbox at the caret (suggestions: sql/complete.js).
 * @module ui/_sqled-complete
 */
import { h, cls, uid, modKey } from './dom.js';
import { suggest } from '../sql/complete.js';
import { t, plural } from '../i18n/index.js';
import { announce } from './toast.js';

const KIND_CLS = { table: 'text-info', column: 'text-success', keyword: 'tok-kw', function: 'tok-fn', join: 'text-info' };
const kindLabel = (kind) => (kind === 'join' ? t('erd.legend.fk') : t(`editor.kind.${kind}`));

/**
 * @param {object} o
 * @param {HTMLTextAreaElement} o.ta
 * @param {HTMLElement} o.host   the popup is added here
 * @param {HTMLElement} o.stack  box the caret position is relative to
 * @param {ReturnType<import('./_sqled-caret.js').createCaret>} o.caret
 * @param {ReturnType<import('./_sqled-edits.js').createEdits>} o.edits
 * @param {import('./sqleditor.js').Completions} [o.completions]
 * @param {string} [o.dialect]
 * @param {string} [o.quote]
 */
export function createCompletionPopup(o) {
  const { ta, host, stack, caret, edits } = o;
  const listId = uid('ac');
  const popup = h('div', { id: listId, role: 'listbox', 'aria-label': t('a11y.suggestions'), class: 'popover fixed z-[95] max-h-60 min-w-48 max-w-[min(90vw,360px)] overflow-auto p-1 font-mono text-[12.5px]', hidden: true, dir: 'ltr' });
  let completions = o.completions || null;
  let wanted = false; // user is typing a word: reopen when completions arrive late
  let lastOpts = {};
  let items = [];
  let index = 0;
  let range = null; // [start, end] of the word being completed
  let passive = false; // the text may be complete as typed: Enter stays a line break until an item is chosen

  const compute = (opts) => (ta.selectionStart === ta.selectionEnd
    ? suggest(ta.value, ta.selectionStart, completions, { dialect: o.dialect, quote: o.quote, ...opts }) : null);

  /** @param {{force?: boolean, space?: boolean}} [opts]  see sql/complete.js */
  function open(opts = {}) {
    lastOpts = opts;
    show(compute(opts));
  }
  function show(res) {
    if (!res) { close(); wanted = true; return; } // newer completions may have a match
    wanted = true;
    items = res.items;
    range = [res.start, res.end];
    passive = res.passive;
    index = 0;
    render();
    if (!popup.isConnected) host.appendChild(popup); // inside the page landmarks (fixed position escapes the scroller)
    if (popup.hidden) announce(plural('a11y.suggestionCount', items.length));
    popup.hidden = false;
    ta.setAttribute('aria-controls', listId); // only while the popup is in the DOM
    place();
  }
  function close() {
    wanted = false;
    if (popup.hidden) return;
    popup.hidden = true;
    items = [];
    ta.removeAttribute('aria-activedescendant');
    ta.removeAttribute('aria-controls');
  }
  function render() {
    popup.replaceChildren(...items.map((it, i) => h('div', {
      id: `${listId}-${i}`, role: 'option', 'aria-selected': String(i === index),
      class: 'ac-item flex cursor-pointer items-center gap-3 px-2 py-1',
      onPointerdown: (e) => { e.preventDefault(); index = i; accept(); },
    },
    h('span', { class: 'min-w-0 flex-1 truncate' }, it.text),
    h('kbd', { class: 'kbd ac-tab', 'aria-hidden': 'true' }, 'Tab'),
    h('span', { class: cls('font-sans text-[11px]', KIND_CLS[it.kind]) }, it.detail ? `${kindLabel(it.kind)} · ${it.detail}` : kindLabel(it.kind)))));
    popup.scrollTop = 0;
    ta.setAttribute('aria-activedescendant', `${listId}-${index}`);
  }
  /** Choose another item (arrow keys): from now on Enter accepts it. */
  function move(i) {
    popup.children[index]?.setAttribute('aria-selected', 'false');
    index = (i + items.length) % items.length;
    passive = false;
    popup.children[index].setAttribute('aria-selected', 'true');
    popup.children[index].scrollIntoView({ block: 'nearest' });
    ta.setAttribute('aria-activedescendant', `${listId}-${index}`);
  }
  function place() {
    const { x, y, lh } = caret.xy();
    const r = stack.getBoundingClientRect();
    let left = r.left + x;
    let top = r.top + y + lh + 2;
    const pw = popup.offsetWidth;
    const ph = popup.offsetHeight;
    if (left + pw > window.innerWidth - 8) left = window.innerWidth - pw - 8;
    if (top + ph > window.innerHeight - 8) top = r.top + y - ph - 2;
    popup.style.left = `${Math.max(8, left)}px`;
    popup.style.top = `${Math.max(8, top)}px`;
  }
  function accept() {
    const it = items[index];
    if (!it || !range) return;
    edits.replaceRange(range[0], range[1], it.insert);
    if (it.back) edits.setSel(ta.selectionStart - it.back);
    close();
  }
  /** Tab without an open list: complete the word before the caret. False when there is nothing to complete. */
  function completeWord() {
    if (ta.selectionStart !== ta.selectionEnd || !/[\w$.\u0080-\uffff]/.test(ta.value[ta.selectionStart - 1] || '')) return false;
    const res = compute({});
    if (!res) return false;
    const typed = ta.value.slice(res.start, ta.selectionStart).toLowerCase();
    // "id" + Tab: the finished word is not turned into "id_card"; aliases ("users u") stay as typed
    if (res.passive || !typed) return false;
    show(res);
    passive = false;
    if (items.length === 1) accept();
    return true;
  }

  /** Keys while the list is open. True when handled. */
  function handleKey(e) {
    if (popup.hidden) return false;
    if (e.key === 'ArrowDown') move(index + 1);
    else if (e.key === 'ArrowUp') move(index - 1);
    else if ((e.key === 'Enter' && !modKey(e) && !e.shiftKey && !passive) || (e.key === 'Tab' && !e.shiftKey)) accept();
    else if (e.key === 'Escape') { e.stopPropagation(); close(); }
    else return false;
    e.preventDefault();
    return true;
  }

  return {
    isOpen: () => !popup.hidden,
    open,
    close,
    place,
    handleKey,
    completeWord,
    setCompletions(c) { completions = c; },
    /** Show the list the user was waiting for while the completions were loading. */
    openIfWanted() { if (wanted && document.activeElement === ta) open(lastOpts); },
    destroy() { close(); popup.remove(); },
  };
}
