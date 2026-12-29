/**
 * Lightweight SQL editor: a transparent <textarea> stacked over a syntax-highlighted <pre>.
 *
 * Features: highlighting, line numbers, auto-indent, bracket/quote pairing, Tab / Shift+Tab
 * indentation (Esc then Tab leaves the editor), Ctrl/Cmd+/ comment toggle, Ctrl/Cmd+Enter run
 * (selection or statement under the cursor; +Shift runs everything), Ctrl/Cmd+Shift+F format,
 * autocomplete (sql/complete.js; Tab accepts or completes the word before the caret, Ctrl+Space forces).
 * The highlighted copy has one block per line and only changed lines are touched, so typing stays
 * fast in long scripts.
 * Always dir="ltr". IME safe: while a composition (Japanese/Chinese/Korean input) is active
 * the editor never touches the textarea value, shows the native text and hides the overlay.
 * Editing commands, caret geometry and the autocomplete popup are in ui/_sqled-*.js.
 * @module ui/sqleditor
 */
import { h, cls, uid, modKey } from './dom.js';
import { highlightedLines } from '../sql/highlight.js';
import { statementAt } from '../sql/split.js';
import { toastError } from './toast.js';
import { t } from '../i18n/index.js';
import { createEdits, WORD } from './_sqled-edits.js';
import { createCaret } from './_sqled-caret.js';
import { createCompletionPopup } from './_sqled-complete.js';

/**
 * @typedef {object} Completions
 * @property {Record<string, string[]>} [tables]  table name → column names
 * @property {string[]} [functions]
 * @property {string[]} [keywords]
 * @property {string[]} [scopes]  names of the current database / schema (`name.` offers its tables)
 */

/**
 * @typedef {object} SqlEditor
 * @property {HTMLElement} el
 * @property {HTMLTextAreaElement} textarea
 * @property {() => string} getValue
 * @property {(v: string) => void} setValue         replaces content (resets undo history)
 * @property {() => void} focus
 * @property {() => string} getRunnable             selection, else statement under the cursor
 * @property {(text: string) => void} insert        insert at cursor (undoable)
 * @property {(text: string) => void} replaceAll    replace whole content (undoable)
 * @property {(c: Completions|null) => void} setCompletions
 * @property {() => Promise<void>} format
 * @property {() => void} refresh                   re-measure after becoming visible
 * @property {() => void} destroy
 */

/** Caret position in the formatted text: behind as many visible characters as in the original. */
function samePlace(sql, pos, formatted) {
  let left = sql.slice(0, pos).replace(/\s/g, '').length;
  let i = 0;
  while (left > 0 && i < formatted.length) if (/\S/.test(formatted[i++])) left--;
  return i;
}

/**
 * Create an SQL editor.
 * @param {object} [o]
 * @param {string} [o.value]
 * @param {(sql: string, mode: 'selection'|'statement'|'all') => void} [o.onRun]
 * @param {(value: string) => void} [o.onChange]
 * @param {(sql: string) => Promise<string>} [o.onFormat]  e.g. sql => api('sql.format',{sql, driver}).then(r => r.sql)
 * @param {Completions} [o.completions]
 * @param {string} [o.dialect]  driver id (mysql | mariadb | pgsql | sqlite | sqlsrv) for statement splitting
 * @param {string} [o.quote='`']  identifier quote char used when completing odd names
 * @param {string} [o.placeholder]
 * @param {string} [o.ariaLabel]
 * @param {string} [o.className]
 * @returns {SqlEditor}
 */
