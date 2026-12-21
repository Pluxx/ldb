/**
 * Small display helpers shared by the health panel and the column profile of the table
 * Statistics tab.
 * @module views/_table-stats-parts
 */
import { h, cls } from '../ui/dom.js';
import { fmtNumber } from '../i18n/index.js';

export const num = (n) => fmtNumber(n);
export const pct = (share) => fmtNumber(share, { style: 'percent', maximumFractionDigits: share > 0 && share < 0.01 ? 2 : 1 });
export const isMissing = (v) => v === null || v === undefined;

/** Horizontal bar (pure CSS) with a tone. */
export function bar(widthPct, tone = 'accent', className = 'h-1.5') {
  const toneCls = { accent: 'bg-accent', warning: 'bg-warning', danger: 'bg-danger', success: 'bg-success', muted: 'bg-muted' }[tone] || 'bg-accent';
  return h('div', { class: cls('w-full overflow-hidden rounded-full bg-surface-2', className), 'aria-hidden': 'true' },
    h('div', { class: cls('h-full rounded-full', toneCls), style: { width: `${widthPct}%` } }));
}
