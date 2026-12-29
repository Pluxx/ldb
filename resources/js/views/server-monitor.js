/**
 * Server monitor (route #/c/{conn}/server/monitor): live KPI tiles and time-series charts from
 * `server.metrics` (rates computed client-side from counter deltas), top statements
 * (`server.slowLog`), tuning hints (`server.advice`) and long-running queries (kill: WRITE,
 * hidden on read-only connections). Samples live in memory only (ring buffer, ≤ 60 min);
 * polling pauses while the browser tab is hidden and stops when the view is destroyed.
 */
import { h, cls, setChildren, uid } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { viewerDialog } from '../ui/modal.js';
import { errorState, emptyState, callout, statCard, refreshButton } from '../ui/feedback.js';
import { t, fmtNumber, fmtDuration } from '../i18n/index.js';
import { storage } from '../store.js';
import { href } from '../router.js';
import { getOverview } from '../data.js';
import { killProcess } from './_kill-process.js';
import { engineCharts, kpiTiles } from './_monitor-kpis.js';
import { createSampler } from './_monitor-sampler.js';

const WINDOWS = [5, 15, 60]; // minutes
const INTERVALS = [2, 5, 10]; // seconds

let stopFn = null;
let gen = 0; // render generation: a render that awaited past its destroy() stops there

const stored = (key, allowed) => { const v = storage.get(key); return allowed.includes(v) ? v : 5; };

function selectEl(label, values, current, fmtLabel, onChange) {
  const id = uid('mon');
  return h('label', { for: id, class: 'flex items-center gap-1.5 text-[12.5px] text-muted' }, label,
    h('select', { id, class: 'select select-sm h-[1.875rem] w-auto text-[12.5px]', onChange: (e) => onChange(Number(e.target.value) || e.target.value) },
      values.map((v) => h('option', { value: String(v), selected: String(v) === String(current) }, fmtLabel(v)))));
}

const section = (id, title, extra, body) => h('section', { class: 'space-y-2', 'aria-labelledby': id },
  h('div', { class: 'flex flex-wrap items-center gap-2' }, h('h2', { id, class: 'me-auto text-[15px] font-semibold' }, title), extra), body);

/**
 * Table of long-running queries.
 * @param {object[]} rows  `long` of server.metrics
 * @param {((id: unknown) => void)|null} onKill  null: no kill buttons
 */
