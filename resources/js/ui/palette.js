/**
 * Dialog of the command palette: fuzzy search over the given items
 * (databases, tables, views, actions). Items may open a nested page (`children`), e.g.
 * "Change language" → list of languages. Backspace on an empty query goes back.
 * @module ui/palette
 */
import { h, cls, uid, leave } from './dom.js';
import { toastError } from './toast.js';
import { icon } from './icons.js';
import { t } from '../i18n/index.js';

/**
 * @typedef {object} PaletteItem
 * @property {string} id
 * @property {string} label
 * @property {string} [group]     group heading
 * @property {string} [hint]      secondary text (e.g. database name)
 * @property {string} [icon]
 * @property {string} [keywords]  extra search text
 * @property {string} [shortcut]
 * @property {string} [lang]
 * @property {() => void} [run]
 * @property {() => void} [alt]        secondary action on Shift+Enter (e.g. pin / unpin a table)
 * @property {boolean} [emptyOnly]     only listed while the query is empty (Recent / Pinned shortcuts)
 * @property {number} [boost]          added to the match score (pinned / recent items rank higher)
 * @property {() => PaletteItem[]|Promise<PaletteItem[]>} [children]  opens a nested page
 */

let openDialog = null;

/**
 * Score `text` against a fuzzy query (subsequence match, bonus for word starts and
 * contiguous runs). Returns -1 when not matching.
 * @param {string} text
 * @param {string} query  lower-cased
 */
function fuzzyScore(text, query) {
  if (!query) return 0;
  const s = text.toLowerCase();
  const direct = s.indexOf(query);
  if (direct >= 0) return 1000 - direct * 2 - (s.length - query.length) * 0.1 + (direct === 0 ? 200 : 0);
  let score = 0;
  let qi = 0;
  let prev = -2;
  for (let i = 0; i < s.length && qi < query.length; i++) {
    if (s[i] === query[qi]) {
      score += prev === i - 1 ? 8 : 1;
      if (i === 0 || /[\s._\-/]/.test(s[i - 1])) score += 6;
      prev = i;
      qi++;
    }
  }
  return qi === query.length ? score : -1;
}

/**
 * Open the palette, or close it when it is open.
 * @param {() => PaletteItem[]|Promise<PaletteItem[]>} loadItems  called on every opening
 */
