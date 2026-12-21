/**
 * Column profile of the table Statistics tab, drawn from table.profile / table.profileColumn: the
 * sampling note, one row per column and, expanded, its top values and histogram.
 * @module views/_table-stats-profile
 */
import { h, cls } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { callout } from '../ui/feedback.js';
import { t, fmtNumber, fmtDate, fmtDuration } from '../i18n/index.js';
import { barPercent, relativeWidths, bucketEdges, dateSpanNeedsTime } from './_table-stats-math.js';
import { num, pct, bar, isMissing } from './_table-stats-parts.js';

const COLUMNS = 7;

/** Cell value (string / number / bool / null / {$binary}) as display node. */
function valueNode(v) {
  if (isMissing(v)) return h('span', { class: 'badge badge-null' }, 'NULL');
  if (typeof v === 'object' && v.$binary !== undefined) return h('span', { class: 'text-muted' }, t('tstats.binary', { n: num(v.length ?? 0) }));
  const s = String(v);
  return h('span', { class: 'font-mono text-[12px]', dir: 'auto', title: s }, s === '' ? '""' : s);
}

/** Which rows were read; sampled: with a button to read all of them. */
function sampleNote(p, onProfileAll) {
  const s = p.sample || {};
  if (!s.sampled) {
    return h('div', { class: 'flex flex-wrap items-center gap-2 text-[12.5px] text-muted' },
      h('span', { class: 'badge badge-success' }, icon('check'), t('tstats.profile.allRows', { n: num(p.rows) })),
      h('span', {}, t('tstats.profile.took', { time: fmtDuration(p.time_ms) })));
  }
  return h('div', { class: 'flex flex-wrap items-center gap-2 rounded-lg border border-warning/30 bg-warning/10 px-3 py-2 text-[13px]' },
    h('span', { class: 'badge badge-warning' }, icon('filter'), t('tstats.profile.sampled', { n: num(p.rows) })),
    h('span', { class: 'min-w-0 flex-1' }, t(p.is_view ? 'tstats.profile.sampledView' : `tstats.profile.sampledHint.${s.mode === 'tablesample' ? 'tablesample' : 'limit'}`, { n: num(p.rows), total: isMissing(p.estimate) ? '?' : num(p.estimate) })),
    h('button', { type: 'button', class: 'btn btn-sm', onClick: onProfileAll }, icon('table'), t('tstats.profile.full')));
}

function averageCell(c, dash) {
  const value = (text) => h('span', { class: 'tabular-nums' }, text);
  if (!isMissing(c.avg)) return value(fmtNumber(c.avg, { maximumFractionDigits: 2 }));
  if (!isMissing(c.avg_length)) return value(t(c.length_unit === 'bytes' ? 'tstats.avgBytes' : 'tstats.avgChars', { n: fmtNumber(c.avg_length, { maximumFractionDigits: 1 }) }));
  return dash();
}

/** Row of a column and its (hidden) detail row, filled by loadDetail on the first opening. */
function columnRows(c, i, rows, loadDetail) {
  const detailId = `tstats-d-${i}`;
  const expandable = !c.error && (c.top || c.histogram);
  const toggle = h('button', {
    type: 'button', class: 'group inline-flex max-w-full items-center gap-1 text-start font-mono text-[12.5px] hover:text-accent disabled:cursor-default disabled:hover:text-fg',
    'aria-expanded': 'false', 'aria-controls': detailId, disabled: !expandable, title: expandable ? t('tstats.expand', { column: c.name }) : null,
  }, icon('chevron-right', cls('size-3.5 transition-transform group-aria-expanded:rotate-90 rtl:group-aria-expanded:-rotate-90', !expandable && 'invisible')), h('span', { class: 'truncate', dir: 'auto' }, c.name));
  const detailCell = h('td', { colspan: String(COLUMNS), class: 'bg-surface-2/40' });
  const detailRow = h('tr', { id: detailId, hidden: true }, detailCell);
  let loaded = false;
  toggle.addEventListener('click', () => {
    const open = toggle.getAttribute('aria-expanded') !== 'true';
    toggle.setAttribute('aria-expanded', String(open));
    detailRow.hidden = !open;
    if (open && !loaded) { loaded = true; loadDetail(c, detailCell, () => { loaded = false; }); }
  });
  // Not computed for the type (or all values NULL: nothing to show either).
  const allNull = c.nulls !== null && c.nulls === rows;
  const dash = () => h('span', { class: 'text-subtle', title: allNull ? null : t('tstats.notComputed') }, '—');
  const nulls = () => (isMissing(c.nulls) ? dash() : h('div', { class: 'min-w-[7rem] space-y-1' },
    h('div', { class: 'flex justify-between gap-2 tabular-nums' }, h('span', {}, num(c.nulls)), h('span', { class: 'text-muted' }, rows > 0 ? pct(c.nulls / rows) : '')),
    bar(barPercent(c.null_share ?? 0), (c.null_share ?? 0) >= 0.5 ? 'warning' : 'accent')));
  return [h('tr', {},
    h('td', { class: 'max-w-[16rem]' }, toggle),
    h('td', { class: 'max-w-[10rem] truncate font-mono text-[12px] text-muted', dir: 'ltr', title: c.type }, c.type),
    h('td', {}, c.error ? h('span', { class: 'text-danger', title: c.error }, icon('circle-alert', 'inline size-3.5'), ' ', t('tstats.colError')) : nulls()),
    h('td', { class: 'num' }, isMissing(c.distinct) ? dash() : num(c.distinct)),
    h('td', { class: 'max-w-[12rem] truncate' }, isMissing(c.min) ? dash() : valueNode(c.min)),
    h('td', { class: 'max-w-[12rem] truncate' }, isMissing(c.max) ? dash() : valueNode(c.max)),
    h('td', { class: 'num' }, averageCell(c, dash))), detailRow];
}

