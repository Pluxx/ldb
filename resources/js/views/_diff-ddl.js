/**
 * Schema diff: line diff of two DDL texts as a table, side by side or unified.
 * @module views/_diff-ddl
 */
import { h, cls } from '../ui/dom.js';
import { t } from '../i18n/index.js';
import { highlightSql } from '../sql/highlight.js';
import { splitLines, diffLines, diffStats, sideBySide, withContext } from '../diff/linediff.js';

const GUTTER = 'w-10 select-none border-e border-border px-2 text-end align-top tabular-nums text-subtle';
const CODE = 'whitespace-pre-wrap px-2 align-top [overflow-wrap:anywhere]';
const TH = 'sticky top-0 z-[1] border-b border-border bg-surface-2 px-2 py-1 text-start font-sans text-xs font-medium text-muted';

/** Line number + text cells of one diff line (side a = before, b = after). */
const lineCell = (o, side) => {
  if (!o) return [h('td', { class: GUTTER }), h('td', { class: cls(CODE, 'bg-surface-2/60') })];
  const n = side === 'a' ? o.a : o.b;
  const mark = o.op === 'del' ? '−' : o.op === 'add' ? '+' : ' ';
  const sr = o.op === 'del' ? t('diff.line.removed') : o.op === 'add' ? t('diff.line.added') : '';
  return [
    h('td', { class: cls(GUTTER, o.op === 'del' && 'bg-danger/15', o.op === 'add' && 'bg-success/15') }, n === null ? '' : String(n + 1)),
    h('td', { class: cls(CODE, o.op === 'del' && 'bg-danger/10', o.op === 'add' && 'bg-success/10') },
      h('span', { class: cls('inline-block w-3 select-none', o.op === 'del' && 'text-danger', o.op === 'add' && 'text-success'), 'aria-hidden': 'true' }, mark),
      sr ? h('span', { class: 'sr-only' }, `${sr}: `) : null,
      highlightSql(o.text)),
  ];
};

function splitTable(ops, caption) {
  return h('table', { class: 'w-full table-fixed border-collapse', dir: 'ltr' }, caption,
    h('colgroup', {}, h('col', { class: 'w-10' }), h('col', { class: 'w-1/2' }), h('col', { class: 'w-10' }), h('col', { class: 'w-1/2' })),
    h('thead', {}, h('tr', {},
      h('th', { class: TH, scope: 'col', colspan: '2' }, t('diff.targetCurrent')),
      h('th', { class: TH, scope: 'col', colspan: '2' }, t('diff.sourceDesired')))),
    h('tbody', {}, sideBySide(ops).map((r) => h('tr', {}, ...lineCell(r.left, 'a'), ...lineCell(r.right, 'b')))));
}

function unifiedTable(ops, caption) {
  return h('table', { class: 'w-full table-fixed border-collapse', dir: 'ltr' }, caption,
    h('colgroup', {}, h('col', { class: 'w-10' }), h('col', { class: 'w-10' }), h('col', {})),
    h('thead', {}, h('tr', {}, h('th', { class: TH, scope: 'col' }, 'B'), h('th', { class: TH, scope: 'col' }, 'A'), h('th', { class: TH, scope: 'col' }, t('diff.unifiedHeader')))),
    h('tbody', {}, withContext(ops, 3).map((o) => (o.skip
      ? h('tr', {}, h('td', { class: GUTTER }, '⋯'), h('td', { class: GUTTER }, '⋯'), h('td', { class: cls(CODE, 'text-muted') }, t('diff.unchangedLines', { n: o.skip })))
      : h('tr', {}, h('td', { class: GUTTER }, o.a === null ? '' : String(o.a + 1)), ...lineCell(o, 'b'))))));
}

/**
 * @param {string} before  target (current)
 * @param {string} after   source (desired)
 * @param {'split'|'unified'} mode
 */
export function ddlDiff(before, after, mode) {
  const ops = diffLines(splitLines(before), splitLines(after));
  const st = diffStats(ops);
  const caption = h('caption', { class: 'sr-only' }, t('diff.ddlCaption', { added: st.added, removed: st.removed }));
  const table = mode === 'split' ? splitTable(ops, caption) : unifiedTable(ops, caption);
  return h('div', { class: 'max-h-[65vh] overflow-auto rounded-lg border border-border bg-surface font-mono text-[12px]', dir: 'ltr', tabindex: '0', role: 'region', 'aria-label': t('diff.ddlDiff') },
    ops.length ? table : h('p', { class: 'p-3 text-muted' }, t('diff.noDdl')));
}