function longQueries(rows, onKill) {
  if (!rows.length) return h('p', { class: 'px-4 py-3 text-[13px] text-muted' }, t('monitor.long.none'));
  return h('table', { class: 'table-grid' },
    h('thead', {}, h('tr', {}, ['id', 'user', 'db', 'time', 'state', 'query'].map((k) => h('th', { class: cls(k === 'time' && 'num') }, t(`monitor.long.${k}`))),
      onKill ? h('th', {}, h('span', { class: 'sr-only' }, t('common.actions'))) : null)),
    h('tbody', {}, rows.map((r) => h('tr', { class: cls(r.time >= 60 && '[&>td]:bg-warning/10') },
      h('td', { class: 'num' }, r.id), h('td', { dir: 'auto' }, r.user ?? '—'), h('td', { dir: 'auto' }, r.db ?? '—'),
      h('td', { class: cls('num whitespace-nowrap', r.time >= 60 && 'font-semibold text-warning') }, fmtDuration(r.time * 1000)),
      h('td', { class: 'whitespace-nowrap text-muted', dir: 'auto' }, r.state ?? '—'),
      h('td', { class: 'max-w-[28rem]' }, h('button', { type: 'button', class: 'link block max-w-full truncate text-start font-mono text-xs', dir: 'ltr', title: r.query, onClick: () => viewerDialog({ title: t('admin.proc.query', { id: r.id }), text: r.query || '', language: 'sql' }) }, r.query || '—')),
      onKill ? h('td', { class: 'w-10 text-end' }, h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon', 'aria-label': t('admin.proc.killNamed', { id: r.id }), title: t('admin.proc.kill'), onClick: () => onKill(r.id) }, icon('circle-x'))) : null))));
}

export default {
  title: () => t('monitor.title'),

  async render(el, ctx) {
    this.destroy();
    const myGen = gen;
    const { conn, caps } = ctx;
    const canKill = !ctx.readOnly && !!caps.kill;
    if (!caps.monitor) { el.replaceChildren(emptyState({ icon: 'gauge', title: t('monitor.unsupported') })); return; }
    const overview = await getOverview(conn).catch(() => null);
    if (myGen !== gen) return;
    const driver = overview?.info?.driver || '';

    let windowMin = stored('monitor.window', WINDOWS);
    const interval = stored('monitor.interval', INTERVALS);
    let loadAdvice = () => {};
    const charts = engineCharts(driver);

    const status = h('span', { class: 'badge', 'aria-live': 'polite' });
    const pauseBtn = h('button', { type: 'button', class: 'btn btn-sm', onClick: () => sampler.togglePaused() });
    const tiles = h('section', { class: 'grid grid-cols-2 gap-2 sm:grid-cols-3 sm:gap-3 xl:grid-cols-6', 'aria-label': t('monitor.kpis') });
    const longBox = h('div', { class: 'card overflow-x-auto' });
    const topBox = h('div', { class: 'space-y-2' });
    const adviceBox = h('div', { class: 'space-y-2' });
    const errBox = h('div');

    const controls = h('div', { class: 'flex flex-wrap items-center gap-2' },
      selectEl(t('monitor.window'), WINDOWS, windowMin, (v) => t('monitor.minutes', { n: fmtNumber(v) }), (v) => { windowMin = v; storage.set('monitor.window', v); redraw(); }),
      selectEl(t('monitor.interval'), INTERVALS, interval, (v) => t('monitor.seconds', { n: fmtNumber(v) }), (v) => { storage.set('monitor.interval', v); sampler.setInterval(v); }),
      pauseBtn, status);

    const body = h('div', { class: 'w-full space-y-5 p-4 sm:p-6' },
      controls, errBox, tiles,
      h('div', { class: 'grid gap-3 lg:grid-cols-2' }, charts.map((c) => c.el)),
      section('mon-long', t('monitor.long.title', { n: fmtNumber(10) }), caps.processes ? h('a', { href: href.serverTab(conn, 'processes'), class: 'btn btn-ghost btn-sm' }, icon('activity'), t('monitor.long.all')) : null, longBox),
      section('mon-top', t('monitor.top.title'), null, topBox),
      section('mon-adv', t('monitor.advice.title'), refreshButton(() => loadAdvice()), adviceBox));

    el.replaceChildren(
      h('div', { class: 'border-b border-border bg-surface' },
        h('div', { class: 'flex items-center gap-2 px-4 py-3' },
          icon('chart-line', 'text-muted'),
          h('h1', { class: 'truncate text-[15px] font-semibold' }, t('monitor.title')),
          h('a', { href: href.server(conn), class: 'btn btn-ghost btn-sm ms-auto' }, icon('arrow-left'), h('span', { class: 'max-sm:sr-only' }, t('nav.server'))))),
      h('div', { class: 'min-h-0 flex-1 overflow-auto' }, body));

    // ---------------------------------------------------------------- live data
    function redraw() {
      const { last } = sampler;
      const now = last?.ts ? Math.max(Date.now(), last.ts) : Date.now();
      const points = sampler.points();
      const windowMs = windowMin * 60000;
      charts.forEach((c) => c.update(points, now - windowMs, now));
      setChildren(tiles, kpiTiles(driver, points, last, windowMs).map(statCard));
    }
    const drawLong = (rows) => setChildren(longBox, longQueries(rows, canKill ? (id) => killProcess(conn, driver, id) : null));

    const sampler = createSampler({
      conn, interval,
      onSample(snap) {
        errBox.replaceChildren();
        redraw();
        drawLong(snap.long || []);
      },
      onError: (e) => errBox.replaceChildren(callout('danger', `${t('monitor.error')} ${e.message}`)),
      onState() {
        const { live, paused } = sampler;
        setChildren(status, h('span', { class: cls('inline-block size-2 rounded-full', live ? 'bg-success' : 'bg-subtle') }), t(live ? 'monitor.live' : 'monitor.paused'));
        setChildren(pauseBtn, icon(paused ? 'play' : 'pause'), t(paused ? 'monitor.resume' : 'monitor.pause'));
        pauseBtn.setAttribute('aria-pressed', String(paused));
      },
    });
    stopFn = () => { sampler.stop(); charts.forEach((c) => c.destroy()); stopFn = null; };

    drawLong([]);
    redraw();
    sampler.start();
    import('./_monitor-panels.js').then((m) => {
      if (sampler.stopped) return;
      const pc = { conn, caps, isPg: driver === 'pgsql', stopped: () => sampler.stopped, selectEl };
      loadAdvice = () => m.advicePanel(adviceBox, pc);
      m.topQueries(topBox, pc);
      loadAdvice();
    }, (e) => setChildren(topBox, errorState(e)));
  },

  destroy() {
    gen++;
    stopFn?.();
  },
};
