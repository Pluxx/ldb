/**
 * Table "Statistics" tab: health panel (row counts, sizes, reclaimable space, auto-increment
 * headroom, maintenance timestamps, warnings with a link to the matching maintenance operation)
 * and the column profile (NULL share, distinct, min/max, averages; per column the top 10 values
 * and a histogram). Data: table.health (cheap catalog queries, loaded on open), table.profile /
 * table.profileColumn (on demand; small tables auto-run; large tables are sampled server-side,
 * "Profile full table" reads everything; Stop uses sql.cancel with the same run_id).
 * Views get the column profile only.
 */
import { h, cls } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { toast, toastError, announce } from '../ui/toast.js';
import { skeleton, errorState, callout, statCard, refreshButton, spinner } from '../ui/feedback.js';
import { t, fmtNumber, fmtBytes, fmtDate, fmtDuration } from '../i18n/index.js';
import { api } from '../api.js';
import { href, navigate } from '../router.js';
import { getObjects } from '../data.js';
import { shouldAutoProfile, barPercent, relativeWidths, levelTone, bucketEdges, dateSpanNeedsTime, newRunId } from './_table-stats-math.js';

/** Maintenance operations the Operations tab offers per driver (same list as table-ops.js). */
const MAINT_OPS = {
  mysql: ['optimize', 'analyze'],
  pgsql: ['vacuum', 'analyze'],
  sqlite: ['analyze', 'vacuum'],
  sqlsrv: ['analyze', 'optimize'],
};
const MAINT_KEYS = ['created', 'updated', 'checked', 'stats_updated', 'stats_oldest', 'last_vacuum', 'last_autovacuum', 'last_analyze', 'last_autoanalyze'];
const SEVERITY = { danger: ['circle-alert', 'text-danger'], warning: ['warning', 'text-warning'], info: ['info', 'text-info'] };

// Render generation: async work of a previous render (e.g. a quick switch to another table's
// Statistics tab) checks it and stops instead of starting a profile for the old table.
let gen = 0;
let current = null; // running profile request {runId, stopping}
let currentConn = null;
let tick = null;

const num = (n) => fmtNumber(n);
const pct = (share) => fmtNumber(share, { style: 'percent', maximumFractionDigits: share > 0 && share < 0.01 ? 2 : 1 });

/** Cell value (string / number / bool / null / {$binary}) as display node. */
function valueNode(v, className = '') {
  if (v === null || v === undefined) return h('span', { class: cls('badge badge-null', className) }, 'NULL');
  if (typeof v === 'object' && v.$binary !== undefined) return h('span', { class: cls('text-muted', className) }, t('tstats.binary', { n: num(v.length ?? 0) }));
  const s = String(v);
  return h('span', { class: cls('font-mono text-[12px]', className), dir: 'auto', title: s }, s === '' ? '""' : s);
}

/** Horizontal bar (pure CSS) with a tone. */
function bar(widthPct, tone = 'accent', className = 'h-1.5') {
  const toneCls = { accent: 'bg-accent', warning: 'bg-warning', danger: 'bg-danger', success: 'bg-success', muted: 'bg-muted' }[tone] || 'bg-accent';
  return h('div', { class: cls('w-full overflow-hidden rounded-full bg-surface-2', className), 'aria-hidden': 'true' },
    h('div', { class: cls('h-full rounded-full', toneCls), style: { width: `${widthPct}%` } }));
}