/**
 * @param {object} p  table.profile answer
 * @param {object} o
 * @param {string} [o.notice]  shown above
 * @param {() => void} o.onProfileAll  read all rows instead of a sample
 * @param {(column: object, cell: HTMLElement, onFail: () => void) => void} o.loadDetail  fill the
 *   detail cell of a column; onFail: load again on the next opening
 * @returns {(HTMLElement|null)[]}
 */
export function profilePanel(p, { notice, onProfileAll, loadDetail }) {
  const rows = p.rows || 0;
  const th = (key, numeric) => h('th', { class: numeric ? 'num' : null, scope: 'col' }, t(`tstats.col.${key}`));
  return [
    notice ? callout('info', notice) : null,
    sampleNote(p, onProfileAll),
    rows === 0 ? callout('info', t('tstats.profile.noRows')) : null,
    h('div', { class: 'overflow-x-auto rounded-lg border border-border' },
      h('table', { class: 'table-grid' },
        h('caption', { class: 'sr-only' }, t('tstats.profile.title')),
        h('thead', {}, h('tr', {}, th('column'), th('type'), th('nulls'), th('distinct', true), th('min'), th('max'), th('avg', true))),
        h('tbody', {}, p.columns.map((c, i) => columnRows(c, i, rows, loadDetail))))),
  ];
}

/**
 * Details of a column: top values and / or histogram.
 * @param {object} c  column of table.profile (what it has)
 * @param {object} d  table.profileColumn answer
 * @param {number} [rows]  profiled rows, for the shares
 */
export function columnDetail(c, d, rows) {
  return h('div', { class: 'grid gap-4 p-2 md:grid-cols-2' },
    c.top ? topPanel(d.top || [], rows) : null,
    c.histogram ? histogramPanel(d) : null);
}

function topPanel(top, rows) {
  const total = top.reduce((a, x) => a + x.count, 0);
  const widths = relativeWidths(top.map((x) => x.count));
  return h('div', { class: 'min-w-0 space-y-1.5' },
    h('h3', { class: 'text-[12.5px] font-medium text-muted' }, t('tstats.detail.top')),
    top.length ? h('ol', { class: 'space-y-1' }, top.map((x, i) => h('li', { class: 'grid grid-cols-[minmax(0,1fr)_minmax(3rem,40%)_auto] items-center gap-2 text-[12.5px]' },
      h('div', { class: 'min-w-0 truncate' }, valueNode(x.value)),
      bar(widths[i], 'accent', 'h-2'),
      h('span', { class: 'text-end tabular-nums text-muted' }, num(x.count), rows ? ` · ${pct(x.count / rows)}` : '')))) : h('p', { class: 'text-[13px] text-muted' }, t('tstats.detail.empty')),
    total && rows && total < rows ? h('p', { class: 'text-xs text-muted' }, t('tstats.detail.otherValues', { n: num(rows - total) })) : null);
}

function histogramPanel(d) {
  const buckets = d.histogram || [];
  const title = h('h3', { class: 'text-[12.5px] font-medium text-muted' }, t('tstats.detail.histogram'));
  if (!buckets.length) return h('div', { class: 'min-w-0 space-y-1.5' }, title, h('p', { class: 'text-[13px] text-muted' }, t('tstats.detail.empty')));
  const kind = d.histogram_kind;
  const width = buckets.length > 1 ? buckets[1].from - buckets[0].from : (buckets[0].to - buckets[0].from) || 1;
  const dateOpts = dateSpanNeedsTime(buckets) ? { dateStyle: 'short', timeStyle: 'short' } : { dateStyle: 'medium' };
  const fmtEdge = (v) => (v instanceof Date ? fmtDate(v, { ...dateOpts, timeZone: 'UTC' }) : fmtNumber(v));
  const heights = relativeWidths(buckets.map((b) => b.count));
  const labels = buckets.map((b) => {
    const e = bucketEdges(b, kind, width);
    const from = fmtEdge(e.from);
    const to = fmtEdge(e.to);
    return from === to ? from : `${from} – ${to}`;
  });
  return h('div', { class: 'min-w-0 space-y-1.5' }, title,
    h('ul', { class: 'flex h-32 items-end gap-1 border-b border-border', dir: 'ltr', 'aria-label': t('tstats.detail.histogram') },
      buckets.map((b, i) => h('li', { class: 'flex h-full min-w-0 flex-1 flex-col justify-end', title: `${labels[i]}: ${num(b.count)}` },
        h('span', { class: 'sr-only' }, t('tstats.detail.bucket', { range: labels[i], count: num(b.count) })),
        h('div', { class: cls('w-full rounded-t-sm', b.count ? 'bg-accent' : 'bg-transparent'), style: { height: `${heights[i]}%` }, 'aria-hidden': 'true' })))),
    h('div', { class: 'flex justify-between gap-2 text-[11.5px] text-muted', dir: 'ltr', 'aria-hidden': 'true' },
      h('span', { class: 'truncate' }, fmtEdge(bucketEdges(buckets[0], kind, width).from)),
      h('span', { class: 'truncate' }, fmtEdge(bucketEdges(buckets[buckets.length - 1], kind, width).to))),
    kind === 'date' ? h('p', { class: 'text-xs text-subtle' }, t('tstats.detail.utc')) : null);
}
