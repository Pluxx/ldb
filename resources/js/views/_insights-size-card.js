/**
 * Database insights, card "size": stacked data / index / free bars per table, totals, and the
 * growth over the recorded days (sparkline and change). Colours: monitor series slots --mon-1…3.
 * @module views/_insights-size-card
 */
import { h, s, cls } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { callout } from '../ui/feedback.js';
import { t, fmtNumber, fmtBytes, fmtDate } from '../i18n/index.js';
import { href } from '../router.js';
import { breakdown, segments } from './_insights-size.js';
import { series, growthLines, sparkPoints, dayDate } from './_insights-growth.js';

const COLORS = { data: 'var(--mon-1)', index: 'var(--mon-2)', free: 'var(--mon-3)' };
const TOP = 20;
const SPARK_W = 56;
const SPARK_H = 18;

const pctText = (v, signed = false) => fmtNumber(v / 100, { style: 'percent', maximumFractionDigits: 1, ...(signed ? { signDisplay: 'exceptZero' } : {}) });

const ROW = 'grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1.5 px-4 py-2.5 text-[13px] sm:grid-cols-[minmax(7rem,13rem)_minmax(4rem,1fr)_6.5rem_4rem_12rem]';

function sparkline(name, points) {
  const pts = sparkPoints(points.map((p) => p.bytes), SPARK_W, SPARK_H);
  if (!pts) return null;
  const label = t('insights.growth.trend', { name });
  return s('svg', { width: SPARK_W, height: SPARK_H, viewBox: `0 0 ${SPARK_W} ${SPARK_H}`, class: 'shrink-0 overflow-visible', role: 'img', 'aria-label': label },
    s('title', {}, label),
    s('polyline', { points: pts, fill: 'none', stroke: COLORS.data, 'stroke-width': 1.5, 'stroke-linejoin': 'round', 'stroke-linecap': 'round' }));
}

function growthCell(name, history) {
  const points = history ? series(history, name) : [];
  if (points.length < 2) return h('span', { class: 'text-xs text-subtle' }, '—');
  // "in 7 / 30 days" only when the compared snapshot is that old; a shorter history says "since <date>"
  const lines = growthLines(points).map((g) => {
    const pct = pctText(g.pct, true);
    const date = fmtDate(dayDate(g.from), { dateStyle: 'medium' });
    return h('span', { class: 'block tabular-nums', title: t('insights.growth.since', { date }) },
      g.exact ? t(g.days === 7 ? 'insights.growth.d7' : 'insights.growth.d30', { pct }) : t('insights.growth.sinceDay', { pct, date: fmtDate(dayDate(g.from), { month: 'short', day: 'numeric' }) }));
  });
  return h('div', { class: 'flex items-center gap-2' },
    h('span', { dir: 'ltr', class: 'inline-flex' }, sparkline(name, points)),
    h('div', { class: 'min-w-0 text-xs text-muted' }, lines));
}

function bar(x, max, label) {
  const w = segments(x, max);
  const seg = (k) => (w[k] > 0 ? h('span', { class: 'block h-full', style: { width: `${w[k]}%`, background: COLORS[k] } }) : null);
  return h('div', { class: 'flex h-2.5 w-full overflow-hidden rounded-sm bg-surface-2', role: 'img', 'aria-label': label, title: label },
    seg('data'), seg('index'), seg('free'));
}

const legendItem = (k, label) => h('li', { class: 'flex items-center gap-1.5' },
  h('span', { class: 'inline-block size-2.5 shrink-0 rounded-sm', style: { background: COLORS[k] } }), label);

const columnHeads = () => h('li', { class: cls(ROW, 'hidden border-b border-border py-2 text-xs font-medium text-muted sm:grid') },
  h('span', {}, t('db.col.name')), h('span', { class: 'sm:order-3 text-end' }, t('db.col.size')), h('span', { class: 'sm:order-2' }, t('insights.col.composition')),
  h('span', { class: 'sm:order-4 text-end' }, t('insights.col.share')), h('span', { class: 'sm:order-5' }, t('insights.col.growth')));