export default {
  title: (ctx) => `${ctx.table} · ${t('table.tab.stats')}`,

  async render(el, ctx) {
    const myGen = ++gen;
    const alive = () => myGen === gen;
    current = null;
    const { conn, db, schema, table, caps } = ctx;
    currentConn = conn;
    const base = { conn, db, schema, table };
    const scroller = h('div', { class: 'min-h-0 flex-1 overflow-auto' }, skeleton({ rows: 6 }));
    el.replaceChildren(scroller);

    let isView = false;
    try {
      const o = await getObjects(conn, db, schema);
      isView = (o.views || []).some((v) => v.name === table) || (o.tables || []).some((x) => x.name === table && x.type === 'view');
    } catch { /* treat as table; table.health answers is_view anyway */ }
    if (!alive()) return;

    const healthBox = h('div', { class: 'space-y-3' });
    const profileBox = h('div', { class: 'space-y-3' });
    const card = (id, title, desc, actions, body) => h('section', { class: 'card space-y-3 p-3 sm:p-4', 'aria-labelledby': id },
      h('div', { class: 'flex flex-wrap items-start gap-2' },
        h('div', { class: 'min-w-0 flex-1' }, h('h2', { id, class: 'text-[14px] font-semibold' }, title), desc ? h('p', { class: 'mt-0.5 text-[13px] text-muted' }, desc) : null),
        actions),
      body);

    const sections = [];
    if (isView) sections.push(callout('info', t('tstats.health.view')));
    else sections.push(card('tstats-h-health', t('tstats.health.title'), null, refreshButton(() => loadHealth(true)), healthBox));
    const profileActions = h('div', { class: 'flex flex-wrap items-center gap-2' });
    sections.push(card('tstats-h-profile', t('tstats.profile.title'), t('tstats.profile.desc'), profileActions, profileBox));
    scroller.replaceChildren(h('div', { class: 'mx-auto w-full max-w-6xl space-y-4 p-3 sm:p-4' }, sections));

    // ------------------------------------------------------------ health
    let health = null;
    async function loadHealth(force) {
      healthBox.replaceChildren(skeleton({ rows: 3, className: 'p-0' }));
      try {
        health = await api('table.health', base);
      } catch (e) {
        if (alive()) healthBox.replaceChildren(errorState(e, { onRetry: () => loadHealth(true) }));
        return null;
      }
      if (!alive()) return null;
      renderHealth(health);
      if (force) announce(t('tstats.health.title'));
      return health;
    }

    function renderHealth(hl) {
      if (hl.is_view) { healthBox.replaceChildren(callout('info', t('tstats.health.view'))); return; }
      const rows = hl.rows || {};
      const size = hl.size || {};
      const cards = [
        statCard({
          label: t('tstats.health.rows'), icon: 'rows',
          value: rows.exact !== null && rows.exact !== undefined ? num(rows.exact) : (rows.estimate !== null && rows.estimate !== undefined ? t('tstats.approx', { n: num(rows.estimate) }) : null),
          hint: rows.exact !== null && rows.exact !== undefined ? t('tstats.health.rowsExact') + (rows.estimate !== null && rows.estimate !== undefined && rows.estimate !== rows.exact ? ` · ${t('tstats.health.rowsEstimateWas', { n: num(rows.estimate) })}` : '') : t('tstats.health.rowsEstimate'),
        }),
        statCard({ label: t('tstats.health.dataSize'), icon: 'hard-drive', value: size.data !== null && size.data !== undefined ? fmtBytes(size.data) : null }),
        statCard({ label: t('tstats.health.indexSize'), icon: 'layers', value: size.index !== null && size.index !== undefined ? fmtBytes(size.index) : null }),
      ];
      if (hl.dead) {
        const total = (hl.dead.live || 0) + (hl.dead.dead || 0);
        cards.push(statCard({ label: t('tstats.health.dead'), icon: 'eraser', value: num(hl.dead.dead ?? 0), hint: total > 0 ? t('tstats.health.deadHint', { percent: pct((hl.dead.dead || 0) / total) }) : null }));
      } else if (size.free !== null && size.free !== undefined) {
        cards.push(statCard({ label: t('tstats.health.free'), icon: 'eraser', value: fmtBytes(size.free), hint: size.free_scope === 'database' ? t('tstats.health.freeDatabase') : t('tstats.health.freeTable') }));
      }
      const parts = [h('div', { class: 'grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4' }, cards)];

      // warnings
      const warnings = hl.warnings || [];
      const ops = MAINT_OPS[hl.driver] || [];
      const canMaintain = !ctx.readOnly && caps.maintenance !== false && !isView;
      if (warnings.length) {
        parts.push(h('ul', { class: 'divide-y divide-border rounded-lg border border-border', 'aria-label': t('tstats.health.warnings') }, warnings.map((w) => {
          const [ic, color] = SEVERITY[w.severity] || SEVERITY.info;
          const p = { ...w.params };
          if (typeof p.percent === 'number') p.percent = fmtNumber(p.percent / 100, { style: 'percent', maximumFractionDigits: 1 });
          if (typeof p.free === 'number') p.size = fmtBytes(p.free);
          if (typeof p.modified === 'number') p.modified = num(p.modified);
          const action = w.action && canMaintain && ops.includes(w.action)
            ? h('button', { type: 'button', class: 'btn btn-sm shrink-0', onClick: () => navigate(href.table(conn, db, schema, table, 'ops', { section: 'maintenance' })) },
              icon(w.action === 'analyze' ? 'gauge' : 'sparkles'), t('tstats.health.runOp', { op: t(`ops.maint.${w.action}`) }))
            : null;
          return h('li', { class: 'flex flex-col gap-2 p-3 sm:flex-row sm:items-start' },
            h('span', { class: cls('mt-0.5 shrink-0', color) }, icon(ic)),
            h('div', { class: 'min-w-0 flex-1 space-y-0.5', dir: 'auto' },
              h('div', { class: 'text-[13.5px] font-medium' }, t(`tstats.warn.${w.id}.title`, p)),
              h('p', { class: 'text-[13px] text-muted' }, t(`tstats.warn.${w.id}.detail`, p))),
            action);
        })));
      } else {
        parts.push(callout('success', t('tstats.health.ok')));
      }

      // identity headroom
      if ((hl.identity || []).length) {
        parts.push(h('div', { class: 'space-y-2' },
          h('h3', { class: 'text-[12.5px] font-medium text-muted' }, t('tstats.health.identity')),
          hl.identity.map((idn) => {
            const tone = levelTone(idn.level);
            const value = idn.current === null || idn.current === undefined ? t('tstats.health.identityUnknown')
              : t('tstats.health.identityValue', { current: num(idn.current), max: num(idn.max) });
            return h('div', { class: 'grid grid-cols-1 items-center gap-x-3 gap-y-1 sm:grid-cols-[minmax(8rem,14rem)_1fr_auto]' },
              h('div', { class: 'min-w-0 truncate text-[13px]' }, h('span', { class: 'font-mono', dir: 'auto' }, idn.column), ' ', h('span', { class: 'text-xs text-muted', dir: 'ltr' }, idn.type)),
              h('div', { role: 'meter', 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-valuenow': String(idn.percent ?? 0), 'aria-label': t('tstats.health.identityFor', { column: idn.column }) }, bar(barPercent((idn.percent ?? 0) / 100), tone, 'h-2')),
              h('div', { class: cls('text-xs tabular-nums', tone === 'success' ? 'text-muted' : `text-${tone}`) },
                // <bdi>: keeps "12% · 6 of 255" in order in right-to-left layouts
                idn.percent !== null && idn.percent !== undefined ? [h('bdi', {}, fmtNumber(idn.percent / 100, { style: 'percent', maximumFractionDigits: 2 })), ' · '] : null, h('bdi', {}, value)));
          })));
      }

      // maintenance timestamps (only the keys the engine reports)
      const m = hl.maintenance || {};
      const keys = MAINT_KEYS.filter((k) => Object.prototype.hasOwnProperty.call(m, k));
      if (keys.length) {
        parts.push(h('div', { class: 'space-y-1.5' },
          h('h3', { class: 'text-[12.5px] font-medium text-muted' }, t('tstats.health.maintenance')),
          h('dl', { class: 'grid grid-cols-1 gap-x-6 gap-y-1 text-[13px] sm:grid-cols-2' }, keys.map((k) => h('div', { class: 'flex min-w-0 justify-between gap-3 border-b border-border py-1' },
            h('dt', { class: 'text-muted' }, t(`tstats.m.${k}`)),
            // NULL: "never" for VACUUM/ANALYZE runs, unknown for the rest (e.g. MySQL UPDATE_TIME after a restart)
            h('dd', { class: 'truncate tabular-nums' }, m[k] ? fmtDate(m[k]) : (k.startsWith('last_') ? t('tstats.health.never') : '—')))))));
      }
      if ((hl.unavailable || []).length) parts.push(h('p', { class: 'text-xs text-muted' }, t('tstats.health.unavailable')));
      healthBox.replaceChildren(...parts);
    }

    // ------------------------------------------------------------ column profile
    let profile = null;
    let full = false;        // mode of the last requested run (Retry repeats it)
    let profileFull = false; // mode of the profile shown: "Analyze again" and the details use the same rows

    async function stop() {
      const run = current;
      if (!run || run.stopping) return;
      run.stopping = true;
      setRunning(true);
      for (let attempt = 0; attempt < 6 && current === run; attempt++) {
        try {
          const res = await api('sql.cancel', { conn, run_id: run.runId });
          if (res?.cancelled) return;
          if (res?.found) break;
        } catch (e) { toastError(e); break; }
        await new Promise((r) => setTimeout(r, 400));
      }
      if (current === run) { toast.error(t('sql.cancelFailed')); run.stopping = false; setRunning(true); }
    }

    const runBtn = h('button', { type: 'button', class: 'btn btn-primary btn-sm' });
    const stopBtn = h('button', { type: 'button', class: 'btn btn-sm', hidden: true, title: t('sql.stopHint'), onClick: stop }, icon('square'), t('sql.stop'));
    const status = h('span', { class: 'text-xs text-muted', role: 'status', 'aria-live': 'polite' });
    profileActions.replaceChildren(status, stopBtn, runBtn);
    runBtn.addEventListener('click', () => runProfile(profileFull));

    function setRunning(on) {
      runBtn.disabled = on;
      runBtn.replaceChildren(icon('play'), t(profile ? 'tstats.profile.rerun' : 'tstats.profile.run'));
      stopBtn.hidden = !on || !caps.cancel;
      stopBtn.disabled = !!current?.stopping;
      stopBtn.replaceChildren(icon('square'), t(current?.stopping ? 'sql.stopping' : 'sql.stop'));
      clearInterval(tick);
      if (on) {
        const started = performance.now();
        const upd = () => { status.textContent = t('tstats.profile.running', { time: fmtDuration(performance.now() - started) }); };
        upd();
        tick = setInterval(upd, 500);
      } else {
        status.textContent = '';
      }
    }
    setRunning(false);

    async function runProfile(wantFull) {
      if (current || !alive()) return;
      full = !!wantFull;
      const run = { runId: caps.cancel ? newRunId() : undefined, stopping: false };
      current = run;
      setRunning(true);
      if (!profile) profileBox.replaceChildren(h('div', { class: 'py-6 text-center' }, spinner({ label: t('tstats.profile.analyzing') })));
      try {
        const res = await api('table.profile', { ...base, full, run_id: run.runId });
        if (!alive() || current !== run) return;
        profile = res;
        profileFull = full;
        renderProfile();
        announce(t('tstats.profile.done', { n: num(res.columns.length) }));
      } catch (e) {
        if (!alive() || current !== run) return;
        if (e.code === 'cancelled') {
          if (profile) renderProfile(t('tstats.profile.stopped'));
          else profileBox.replaceChildren(callout('info', t('tstats.profile.stopped')), idleHint());
        } else {
          profileBox.replaceChildren(errorState(e, { onRetry: () => runProfile(full) }));
        }
      } finally {
        if (current === run) { current = null; if (alive()) setRunning(false); }
      }
    }

    function idleHint(large) {
      return h('div', { class: 'rounded-lg border border-dashed border-border p-4 text-center text-[13px] text-muted' },
        isView ? t('tstats.profile.viewHint') : large ? t('tstats.profile.bigHint', { n: num(large) }) : t('tstats.profile.hint'));
    }

    function sampleNote(p) {
      const s = p.sample || {};
      if (!s.sampled) {
        return h('div', { class: 'flex flex-wrap items-center gap-2 text-[12.5px] text-muted' },
          h('span', { class: 'badge badge-success' }, icon('check'), t('tstats.profile.allRows', { n: num(p.rows) })),
          h('span', {}, t('tstats.profile.took', { time: fmtDuration(p.time_ms) })));
      }
      return h('div', { class: 'flex flex-wrap items-center gap-2 rounded-lg border border-warning/30 bg-warning/10 px-3 py-2 text-[13px]' },
        h('span', { class: 'badge badge-warning' }, icon('filter'), t('tstats.profile.sampled', { n: num(p.rows) })),
        h('span', { class: 'min-w-0 flex-1' }, t(p.is_view ? 'tstats.profile.sampledView' : `tstats.profile.sampledHint.${s.mode === 'tablesample' ? 'tablesample' : 'limit'}`, { n: num(p.rows), total: p.estimate !== null && p.estimate !== undefined ? num(p.estimate) : '?' })),
        h('button', { type: 'button', class: 'btn btn-sm', onClick: () => runProfile(true) }, icon('table'), t('tstats.profile.full')));
    }

    function renderProfile(notice) {
      const p = profile;
      const rows = p.rows || 0;
      const tbody = h('tbody');
      const columnsCount = 7;
      p.columns.forEach((c, i) => {
        const detailId = `tstats-d-${i}`;
        const expandable = !c.error && (c.top || c.histogram);
        const toggle = h('button', {
          type: 'button', class: 'group inline-flex max-w-full items-center gap-1 text-start font-mono text-[12.5px] hover:text-accent disabled:cursor-default disabled:hover:text-fg',
          'aria-expanded': 'false', 'aria-controls': detailId, disabled: !expandable, title: expandable ? t('tstats.expand', { column: c.name }) : null,
        }, icon('chevron-right', cls('size-3.5 transition-transform group-aria-expanded:rotate-90 rtl:group-aria-expanded:-rotate-90', !expandable && 'invisible')), h('span', { class: 'truncate', dir: 'auto' }, c.name));
        const detailCell = h('td', { colspan: String(columnsCount), class: 'bg-surface-2/40' });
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
        const nullsCell = c.nulls === null || c.nulls === undefined ? dash() : h('div', { class: 'min-w-[7rem] space-y-1' },
          h('div', { class: 'flex justify-between gap-2 tabular-nums' }, h('span', {}, num(c.nulls)), h('span', { class: 'text-muted' }, rows > 0 ? pct(c.nulls / rows) : '')),
          bar(barPercent(c.null_share ?? 0), (c.null_share ?? 0) >= 0.5 ? 'warning' : 'accent'));
        let avg = dash();
        if (c.avg !== null && c.avg !== undefined) avg = h('span', { class: 'tabular-nums' }, fmtNumber(c.avg, { maximumFractionDigits: 2 }));
        else if (c.avg_length !== null && c.avg_length !== undefined) avg = h('span', { class: 'tabular-nums' }, t(c.length_unit === 'bytes' ? 'tstats.avgBytes' : 'tstats.avgChars', { n: fmtNumber(c.avg_length, { maximumFractionDigits: 1 }) }));
        tbody.append(h('tr', {},
          h('td', { class: 'max-w-[16rem]' }, toggle),
          h('td', { class: 'max-w-[10rem] truncate font-mono text-[12px] text-muted', dir: 'ltr', title: c.type }, c.type),
          h('td', {}, c.error ? h('span', { class: 'text-danger', title: c.error }, icon('circle-alert', 'inline size-3.5'), ' ', t('tstats.colError')) : nullsCell),
          h('td', { class: 'num' }, c.distinct === null || c.distinct === undefined ? dash() : num(c.distinct)),
          h('td', { class: 'max-w-[12rem] truncate' }, c.min === null || c.min === undefined ? dash() : valueNode(c.min)),
          h('td', { class: 'max-w-[12rem] truncate' }, c.max === null || c.max === undefined ? dash() : valueNode(c.max)),
          h('td', { class: 'num' }, avg)), detailRow);
      });
      const th = (key, num_) => h('th', { class: num_ ? 'num' : null, scope: 'col' }, t(`tstats.col.${key}`));
      profileBox.replaceChildren(...[
        notice ? callout('info', notice) : null,
        sampleNote(p),
        rows === 0 ? callout('info', t('tstats.profile.noRows')) : null,
        h('div', { class: 'overflow-x-auto rounded-lg border border-border' },
          h('table', { class: 'table-grid' },
            h('caption', { class: 'sr-only' }, t('tstats.profile.title')),
            h('thead', {}, h('tr', {}, th('column'), th('type'), th('nulls'), th('distinct', true), th('min'), th('max'), th('avg', true))),
            tbody)),
      ].filter(Boolean));
    }

    async function loadDetail(c, cell, onFail) {
      cell.replaceChildren(h('div', { class: 'p-2' }, spinner({ label: t('common.loading') })));
      let d;
      try {
        d = await api('table.profileColumn', { ...base, column: c.name, full: profileFull });
      } catch (e) {
        onFail();
        if (alive()) cell.replaceChildren(errorState(e, { className: 'py-4' }));
        return;
      }
      if (!alive()) return;
      const panels = [];
      if (c.top) panels.push(topPanel(d.top || []));
      if (c.histogram) panels.push(histogramPanel(d));
      cell.replaceChildren(h('div', { class: 'grid gap-4 p-2 md:grid-cols-2' }, panels));
    }

    function topPanel(top) {
      const total = top.reduce((a, x) => a + x.count, 0);
      const widths = relativeWidths(top.map((x) => x.count));
      return h('div', { class: 'min-w-0 space-y-1.5' },
        h('h3', { class: 'text-[12.5px] font-medium text-muted' }, t('tstats.detail.top')),
        top.length ? h('ol', { class: 'space-y-1' }, top.map((x, i) => h('li', { class: 'grid grid-cols-[minmax(0,1fr)_minmax(3rem,40%)_auto] items-center gap-2 text-[12.5px]' },
          h('div', { class: 'min-w-0 truncate' }, valueNode(x.value)),
          bar(widths[i], 'accent', 'h-2'),
          h('span', { class: 'text-end tabular-nums text-muted' }, num(x.count), profile?.rows ? ` · ${pct(x.count / profile.rows)}` : '')))) : h('p', { class: 'text-[13px] text-muted' }, t('tstats.detail.empty')),
        total && profile?.rows && total < profile.rows ? h('p', { class: 'text-xs text-muted' }, t('tstats.detail.otherValues', { n: num(profile.rows - total) })) : null);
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

    // ------------------------------------------------------------ start
    profileBox.replaceChildren(idleHint());
    if (isView) return; // views: never automatic (the view query may be expensive)
    const hl = await loadHealth(false);
    if (!alive() || !hl) return;
    if (shouldAutoProfile(hl)) runProfile(false);
    else if (!current && !profile) profileBox.replaceChildren(idleHint(hl.rows?.exact ?? hl.rows?.estimate ?? null));
  },

  destroy() {
    gen++;
    clearInterval(tick);
    // A running profile keeps going server-side until its query ends or hits query_timeout;
    // stop it so leaving the tab does not leave a full scan behind.
    const run = current;
    current = null;
    if (run?.runId) api('sql.cancel', { conn: currentConn, run_id: run.runId }).catch(() => {});
  },
};