export async function togglePalette(loadItems) {
  if (openDialog) {
    openDialog.close();
    return;
  }
  const listId = uid('pal');
  const stack = [];
  let all = [];
  let shown = [];
  let index = 0;
  let loading = null; // the page being loaded
  const previous = document.activeElement;

  const input = h('input', {
    class: 'h-12 w-full min-w-0 bg-transparent px-1 text-[15px] placeholder:text-subtle outline-none focus-visible:outline-none',
    placeholder: t('palette.placeholder'),
    role: 'combobox', 'aria-expanded': 'true', 'aria-controls': listId, 'aria-autocomplete': 'list',
    'aria-label': t('palette.label'), autocomplete: 'off', spellcheck: 'false', dir: 'auto',
  });
  const back = h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon', hidden: true, 'aria-label': t('common.back'), onClick: () => pop() }, icon('arrow-left'));
  const list = h('div', { id: listId, role: 'listbox', class: 'max-h-[min(60dvh,440px)] overflow-auto p-1.5' });
  // ⇧↵ hint: only while the highlighted item has a secondary action (e.g. pin / unpin a table)
  const altHint = h('span', { class: 'flex items-center gap-1', hidden: true }, h('kbd', { class: 'kbd' }, '⇧↵'), t('palette.pinToggle'));
  const footer = h('div', { class: 'hidden items-center gap-3 border-t border-border px-3 py-2 text-xs text-muted sm:flex' },
    h('span', { class: 'flex items-center gap-1' }, h('kbd', { class: 'kbd' }, '↑'), h('kbd', { class: 'kbd' }, '↓'), t('palette.navigate')),
    h('span', { class: 'flex items-center gap-1' }, h('kbd', { class: 'kbd' }, '↵'), t('palette.select')),
    h('span', { class: 'flex items-center gap-1' }, h('kbd', { class: 'kbd' }, 'Esc'), t('palette.close')),
    altHint);
  const dialog = h('dialog', { class: 'modal modal-sheet mt-[10dvh] mb-auto sm:max-w-xl', 'aria-label': t('palette.label') },
    h('div', { class: 'flex items-center gap-2 border-b border-border px-3' }, back, icon('search', 'text-muted'), input, h('kbd', { class: 'kbd hidden sm:inline-flex' }, 'Esc')),
    list, footer);

  const close = () => { if (dialog.open) dialog.close(); };
  dialog.addEventListener('close', () => {
    leave(dialog);
    openDialog = null;
    if (previous?.isConnected) previous.focus?.();
  });
  dialog.addEventListener('pointerdown', (e) => { if (e.target === dialog) { const r = dialog.getBoundingClientRect(); if (e.clientY < r.top || e.clientY > r.bottom || e.clientX < r.left || e.clientX > r.right) close(); } });
  openDialog = { close };

  function filter() {
    if (loading) return; // typed before the items arrived: filtered once they do
    const q = input.value.trim().toLowerCase();
    const scored = [];
    for (const it of all) {
      if (q && it.emptyOnly) continue;
      const sc = q ? Math.max(fuzzyScore(it.label, q), fuzzyScore(`${it.hint || ''} ${it.keywords || ''}`, q) - 50) : 0;
      if (sc >= 0) scored.push({ it, sc: q ? sc + (it.boost || 0) : sc });
    }
    if (q) scored.sort((a, b) => b.sc - a.sc);
    shown = scored.slice(0, 120).map((x) => x.it);
    index = 0;
    render();
  }

  function render() {
    list.replaceChildren();
    if (!shown.length) {
      list.appendChild(h('div', { class: 'px-3 py-8 text-center text-[13px] text-muted' }, t('palette.empty')));
      input.removeAttribute('aria-activedescendant');
      altHint.hidden = true;
      return;
    }
    const q = input.value.trim();
    let lastGroup = null;
    shown.forEach((it, i) => {
      if (!q && it.group && it.group !== lastGroup) {
        list.appendChild(h('div', { class: 'px-2.5 pb-1 pt-2.5 text-xs font-medium text-subtle', role: 'presentation' }, it.group));
        lastGroup = it.group;
      }
      list.appendChild(h('div', {
        id: `${listId}-${i}`, role: 'option', 'aria-selected': String(i === index),
        class: cls('flex min-h-10 cursor-pointer items-center gap-3 rounded-sm px-2.5 py-1.5 text-[13.5px]', i === index && 'bg-surface-2'),
        onPointermove: () => { if (index !== i) { index = i; highlight(false); } },
        onClick: () => choose(it),
      },
      icon(it.icon || 'command', 'text-muted'),
      h('span', { class: 'min-w-0 flex-1 truncate', dir: 'auto', lang: it.lang }, it.label),
      it.hint ? h('span', { class: 'max-w-[40%] truncate text-xs text-muted', dir: 'auto' }, it.hint) : null,
      it.shortcut ? h('kbd', { class: 'kbd' }, it.shortcut) : null,
      it.children ? icon('chevron-right', 'text-muted') : null));
    });
    highlight();
  }

  /** Get the items of a page; not shown when the user has left it by then. */
  async function load(source) {
    const page = loading = {};
    all = shown = [];
    altHint.hidden = true;
    input.removeAttribute('aria-activedescendant');
    list.replaceChildren(h('div', { class: 'late px-3 py-6 text-center text-[13px] text-muted' }, t('common.loading')));
    let items = [];
    try { items = await source(); } catch (e) {
      if (page !== loading || !dialog.open) return;
      toastError(e);
      if (stack.length) { pop(); return; }
    }
    if (page !== loading || !dialog.open) return;
    loading = null;
    all = items;
    filter();
  }

  function highlight(scroll = true) { // not while hovering: the list must not move under the pointer
    list.querySelectorAll('[role=option]').forEach((el) => {
      const sel = el.id === `${listId}-${index}`;
      el.setAttribute('aria-selected', String(sel));
      el.classList.toggle('bg-surface-2', sel);
      if (sel && scroll) el.scrollIntoView({ block: 'nearest' });
    });
    input.setAttribute('aria-activedescendant', `${listId}-${index}`);
    altHint.hidden = !shown[index]?.alt;
  }

  function move(to) {
    if (!shown.length) return;
    index = Math.max(0, Math.min(shown.length - 1, to));
    highlight();
  }

  function choose(it) {
    if (!it) return;
    if (it.children) {
      stack.push({ items: all, query: input.value, placeholder: input.placeholder });
      input.value = '';
      input.placeholder = it.label;
      back.hidden = false;
      input.focus();
      load(it.children);
      return;
    }
    close();
    it.run?.();
  }

  function pop() {
    const prev = stack.pop();
    if (!prev) return;
    loading = null;
    all = prev.items;
    input.value = prev.query;
    input.placeholder = prev.placeholder;
    back.hidden = stack.length === 0;
    filter();
    input.focus();
  }

  input.addEventListener('input', filter);
  input.addEventListener('keydown', (e) => {
    if (e.isComposing || e.keyCode === 229) return;
    if (e.key === 'ArrowDown') { e.preventDefault(); move(index + 1); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); move(index - 1); }
    else if (e.key === 'Home' && e.ctrlKey) { e.preventDefault(); move(0); }
    else if (e.key === 'Enter' && e.shiftKey) { e.preventDefault(); const it = shown[index]; if (it?.alt) { close(); it.alt(); } }
    else if (e.key === 'Enter') { e.preventDefault(); choose(shown[index]); }
    else if (e.key === 'Backspace' && !input.value && stack.length) { e.preventDefault(); pop(); }
  });

  document.body.appendChild(dialog);
  dialog.showModal();
  input.focus();
  await load(loadItems);
}