/**
 * The card. Its rows come from _insights-size.js `breakdown`: top tables, "others", totals.
 * @param {object} ctx  route context
 * @param {object[]} tables  of db.objects
 * @param {object|null} history  of _insights-record.js
 */
export function sizeCard({ conn, db, schema }, tables, history) {
  const b = breakdown(tables, TOP);
  const freeTxt = (v) => (b.hasFree ? fmtBytes(v) : '—');
  const labelOf = (name, x) => t('insights.size.barLabel', { name, data: fmtBytes(x.data), index: fmtBytes(x.index), free: freeTxt(x.free), share: pctText(x.share ?? 100) });
  const row = (nameEl, x, max, growthEl, extraCls) => h('li', { class: cls(ROW, extraCls) },
    h('div', { class: 'min-w-0 order-1' }, nameEl),
    h('div', { class: 'order-2 whitespace-nowrap text-end tabular-nums sm:order-3' }, fmtBytes(x.total)),
    h('div', { class: 'order-3 col-span-2 sm:order-2 sm:col-span-1' }, bar(x, max, labelOf(typeof nameEl === 'string' ? nameEl : nameEl.textContent, x))),
    h('div', { class: 'order-4 text-xs text-muted tabular-nums sm:text-end sm:text-[13px]' }, x.share === undefined ? '' : pctText(x.share)),
    h('div', { class: 'order-5 min-w-0 text-end sm:text-start' }, growthEl));

  const items = b.items.map((x) => row(
    h('a', { href: href.table(conn, db, schema, x.name, 'structure'), class: 'block truncate font-medium hover:text-accent', dir: 'auto', title: x.name }, x.name),
    x, b.max, growthCell(x.name, history)));
  const others = b.others ? row(h('span', { class: 'block truncate text-muted' }, t('insights.size.others', { n: fmtNumber(b.others.count) })), b.others, b.max, null) : null;
  const totals = row(h('span', { class: 'block truncate font-semibold' }, t('insights.size.total', { n: fmtNumber(b.totals.count) })),
    { ...b.totals, share: undefined }, b.totals.total, null, 'border-t border-border-strong bg-surface-2/50 font-semibold');

  const hasHistory = history && history.days && history.days.length >= 2;
  return h('section', { class: 'card overflow-hidden', 'aria-labelledby': 'ins-size' },
    h('div', { class: 'space-y-2 p-4 pb-3' },
      h('div', { class: 'flex flex-wrap items-baseline gap-x-3 gap-y-1' },
        h('h2', { id: 'ins-size', class: 'me-auto text-[14px] font-semibold' }, t('insights.size.title')),
        h('ul', { class: 'flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted', 'aria-label': t('insights.size.legend') },
          legendItem('data', t('insights.size.data')), legendItem('index', t('insights.size.index')), b.hasFree ? legendItem('free', t('insights.size.free')) : null)),
      h('p', { class: 'text-[13px] text-muted' }, t('insights.size.desc')),
      b.hasFree ? null : h('p', { class: 'text-xs text-muted' }, t('insights.size.noFree'))),
    !b.totals.count ? h('p', { class: 'px-4 pb-4 text-[13px] text-muted' }, t('db.noTables'))
      : !b.hasSizes ? h('div', { class: 'px-4 pb-4' }, callout('info', t('insights.size.noSizes')))
        : h('ul', { class: 'divide-y divide-border border-t border-border' }, columnHeads(), items, others, totals),
    h('div', { class: 'flex items-start gap-2 border-t border-border px-4 py-3 text-xs text-muted' }, icon('info', 'mt-0.5 size-3.5 shrink-0'),
      h('p', {}, t('insights.growth.note'), hasHistory ? null : ` ${t('insights.growth.collecting')}`)));
}
