/**
 * Selection statistics bar of the grid (status bar under the rows; aria-live so a new selection is
 * announced politely). The numbers come from ui/selstats.js.
 * @module ui/_grid-stats
 */
import { h } from './dom.js';
import { t, plural, locale } from '../i18n/index.js';
import { columnKind, selectionStats, formatNumber } from './selstats.js';

const item = (label, value) => h('span', { class: 'inline-flex items-baseline gap-1' },
  h('span', { class: 'text-muted' }, label), h('span', { class: 'font-medium', dir: 'auto' }, value));

function statsParts(col, values) {
  const st = selectionStats(values, columnKind(col.type, values));
  const loc = locale();
  const num = (v, frac) => formatNumber(typeof v === 'number' ? v : String(v), loc, frac);
  const parts = [
    h('span', { class: 'inline-flex items-center gap-1 font-medium' }, plural('grid.stats.rows', st.count)),
    h('span', { class: 'min-w-0 max-w-[12rem] truncate font-mono text-[11.5px]', dir: 'auto', title: col.name }, col.name),
    item(t('grid.stats.nonNull'), num(st.nonNull, 0)),
  ];
  if (st.kind === 'number' && st.numeric) {
    parts.push(item(t('grid.stats.sum'), num(st.sum, 10)), item(t('grid.stats.avg'), num(st.avg, 4)),
      item(t('grid.stats.min'), num(st.min, 10)), item(t('grid.stats.max'), num(st.max, 10)));
  } else if (st.kind === 'date' && st.min !== undefined) {
    parts.push(item(t('grid.stats.min'), String(st.min)), item(t('grid.stats.max'), String(st.max)));
  }
  parts.push(h('span', { class: 'ms-auto ps-2 text-[11px] text-subtle' }, t('grid.stats.loadedOnly')));
  return parts;
}

/** @returns {{el: HTMLElement, show: (ci: number, col: object, values: any[]) => void, hide: () => void}} */
export function createStatsBar() {
  const el = h('div', { class: 'dg-stats flex min-h-7 shrink-0 items-center gap-x-3 overflow-x-auto whitespace-nowrap border-t border-border bg-surface-2/60 px-3 py-1 text-[12px] tabular-nums', role: 'status', 'aria-live': 'polite', hidden: true });
  let shown = '';
  return {
    el,
    /** Statistics of data column `ci` over its selected values. */
    show(ci, col, values) {
      const parts = statsParts(col, values);
      // skip the DOM work when nothing changed (arrow keys within the same column)
      const key = `${ci}|${values.length}|${parts.map((p) => p.textContent).join('|')}`;
      if (key === shown) return;
      shown = key;
      el.replaceChildren(...parts);
      el.hidden = false;
    },
    hide() {
      shown = '';
      el.hidden = true;
      el.replaceChildren();
    },
  };
}
