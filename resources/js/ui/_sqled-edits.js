/**
 * Editing commands of the SQL editor on its <textarea>: indentation, comment toggle, auto-indent and
 * bracket / quote pairing. All edits go through execCommand('insertText') so native undo/redo keeps working.
 * @module ui/_sqled-edits
 */
import { modKey } from './dom.js';

const PAIRS = { '(': ')', '[': ']', '{': '}', "'": "'", '"': '"', '`': '`' };
const CLOSERS = new Set([')', ']', '}']);
const QUOTES = new Set(["'", '"', '`']);
/** Character that can be part of a word. */
export const WORD = /[\w$\u0080-￿]/;
export const INDENT = '  ';

/** @param {HTMLTextAreaElement} ta */
export function createEdits(ta) {
  function insertText(text) {
    if (ta.readOnly) return;
    ta.focus();
    let ok = false;
    try { ok = document.execCommand('insertText', false, text); } catch { ok = false; }
    if (!ok) {
      ta.setRangeText(text, ta.selectionStart, ta.selectionEnd, 'end');
      ta.dispatchEvent(new Event('input', { bubbles: true }));
    }
  }
  function setSel(a, b = a) { ta.selectionStart = a; ta.selectionEnd = b; }
  function replaceRange(start, end, text, selA, selB) {
    setSel(start, end);
    insertText(text);
    if (selA !== undefined) setSel(selA, selB ?? selA);
  }

  function transformLines(fn) {
    const v = ta.value;
    const s = ta.selectionStart;
    const e = ta.selectionEnd;
    const blockStart = v.lastIndexOf('\n', s - 1) + 1;
    let blockEnd = v.indexOf('\n', e > s && v[e - 1] === '\n' ? e - 1 : e);
    if (blockEnd < 0) blockEnd = v.length;
    const lines = v.slice(blockStart, blockEnd).split('\n');
    const out = fn(lines);
    const text = out.join('\n');
    replaceRange(blockStart, blockEnd, text, blockStart, blockStart + text.length);
    if (s === e) {
      const delta = out[0].length - lines[0].length;
      setSel(Math.max(blockStart, s + delta));
    }
  }

  function indent(outdent) {
    if (!outdent && ta.selectionStart === ta.selectionEnd) { insertText(INDENT); return; }
    transformLines((lines) => lines.map((l) => (outdent ? l.replace(/^( {1,2}|\t)/, '') : INDENT + l)));
  }

  function toggleComment() {
    transformLines((lines) => {
      const all = lines.filter((l) => l.trim()).every((l) => /^\s*--/.test(l));
      return lines.map((l) => (all ? l.replace(/^(\s*)-- ?/, '$1') : (l.trim() ? `-- ${l}` : l)));
    });
  }

  function newline() {
    const v = ta.value;
    const s = ta.selectionStart;
    const lineStart = v.lastIndexOf('\n', s - 1) + 1;
    const before = v.slice(lineStart, s);
    const ind = /^[ \t]*/.exec(before)[0];
    if (v[s - 1] === '(' && v[ta.selectionEnd] === ')') {
      insertText(`\n${ind}${INDENT}\n${ind}`);
      setSel(s + 1 + ind.length + INDENT.length);
      return;
    }
    insertText(`\n${ind}${/\(\s*$/.test(before) ? INDENT : ''}`);
  }

  /** Type an opening bracket or quote together with its closer. False when only the character itself belongs here. */
  function insertPair(open) {
    const s = ta.selectionStart;
    const end = ta.selectionEnd;
    const v = ta.value;
    const close = PAIRS[open];
    if (s !== end) { // wrap selection
      const inner = v.slice(s, end);
      replaceRange(s, end, open + inner + close, s + 1, s + 1 + inner.length);
      return true;
    }
    const next = v[end];
    const prev = v[s - 1];
    const nextOk = next === undefined || /[\s)\]},;]/.test(next);
    const prevOk = !QUOTES.has(open) || prev === undefined || !WORD.test(prev);
    if (!nextOk || !prevOk) return false;
    insertText(open + close);
    setSel(s + 1);
    return true;
  }

  /** Smart typing: auto-indent and pairs. True when the key was handled (the caller prevents its default). */
  function handleKey(e) {
    if (e.key === 'Enter' && !e.shiftKey && !e.altKey && !modKey(e)) { newline(); return true; }

    const s = ta.selectionStart;
    const caret = s === ta.selectionEnd;
    const next = ta.value[ta.selectionEnd];
    if (e.key === 'Backspace' && caret && s > 0) {
      const prev = ta.value[s - 1];
      if (!PAIRS[prev] || PAIRS[prev] !== next) return false;
      replaceRange(s - 1, s + 1, ''); // both halves of an empty pair
      return true;
    }
    if (e.ctrlKey || e.metaKey || e.altKey || e.key.length !== 1) return false;
    if ((CLOSERS.has(e.key) || QUOTES.has(e.key)) && caret && next === e.key) {
      setSel(s + 1); // skip over an auto-inserted closer
      return true;
    }
    return !!PAIRS[e.key] && insertPair(e.key);
  }

  return { insertText, setSel, replaceRange, indent, toggleComment, handleKey };
}
