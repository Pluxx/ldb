/**
 * Database insights (#/c/{conn}/db/{db}[@{schema}]/insights), loaded on demand:
 * - Size breakdown: stacked data / index / free bars per table (db.objects, already cached for the
 *   database page; free space where the engine reports it), top 20 + "others", shares, totals.
 * - Growth: one snapshot per day in this browser's localStorage (_insights-record.js), sparkline and
 *   change over 7 / 30 days per table.
 * - Index health (db.indexHealth): duplicate, redundant and unused indexes, tables without primary
 *   key, foreign keys without index. Suggested DROP statements are only copied, never executed.
 * Colours: monitor series slots --mon-1…3 (data, indexes, free).
 */
import { h, s, cls, setChildren, copyText } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { toast } from '../ui/toast.js';
import { skeleton, errorState, callout, refreshButton } from '../ui/feedback.js';
import { t, fmtNumber, fmtBytes, fmtDate } from '../i18n/index.js';
import { api } from '../api.js';
import { href } from '../router.js';
import { getObjects } from '../data.js';
import { breakdown, segments } from './_insights-size.js';
import { series, growthLines, sparkPoints, dayDate } from './_insights-growth.js';
import { recordSizes } from './_insights-record.js';

const COLORS = { data: 'var(--mon-1)', index: 'var(--mon-2)', free: 'var(--mon-3)' };
const TOP = 20;
const SPARK_W = 56;
const SPARK_H = 18;

const pctText = (v, signed = false) => fmtNumber(v / 100, { style: 'percent', maximumFractionDigits: 1, ...(signed ? { signDisplay: 'exceptZero' } : {}) });

