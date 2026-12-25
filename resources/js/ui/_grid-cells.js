/**
 * Cell values of the grid: rendering, text forms, the value viewer and the inline editor's input.
 * @module ui/_grid-cells
 */
import { h, modKey } from './dom.js';
import { icon } from './icons.js';
import { viewerDialog } from './modal.js';
import { t, fmtBytes } from '../i18n/index.js';

const JSON_TYPE = /json/i;
const LONG_TEXT = 120;

export const isJsonColumn = (c) => JSON_TYPE.test(c.type || '');
export const isBinary = (v) => v !== null && typeof v === 'object' && v.$binary !== undefined;

const toText = (v) => (typeof v === 'object' ? JSON.stringify(v) : String(v));
const shorten = (s) => (s.length > 300 ? `${s.slice(0, 300)}…` : s).replace(/\r?\n/g, ' ↵ ');

/** Text of a value for the clipboard. */
export const cellText = (v) => (v === null || v === undefined ? 'NULL' : isBinary(v) ? '[binary]' : toText(v));

/** Text of a value in the inline editor (NULL and DEFAULT start empty). */
const editText = (v) => (v === null || v === undefined ? '' : toText(v));

/** Whether text typed in the inline editor still stands for the original value. */
export const sameAsEdited = (v, text) => text === editText(v);

/**
 * Render a value into its <td>.
 * @param {HTMLElement} td
 * @param {any} v
 * @param {import('./datagrid.js').GridColumn} c
 * @param {boolean} fkLinks  foreign keys can be followed
 */
export function fillCell(td, v, c, fkLinks) {
  if (v === undefined) { // staged new row: column left to its DEFAULT
    td.appendChild(h('span', { class: 'badge badge-null' }, 'DEFAULT'));
    return;
  }
  if (v === null) {
    td.appendChild(h('span', { class: 'badge badge-null' }, 'NULL'));
    return;
  }
  if (isBinary(v)) {
    td.appendChild(h('span', { class: 'badge', title: t('grid.binaryTitle') }, icon('binary'), `${t('grid.binary')} · ${fmtBytes(v.length ?? 0)}`));
    return;
  }
  const str = toText(v);
  const isJson = isJsonColumn(c) || (typeof v === 'object');
  const isLong = str.length > LONG_TEXT || str.includes('\n');
  if (c.fk && fkLinks) {
    td.appendChild(h('span', { class: 'inline-flex max-w-full items-center gap-1' },
      h('span', { class: 'truncate' }, shorten(str)),
      h('button', { type: 'button', tabindex: '-1', class: 'hit-24 inline-flex rounded-sm p-0.5 text-info hover:bg-info/10', 'data-fk': '1', title: t('grid.followFk', { table: c.fk.table }), 'aria-label': t('grid.followFk', { table: c.fk.table }) }, icon('arrow-right', 'size-3'))));
    return;
  }
  if (isJson || isLong) {
    td.appendChild(h('span', { class: 'flex min-w-0 items-center gap-1' },
      h('span', { class: 'min-w-0 flex-1 truncate' }, shorten(str)),
      h('button', { type: 'button', tabindex: '-1', class: 'hit-24 inline-flex shrink-0 rounded-sm p-0.5 text-muted hover:bg-surface-3 hover:text-fg', 'data-expand': '1', title: t('grid.viewValue'), 'aria-label': t('grid.viewValue') }, icon(isJson ? 'braces' : 'maximize', 'size-3'))));
    return;
  }
  td.textContent = str;
}

/** Whether openValue() has something to show. */
export const canView = (v) => v !== null && v !== undefined && !isBinary(v);

/** Show a value in the viewer dialog (JSON pretty-printed, also when it hides in a text column). */
export function openValue(v, c) {
  if (!canView(v)) return;
  const str = toText(v);
  let lang = 'text';
  if (isJsonColumn(c) || typeof v === 'object') lang = 'json';
  else if (/^\s*[[{]/.test(str)) { try { JSON.parse(str); lang = 'json'; } catch { /* text */ } }
  viewerDialog({ title: c.name, text: str, language: lang });
}

/**
 * Input of the inline editor: Enter (Ctrl/Cmd+Enter in long text) or Tab commits, Esc cancels, blur commits.
 * @param {any} v
 * @param {import('./datagrid.js').GridColumn} c
 * @param {object} on
 * @param {() => void} on.cancel
 * @param {(refocus: boolean, move?: 'down'|'next'|'prev') => void} on.commit
 * @returns {HTMLInputElement|HTMLTextAreaElement}
 */
export function createCellInput(v, c, on) {
  const str = editText(v);
  const multi = str.includes('\n') || str.length > LONG_TEXT;
  const input = h(multi ? 'textarea' : 'input', { class: 'dg-editor', dir: 'auto', spellcheck: 'false', 'aria-label': t('grid.editCell', { column: c.name }) });
  input.value = str;
  if (v === null) input.placeholder = 'NULL';
  else if (v === undefined) input.placeholder = 'DEFAULT';
  input.addEventListener('keydown', (e) => {
    if (e.isComposing || e.keyCode === 229) return;
    if (e.key === 'Escape') { e.preventDefault(); on.cancel(); }
    else if (e.key === 'Enter' && (!multi || modKey(e))) { e.preventDefault(); on.commit(true, multi ? undefined : 'down'); }
    else if (e.key === 'Tab') { e.preventDefault(); on.commit(true, e.shiftKey ? 'prev' : 'next'); }
    e.stopPropagation();
  });
  input.addEventListener('blur', () => on.commit(false));
  return input;
}