export function createSqlEditor(o = {}) {
  const gutter = h('div', { class: 'sqled-gutter', 'aria-hidden': 'true' });
  const pre = h('pre', { class: 'sqled-pre', 'aria-hidden': 'true' });
  // Stays a multi-line textbox (a combobox role would break line-by-line reading); the popup is
  // linked with aria-controls + aria-activedescendant and its opening is announced.
  const hint = h('span', { id: uid('sqled-hint'), class: 'sr-only' }, t('a11y.editorHint'));
  const ta = h('textarea', {
    class: 'sqled-input',
    spellcheck: 'false', autocapitalize: 'off', autocomplete: 'off', autocorrect: 'off', wrap: 'off',
    dir: 'ltr', 'aria-label': o.ariaLabel || t('editor.label'), 'aria-multiline': 'true',
    'aria-autocomplete': 'list', 'aria-describedby': hint.id,
    title: t('a11y.editorHint'),
    placeholder: o.placeholder || '',
  });
  ta.value = o.value || '';
  const stack = h('div', { class: 'sqled-stack' }, pre, ta);
  const scroll = h('div', { class: 'sqled-scroll' }, gutter, stack);
  const el = h('div', { class: cls('sqled', o.className), dir: 'ltr' }, scroll, hint);

  const edits = createEdits(ta);
  const caret = createCaret(ta, scroll, gutter);
  const popup = createCompletionPopup({ ta, host: el, stack, caret, edits, completions: o.completions, dialect: o.dialect, quote: o.quote });
  let composing = false;
  let tabEscapes = false;
  let lineCount = 0;
  let raf = 0;
  let lastValue = null;

  /* ------------------------------------------------------------ rendering */
  let painted = []; // keys of the lines in <pre>
  /** Update the highlighted copy: unchanged lines at both ends stay in the DOM. Returns the line count. */
  function paint(v) {
    const next = highlightedLines(v, o.dialect);
    let a = 0;
    let z = 0;
    const min = Math.min(next.length, painted.length);
    while (a < min && next[a].key === painted[a]) a++;
    while (z < min - a && next[next.length - 1 - z].key === painted[painted.length - 1 - z]) z++;
    const frag = document.createDocumentFragment();
    for (const line of next.slice(a, next.length - z)) {
      frag.appendChild(h('div', { class: 'sqled-line' }, line.parts.map(([c, text]) => (c ? h('span', { class: c }, text) : text))));
    }
    const tail = pre.children[painted.length - z] || null;
    if (a < painted.length - z) {
      const old = document.createRange();
      old.setStart(pre, a);
      old.setEnd(pre, painted.length - z);
      old.deleteContents();
    }
    pre.insertBefore(frag, tail);
    painted = next.map((line) => line.key);
    return next.length;
  }
  function render() {
    raf = 0;
    const v = ta.value;
    if (v !== lastValue) {
      lastValue = v;
      const lines = paint(v);
      if (lines !== lineCount) {
        lineCount = lines;
        let s = '';
        for (let i = 1; i <= lines; i++) s += i === lines ? `${i}` : `${i}\n`;
        gutter.textContent = s;
      }
    }
    fit();
  }
  const schedule = () => { if (!raf) raf = requestAnimationFrame(render); };

  function fit() {
    const hgt = scroll.clientHeight;
    if (hgt) {
      pre.style.minHeight = `${hgt}px`;
      gutter.style.minHeight = `${hgt}px`;
    }
  }

  /* ------------------------------------------------------------ events */
  ta.addEventListener('compositionstart', () => {
    composing = true;
    popup.close();
    el.classList.add('sqled-composing');
  });
  ta.addEventListener('compositionend', () => {
    composing = false;
    el.classList.remove('sqled-composing');
    lastValue = null;
    schedule();
    o.onChange?.(ta.value);
  });

  ta.addEventListener('input', (e) => {
    schedule();
    if (composing || e.isComposing) return;
    o.onChange?.(ta.value);
    const typed = e.data;
    if (e.inputType === 'insertText' && typed && (WORD.test(typed.slice(-1)) || typed === '.')) popup.open();
    else if (e.inputType === 'insertText' && typed === ' ') popup.open({ space: true });
    else if (e.inputType && e.inputType.startsWith('delete') && popup.isOpen()) popup.open();
    else popup.close();
    requestAnimationFrame(caret.scrollIntoView);
  });

  /** Command of a keyboard shortcut, or null. */
  function shortcut(e) {
    const mod = modKey(e);
    if (e.key === 'Enter' && mod) return e.shiftKey ? runAll : run;
    if (mod && e.shiftKey && (e.key === 'F' || e.key === 'f')) return () => format().catch(toastError);
    if (mod && e.key === '/') return edits.toggleComment;
    if (e.ctrlKey && (e.key === ' ' || e.code === 'Space')) return () => popup.open({ force: true });
    return null;
  }

  ta.addEventListener('keydown', (e) => {
    if (composing || e.isComposing || e.keyCode === 229) return;
    if (popup.handleKey(e)) return;
    const command = shortcut(e);
    if (command) { e.preventDefault(); command(); return; }

    if (e.key === 'Escape') { tabEscapes = true; return; }
    if (e.key === 'Tab') {
      if (tabEscapes || ta.readOnly) { tabEscapes = false; return; } // let focus leave the editor
      e.preventDefault();
      if (e.shiftKey || !popup.completeWord()) edits.indent(e.shiftKey);
      return;
    }
    tabEscapes = false;
    if (edits.handleKey(e)) e.preventDefault();
  });

  ta.addEventListener('blur', () => setTimeout(() => { if (document.activeElement !== ta) popup.close(); }, 100)); // not when the focus is back by then
  ta.addEventListener('click', popup.close);
  ta.addEventListener('keyup', (e) => {
    if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End', 'PageUp', 'PageDown'].includes(e.key)) {
      if (popup.isOpen() && (e.key === 'ArrowLeft' || e.key === 'ArrowRight' || e.key === 'Home' || e.key === 'End')) popup.close();
      caret.scrollIntoView();
    }
  });
  scroll.addEventListener('scroll', () => { // typing at the edge scrolls the editor: the list follows the caret
    if (!popup.isOpen()) return;
    if (caret.inView()) popup.place(); else popup.close();
  }, { passive: true });

  const ro = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(() => fit()) : null;
  ro?.observe(scroll);

  render();

  /* ------------------------------------------------------------ public API */
  function getRunnable() {
    const s = ta.selectionStart;
    const e = ta.selectionEnd;
    if (s !== e) return ta.value.slice(s, e);
    return statementAt(ta.value, s, { dialect: o.dialect })?.text.trim() || '';
  }

  /** Hand the text to the view; suggestions for it are of no use any more. */
  function runText(text, what) {
    popup.close();
    o.onRun?.(text, what);
  }
  const run = () => runText(getRunnable(), ta.selectionStart !== ta.selectionEnd ? 'selection' : 'statement');
  const runAll = () => runText(ta.value, 'all');

  async function format() {
    if (!o.onFormat) return;
    const hasSel = ta.selectionStart !== ta.selectionEnd;
    const written = ta.value;
    const src = hasSel ? written.slice(ta.selectionStart, ta.selectionEnd) : written;
    if (!src.trim()) return;
    const start = hasSel ? ta.selectionStart : 0;
    const end = hasSel ? ta.selectionEnd : ta.value.length;
    try {
      const out = await o.onFormat(src);
      if (typeof out !== 'string' || out === src || ta.value !== written) return; // changed meanwhile, or another tab
      if (hasSel) edits.replaceRange(start, end, out, start, start + out.length);
      else edits.replaceRange(start, end, out, samePlace(src, ta.selectionStart, out)); // Ctrl+Enter runs the statement at the caret
    } catch (err) {
      console.error(err);
      throw err;
    }
  }

  return {
    el,
    textarea: ta,
    getValue: () => ta.value,
    setValue(v) { ta.value = v ?? ''; lastValue = null; render(); },
    focus: () => ta.focus({ preventScroll: true }),
    getRunnable,
    insert: (text) => edits.insertText(text),
    replaceAll: (text) => edits.replaceRange(0, ta.value.length, text, text.length),
    setCompletions(c) {
      popup.setCompletions(c);
      if (!composing) popup.openIfWanted();
    },
    format,
    refresh() { lastValue = null; render(); },
    destroy() { ro?.disconnect(); popup.destroy(); if (raf) cancelAnimationFrame(raf); },
  };
}