export default {
  title: (ctx) => `${t('insights.title')} · ${ctx.db}`,

  async render(el, ctx) {
    const { conn, db, schema, caps = {} } = ctx;
    const sizeBox = h('div', {}, skeleton({ rows: 6 }));
    const healthBox = h('div', {}, skeleton({ rows: 6 }));
    const scroller = h('div', { class: 'min-h-0 flex-1 overflow-auto' },
      h('div', { class: 'w-full space-y-4 p-4 sm:p-6' },
        h('div', { class: 'flex flex-wrap items-end justify-between gap-3' },
          h('div', { class: 'min-w-0' },
            h('h1', { class: 'flex items-center gap-2 text-xl font-semibold tracking-tight' }, icon('chart-line', 'size-5 text-muted'),
              h('span', {}, t('insights.title')), h('span', { class: 'truncate font-normal text-muted', dir: 'auto' }, schema ? `${db}.${schema}` : db)),
            h('p', { class: 'mt-0.5 text-[13px] text-muted' }, t('insights.subtitle'))),
          refreshButton(() => load(true))),
        sizeBox,
        healthBox));
    el.replaceChildren(scroller);

    const structureLink = (table) => h('a', {
      href: href.table(conn, db, schema, table, 'structure'), class: 'btn btn-ghost btn-sm shrink-0',
      'aria-label': t('insights.structureOf', { table }),
    }, icon('columns'), h('span', { class: 'max-sm:sr-only' }, t('table.tab.structure')));

    // ------------------------------------------------------------------ sizes + growth
    async function loadSizes(force) {
      try {
        const objects = await getObjects(conn, db, schema, force);
        const history = recordSizes(conn, db, schema, objects.tables || []);
        drawSizes(objects.tables || [], history);
      } catch (e) {
        setChildren(sizeBox, h('section', { class: 'card' }, errorState(e, { onRetry: () => loadSizes(true) })));
      }
    }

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

    function drawSizes(tables, history) {
      const b = breakdown(tables, TOP);
      const freeTxt = (v) => (b.hasFree ? fmtBytes(v) : '—');
      const labelOf = (name, x) => t('insights.size.barLabel', { name, data: fmtBytes(x.data), index: fmtBytes(x.index), free: freeTxt(x.free), share: pctText(x.share ?? 100) });
      const rowCls = 'grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1.5 px-4 py-2.5 text-[13px] sm:grid-cols-[minmax(7rem,13rem)_minmax(4rem,1fr)_6.5rem_4rem_12rem]';
      const row = (nameEl, x, max, growthEl, extraCls) => h('li', { class: cls(rowCls, extraCls) },
        h('div', { class: 'min-w-0 order-1' }, nameEl),
        h('div', { class: 'order-2 whitespace-nowrap text-end tabular-nums sm:order-3' }, fmtBytes(x.total)),
        h('div', { class: 'order-3 col-span-2 sm:order-2 sm:col-span-1' }, bar(x, max, labelOf(typeof nameEl === 'string' ? nameEl : nameEl.textContent, x))),
        h('div', { class: 'order-4 text-xs text-muted tabular-nums sm:text-end sm:text-[13px]' }, x.share === undefined ? '' : pctText(x.share)),
        h('div', { class: 'order-5 min-w-0 text-end sm:text-start' }, growthEl));
      const legendItem = (k, label) => h('li', { class: 'flex items-center gap-1.5' },
        h('span', { class: 'inline-block size-2.5 shrink-0 rounded-sm', style: { background: COLORS[k] } }), label);

      const header = h('li', { class: cls(rowCls, 'hidden border-b border-border py-2 text-xs font-medium text-muted sm:grid') },
        h('span', {}, t('db.col.name')), h('span', { class: 'sm:order-3 text-end' }, t('db.col.size')), h('span', { class: 'sm:order-2' }, t('insights.col.composition')),
        h('span', { class: 'sm:order-4 text-end' }, t('insights.col.share')), h('span', { class: 'sm:order-5' }, t('insights.col.growth')));

      const items = b.items.map((x) => row(
        h('a', { href: href.table(conn, db, schema, x.name, 'structure'), class: 'block truncate font-medium hover:text-accent', dir: 'auto', title: x.name }, x.name),
        x, b.max, growthCell(x.name, history)));
      const others = b.others ? row(h('span', { class: 'block truncate text-muted' }, t('insights.size.others', { n: fmtNumber(b.others.count) })), b.others, b.max, null) : null;
      const totals = row(h('span', { class: 'block truncate font-semibold' }, t('insights.size.total', { n: fmtNumber(b.totals.count) })),
        { ...b.totals, share: undefined }, b.totals.total, null, 'border-t border-border-strong bg-surface-2/50 font-semibold');

      const hasHistory = history && history.days && history.days.length >= 2;
      setChildren(sizeBox, h('section', { class: 'card overflow-hidden', 'aria-labelledby': 'ins-size' },
        h('div', { class: 'space-y-2 p-4 pb-3' },
          h('div', { class: 'flex flex-wrap items-baseline gap-x-3 gap-y-1' },
            h('h2', { id: 'ins-size', class: 'me-auto text-[14px] font-semibold' }, t('insights.size.title')),
            h('ul', { class: 'flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted', 'aria-label': t('insights.size.legend') },
              legendItem('data', t('insights.size.data')), legendItem('index', t('insights.size.index')), b.hasFree ? legendItem('free', t('insights.size.free')) : null)),
          h('p', { class: 'text-[13px] text-muted' }, t('insights.size.desc')),
          b.hasFree ? null : h('p', { class: 'text-xs text-muted' }, t('insights.size.noFree'))),
        !b.totals.count ? h('p', { class: 'px-4 pb-4 text-[13px] text-muted' }, t('db.noTables'))
          : !b.hasSizes ? h('div', { class: 'px-4 pb-4' }, callout('info', t('insights.size.noSizes')))
            : h('ul', { class: 'divide-y divide-border border-t border-border' }, header, items, others, totals),
        h('div', { class: 'flex items-start gap-2 border-t border-border px-4 py-3 text-xs text-muted' }, icon('info', 'mt-0.5 size-3.5 shrink-0'),
          h('p', {}, t('insights.growth.note'), hasHistory ? null : ` ${t('insights.growth.collecting')}`))));
    }

    // ------------------------------------------------------------------ index health
    async function loadHealth() {
      try {
        drawHealth(await api('db.indexHealth', { conn, db, schema }));
      } catch (e) {
        setChildren(healthBox, h('section', { class: 'card' }, errorState(e, { onRetry: () => loadHealth() })));
      }
    }

    function copyBtn(name, sql) {
      if (!sql) return null;
      return h('button', {
        type: 'button', class: 'btn btn-ghost btn-sm shrink-0', title: sql, 'aria-label': t('insights.copyDropFor', { name }),
        onClick: async () => { if (await copyText(sql)) toast.success(t('common.copied')); },
      }, icon('copy'), h('span', { class: 'max-sm:sr-only' }, t('insights.copyDrop')));
    }

    const mono = (text) => h('code', { class: 'font-mono text-[12.5px]', dir: 'ltr' }, text);
    const colsText = (cols) => (cols || []).join(', ');

    function item(table, title, explain, actions) {
      return h('li', { class: 'flex flex-wrap items-start gap-x-3 gap-y-1.5 px-4 py-2.5 text-[13px]' },
        h('div', { class: 'min-w-0 flex-1 basis-64' },
          h('div', { class: 'break-words font-medium' }, title),
          h('p', { class: 'mt-0.5 text-[12.5px] text-muted' }, explain)),
        h('div', { class: 'flex shrink-0 flex-wrap gap-1' }, structureLink(table), ...(actions || [])));
    }

    function group(id, titleText, list, notes = []) {
      const count = h('span', { class: cls('badge ms-2', list.length ? 'badge-warning' : '') }, fmtNumber(list.length));
      const head = h('span', { class: 'text-[13px] font-semibold' }, titleText);
      if (!list.length) {
        return h('section', { class: 'space-y-1 px-4 py-3', 'aria-labelledby': id },
          h('h3', { id, class: 'flex items-center' }, head, count),
          ...notes.map((n) => h('p', { class: 'text-xs text-muted' }, n)),
          h('p', { class: 'flex items-center gap-1.5 text-[12.5px] text-muted' }, icon('circle-check', 'size-3.5 text-success'), t('insights.none')));
      }
      return h('details', { class: 'group', open: list.length <= 25 },
        h('summary', { class: 'flex cursor-pointer list-none items-center gap-2 px-4 py-3 hover:bg-surface-2 [&::-webkit-details-marker]:hidden' },
          icon('chevron-right', 'size-3.5 text-muted transition-transform group-open:rotate-90 rtl:-scale-x-100 rtl:group-open:-rotate-90'),
          h('h3', { id, class: 'flex items-center' }, head, count)),
        notes.length ? h('div', { class: 'space-y-1 px-4 pb-2' }, notes.map((n) => h('p', { class: 'text-xs text-muted' }, n))) : null,
        h('ul', { class: 'divide-y divide-border border-t border-border' }, list));
    }

    function unusedNotes(u) {
      const notes = [];
      if (u.since) notes.push(t('insights.unused.since', { date: fmtDate(u.since) }));
      else if (u.source === 'pg_stat_user_indexes') notes.push(t('insights.unused.neverReset'));
      if (u.resets_on_restart) notes.push(t('insights.unused.restart'));
      if (u.source === 'performance_schema') notes.push(t('insights.unused.openedOnly'));
      notes.push(t('insights.unused.caution'));
      return notes;
    }

    function drawHealth(r) {
      const u = r.unused || {};
      const sections = [
        group('ins-dup', t('insights.dup.title'), (r.duplicates || []).map((x) => item(x.table,
          t('insights.item.indexOn', { index: x.index, table: x.table }),
          [t('insights.dup.explain', { other: x.duplicate_of }), ' ', mono(colsText(x.columns))],
          [copyBtn(x.index, x.drop_sql)]))),
        group('ins-red', t('insights.redundant.title'), (r.redundant || []).map((x) => item(x.table,
          t('insights.item.indexOn', { index: x.index, table: x.table }),
          t('insights.redundant.explain', { columns: colsText(x.columns), other: x.covered_by, otherColumns: colsText(x.covered_by_columns) }),
          [copyBtn(x.index, x.drop_sql)]))),
      ];
      if (caps.index_usage !== false && u.reason !== 'unsupported') {
        if (u.available) {
          sections.push(group('ins-unused', t('insights.unused.title'), (u.items || []).map((x) => item(x.table,
            t('insights.item.indexOn', { index: x.index, table: x.table }),
            [t('insights.unused.explain'), ' ', mono(colsText(x.columns))],
            [copyBtn(x.index, x.drop_sql)])), unusedNotes(u)));
        } else {
          const key = { disabled: 'insights.unused.disabled', no_privilege: 'insights.unused.noPrivilege' }[u.reason] || 'insights.unused.error';
          sections.push(h('section', { class: 'space-y-1 px-4 py-3', 'aria-labelledby': 'ins-unused' },
            h('h3', { id: 'ins-unused', class: 'text-[13px] font-semibold' }, t('insights.unused.title')),
            h('p', { class: 'flex items-start gap-1.5 text-[12.5px] text-muted' }, icon('info', 'mt-0.5 size-3.5 shrink-0'), t(key, { source: u.source || '' }))));
        }
      }
      sections.push(
        group('ins-nopk', t('insights.nopk.title'), (r.no_primary_key || []).map((x) => item(x.table,
          h('span', { dir: 'auto' }, x.table),
          [t('insights.nopk.explain'), x.unique_index ? ` ${t('insights.nopk.unique', { index: x.unique_index })}` : '']))),
        group('ins-fk', t('insights.fk.title'), (r.unindexed_foreign_keys || []).map((x) => item(x.table,
          t('insights.item.fkOn', { name: x.name, table: x.table }),
          t('insights.fk.explain', { columns: colsText(x.columns), ref: x.ref_table, table: x.table })))),
      );
      setChildren(healthBox, h('section', { class: 'card overflow-hidden', 'aria-labelledby': 'ins-health' },
        h('div', { class: 'space-y-1 p-4 pb-3' },
          h('div', { class: 'flex flex-wrap items-baseline gap-x-3' },
            h('h2', { id: 'ins-health', class: 'me-auto text-[14px] font-semibold' }, t('insights.health.title')),
            h('span', { class: 'text-xs text-muted tabular-nums' }, t('insights.health.checked', { tables: fmtNumber(r.tables), indexes: fmtNumber(r.indexes) }))),
          h('p', { class: 'text-[13px] text-muted' }, t('insights.health.desc'))),
        h('div', { class: 'divide-y divide-border border-t border-border' }, sections)));
    }

    function load(force) {
      if (force) {
        setChildren(sizeBox, skeleton({ rows: 6 }));
        setChildren(healthBox, skeleton({ rows: 6 }));
      }
      return Promise.all([loadSizes(force), loadHealth()]);
    }

    await load(false);
  },
};
