/**
 * Table "Statistics" tab: health panel (row counts, sizes, reclaimable space, auto-increment
 * headroom, maintenance timestamps, warnings with a link to the matching maintenance operation)
 * and the column profile (NULL share, distinct, min/max, averages; per column the top 10 values
 * and a histogram). Data: table.health (cheap catalog queries, loaded on open), table.profile /
 * table.profileColumn (on demand; small tables auto-run; large tables are sampled server-side,
 * "Profile full table" reads everything; Stop uses sql.cancel with the same run_id).
 * Views get the column profile only.
 */
import { h, setChildren } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { toast, toastError, announce } from '../ui/toast.js';
import { skeleton, errorState, callout, refreshButton, spinner } from '../ui/feedback.js';
import { t, fmtDuration } from '../i18n/index.js';
import { api } from '../api.js';
import { href, navigate } from '../router.js';
import { getObjects } from '../data.js';
import { newRunId, cancelRun } from './_run-cancel.js';
import { shouldAutoProfile } from './_table-stats-math.js';
import { num } from './_table-stats-parts.js';
import { healthPanel } from './_table-stats-health.js';
import { profilePanel, columnDetail } from './_table-stats-profile.js';

// Render generation: async work of a previous render (e.g. a quick switch to another table's
// Statistics tab) checks it and stops instead of starting a profile for the old table.
let gen = 0;
let current = null; // running profile request {runId, stopping, ended}
let currentConn = null;
let tick = null;

/** Whether the object is a view (table.health answers is_view anyway, so a failure counts as table). */
async function isViewName({ conn, db, schema, table }) {
  try {
    const o = await getObjects(conn, db, schema);
    return (o.views || []).some((v) => v.name === table) || (o.tables || []).some((x) => x.name === table && x.type === 'view');
  } catch { return false; }
}

const card = (id, title, desc, actions, body) => h('section', { class: 'card space-y-3 p-3 sm:p-4', 'aria-labelledby': id },
  h('div', { class: 'flex flex-wrap items-start gap-2' },
    h('div', { class: 'min-w-0 flex-1' }, h('h2', { id, class: 'text-[15px] font-semibold' }, title), desc ? h('p', { class: 'mt-0.5 text-[13px] text-muted' }, desc) : null),
    actions),
  body);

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

    const isView = await isViewName(base);
    if (!alive()) return;

    const healthBox = h('div', { class: 'space-y-3' });
    const profileBox = h('div', { class: 'space-y-3' });
    const sections = [];
    if (isView) sections.push(callout('info', t('tstats.health.view')));
    else sections.push(card('tstats-h-health', t('tstats.health.title'), null, refreshButton(() => loadHealth(true)), healthBox));
    const profileActions = h('div', { class: 'flex flex-wrap items-center gap-2' });
    sections.push(card('tstats-h-profile', t('tstats.profile.title'), t('tstats.profile.desc'), profileActions, profileBox));
    scroller.replaceChildren(h('div', { class: 'mx-auto w-full max-w-6xl space-y-4 p-3 sm:p-4' }, sections));

    // ------------------------------------------------------------ health
    async function loadHealth(force) {
      healthBox.replaceChildren(skeleton({ rows: 3, className: 'p-0' }));
      let health;
      try {
        health = await api('table.health', base);
      } catch (e) {
        if (alive()) healthBox.replaceChildren(errorState(e, { onRetry: () => loadHealth(true) }));
        return null;
      }
      if (!alive()) return null;
      setChildren(healthBox, healthPanel(health, {
        canMaintain: !ctx.readOnly && caps.maintenance !== false && !isView,
        onMaintenance: () => navigate(href.table(conn, db, schema, table, 'ops', { section: 'maintenance' })),
      }));
      if (force) announce(t('tstats.health.title'));
      return health;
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
      try {
        if (await cancelRun(conn, run.runId, () => current === run)) return;
      } catch (e) { toastError(e); }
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
      const run = { runId: caps.cancel ? newRunId() : undefined, stopping: false, ended: false };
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
        run.ended = true;
        if (current === run) { current = null; if (alive()) setRunning(false); }
      }
    }

    function idleHint(large) {
      return h('div', { class: 'rounded-lg border border-dashed border-border p-4 text-center text-[13px] text-muted' },
        isView ? t('tstats.profile.viewHint') : large ? t('tstats.profile.bigHint', { n: num(large) }) : t('tstats.profile.hint'));
    }

    function renderProfile(notice) {
      setChildren(profileBox, profilePanel(profile, { notice, onProfileAll: () => runProfile(true), loadDetail }));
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
      cell.replaceChildren(columnDetail(c, d, profile?.rows));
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
    if (run?.runId) cancelRun(currentConn, run.runId, () => !run.ended).catch(() => {});
  },
};
