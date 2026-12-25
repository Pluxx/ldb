/**
 * Results pane of the SQL editor: keeps the last run of every editor tab and shows the one of the
 * active tab — a ticker with Stop while it runs, then one result per statement (badges, export
 * menu, grid; editable when the server returns `editable`).
 * @module views/_sql-results
 */
import { h, setChildren, isMac } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { createResultView, resultExportItems } from '../ui/resultview.js';
import { createTabs } from '../ui/tabs.js';
import { bindMenu } from '../ui/menu.js';
import { announce } from '../ui/toast.js';
import { callout, emptyState, spinner } from '../ui/feedback.js';
import { noteInTitle } from '../ui/titlenote.js';
import { t, plural, fmtNumber, fmtDuration } from '../i18n/index.js';
import { api } from '../api.js';
import { href, navigate } from '../router.js';

/**
 * @typedef {object} Run  a finished run
 * @property {object[]} items  QueryResult per statement
 * @property {number} active  index of the shown item
 * @property {string|null} [db]  where it ran
 * @property {string|null} [schema]
 * @property {string} [tx]
 * @property {boolean} [rolledBack]
 * @property {boolean} [cancelled]
 * @property {string[]} [warnings]
 * @property {number} [elapsed]  ms, client side
 */

/** "3.2 s" — one decimal, for the running ticker and cancel messages. */
const secs = (ms) => fmtNumber(Math.max(0, ms) / 1000, { style: 'unit', unit: 'second', unitDisplay: 'short', minimumFractionDigits: 1, maximumFractionDigits: 1 });

/** Phones and tablets: a shortcut would be of no help. */
const noKeyboard = () => window.matchMedia('(hover: none) and (pointer: coarse)').matches;

/** Screen-reader summary of a finished run: rows / affected, cancelled or the first error. */
export function announceResult(r) {
  const items = r?.items || [];
  const err = items.find((x) => x.error && x.error_code !== 'cancelled');
  if (r?.cancelled || items.some((x) => x.error_code === 'cancelled')) announce(t('sql.cancelled'));
  else if (err) {
    announce(t('a11y.sqlFailed', { message: err.error }), { assertive: true });
    noteInTitle(`✗ ${t('sql.failed')}`);
  } else {
    const q = items.find((x) => x.is_result_set) || items[items.length - 1];
    if (!q) return;
    const sets = (q.more_results?.length || 0) + 1;
    const result = q.is_result_set ? plural('sql.rows', q.rows.length) : plural('sql.affected', q.affected ?? 0);
    announce(sets > 1 ? plural('sql.resultSetsCount', sets) : t('a11y.sqlDone', { result }));
    noteInTitle(`✓ ${sets > 1 ? plural('sql.resultSetsCount', sets) : result}`);
  }
}

/** Outcome badges of one statement. */
function resultBadges(q, r, readOnly) {
  const badge = (kind, ic, text, title) => h('span', { class: `badge${kind ? ` badge-${kind}` : ''}`, title }, ic ? icon(ic) : null, text);
  const bits = [];
  if (q.error_code === 'cancelled') bits.push(badge('warning', 'square', t('sql.cancelled')));
  else if (q.error) bits.push(badge('danger', 'circle-alert', t('sql.failed')));
  else if (q.is_result_set) bits.push(badge('success', 'check', plural('sql.rows', q.rows.length)));
  else bits.push(badge('success', 'check', plural('sql.affected', q.affected ?? 0)));
  if (q.truncated) bits.push(badge('warning', null, t('sql.truncated'), t('sql.truncatedHint')));
  if (q.insert_id) bits.push(badge('', null, t('sql.insertId', { id: q.insert_id })));
  if (r.rolledBack) bits.push(badge('warning', 'refresh', t('sql.rolledBack'), r.tx === 'dryrun' ? t('sql.rolledBackDryRun') : t('sql.rolledBackAtomic')));
  else if (r.tx === 'atomic' && !r.cancelled) bits.push(badge('success', 'layers', t('sql.committed'), t('sql.committedHint')));
  if (q.editable && !readOnly) bits.push(badge('accent', 'pencil', t('sql.editable'), t('sql.editableHint')));
  return bits;
}

/**
 * @param {object} o
 * @param {string|number} o.conn
 * @param {boolean} o.readOnly  results are never editable
 * @param {string} o.quote  identifier quote
 * @param {string} [o.dialect]
 * @param {boolean} o.canCancel  offer Stop while running
 * @param {() => {id: string, db: string|null, schema: string|null}} o.activeTab
 * @param {() => void} o.onStop
 */
export function createResultsPane({ conn, readOnly, quote, dialect, canCancel, activeTab, onStop }) {
  const el = h('section', { class: 'flex min-h-0 flex-1 flex-col bg-surface', 'aria-label': t('sql.results') });
  /** @type {Map<string, Run|{running: {started: number, stopping: boolean}}>} by editor tab id */
  const runs = new Map();
  let currentGrid = null;
  let extraGrids = [];
  let ticker = null;
  let stopBtn = null;
  let tickTimer = null;

  function render() {
    const r = runs.get(activeTab().id);
    currentGrid?.destroy();
    currentGrid = null;
    extraGrids.forEach((g) => g.destroy());
    extraGrids = [];
    ticker = null;
    stopBtn = null;
    if (!r) renderEmpty();
    else if (r.running) renderRunning(r.running);
    else renderRun(r);
  }

  function renderEmpty() {
    setChildren(el, h('div', { class: 'flex flex-1 items-center justify-center overflow-auto' }, emptyState({
      icon: 'play', title: t('sql.noResults'),
      message: noKeyboard() ? t('sql.runHintTouch') : t('sql.runHint', { keys: `${isMac() ? '⌘' : 'Ctrl'}+Enter` }),
    })));
  }

  function renderRunning(run) {
    ticker = h('span', { class: 'text-[13px] tabular-nums text-muted', 'aria-live': 'off' }, secs(performance.now() - run.started));
    if (canCancel) {
      stopBtn = h('button', { type: 'button', class: 'btn btn-sm', title: `${t('sql.stopHint')} (Esc)`, onClick: onStop });
      drawStop(run);
    }
    setChildren(el, h('div', { class: 'flex flex-1 flex-col items-center justify-center gap-2' },
      spinner({ size: 'size-5', label: t('sql.running') }), ticker, stopBtn));
  }

  function drawStop(run) {
    if (!stopBtn) return;
    stopBtn.disabled = run.stopping;
    setChildren(stopBtn, icon('square'), h('span', {}, run.stopping ? t('sql.stopping') : t('sql.stop')));
  }

  function renderRun(r) {
    const items = r.items;
    const tabsEl = items.length > 1 ? createTabs({
      variant: 'segments',
      ariaLabel: t('sql.results'),
      className: 'border-b border-border px-2 py-1 overflow-x-auto',
      items: items.map((q, i) => ({ id: String(i), label: q.label || (q.error ? t('sql.resultError', { n: i + 1 }) : t('sql.resultN', { n: i + 1 })), icon: q.error ? 'circle-alert' : q.is_result_set ? 'table-2' : 'check', badge: q.is_result_set ? fmtNumber(q.rows.length) : null })),
      active: String(r.active),
      onSelect: (id) => { r.active = Number(id); render(); },
    }) : null;
    const q = items[r.active] || items[0];
    const notices = [];
    if (r.cancelled) notices.push(callout('warning', t('sql.cancelledAfter', { time: secs(r.elapsed ?? q?.time_ms ?? 0) })));
    (r.warnings || []).forEach((w) => notices.push(callout('warning', w)));
    const noticeBox = notices.length ? h('div', { class: 'space-y-1.5 border-b border-border px-3 py-2' }, notices) : null;
    if (!q) { // only comments, or stopped before the first statement
      setChildren(el, noticeBox, h('div', { class: 'flex flex-1 items-center justify-center overflow-auto' },
        emptyState({ icon: 'play', title: r.cancelled ? t('sql.cancelled') : t('sql.nothingToRun') })));
      return;
    }
    const shown = [resultHeader(q, r), resultBody(q, r)];
    setChildren(el, noticeBox, tabsEl?.el, tabsEl ? tabsEl.panel(h('div', { class: 'flex min-h-0 flex-1 flex-col' }, shown)) : shown);
  }

  function resultHeader(q, r) {
    return h('div', { class: 'flex flex-wrap items-center gap-2 border-b border-border px-3 py-1.5 text-xs' },
      resultBadges(q, r, readOnly),
      h('span', { class: 'flex items-center gap-1 text-muted tabular-nums' }, icon('timer', 'size-3.5'), fmtDuration(q.time_ms)),
      h('code', { class: 'min-w-0 flex-1 truncate font-mono text-xs text-muted', dir: 'ltr', title: q.sql }, q.sql),
      // several result sets: each set has its own export menu (set 1's also offers the server export)
      q.is_result_set && !q.error && !q.more_results?.length ? exportButton(q, r) : null);
  }

  function exportButton(q, r) {
    const button = h('button', { type: 'button', class: 'btn btn-ghost btn-sm', 'aria-label': t('browse.export') }, icon('download'), h('span', { class: 'hidden sm:inline' }, t('browse.export')));
    bindMenu(button, () => [...resultExportItems(currentGrid, q.rows.length, 'result'), { separator: true }, serverExport(q, r)], { align: 'end' });
    return button;
  }

  /** "Export result…" (server-side export of the statement, every format). */
  const serverExport = (q, r) => ({ label: t('export.queryResult'), icon: 'download', onSelect: () => navigate(href.export(conn, { db: r.db || undefined, schema: r.schema || undefined, query: q.sql })) });

  function resultBody(q, r) {
    const editable = !readOnly && q.is_result_set && !q.error && q.editable && q.editable.primary_key?.every((k) => q.columns.some((c) => c.name === k));
    const view = createResultView(q, {
      firstExportItems: () => [serverExport(q, r)],
      quote,
      dialect,
      columns: q.is_result_set ? q.columns.map((c) => ({ name: c.name, type: c.type, primary: !!q.editable?.primary_key?.includes(c.name) && c.table === q.editable?.table })) : undefined,
      tableName: q.editable?.table || 'result',
      editable: !!editable,
      onEdit: editable ? async (di, ci, value, orig) => {
        const key = Object.fromEntries(q.editable.primary_key.map((k) => [k, orig[q.columns.findIndex((c) => c.name === k)]]));
        const { database, schema, table } = q.editable;
        await api('table.update', { conn, db: database, schema: schema || undefined, table, key, values: { [q.columns[ci].name]: value } });
      } : undefined,
    });
    currentGrid = view.grid;
    extraGrids.push(...view.grids.slice(1));
    return view.el;
  }

  return {
    el,
    render,
    /** @param {string} tabId @returns {Run|undefined} */
    get: (tabId) => runs.get(tabId),
    /** @param {string} tabId @param {Run} run */
    set: (tabId, run) => runs.set(tabId, run),
    forget: (tabId) => runs.delete(tabId),
    /** @param {{tabId: string, started: number, stopping: boolean}} run */
    showRunning(run) {
      runs.set(run.tabId, { running: run });
      clearInterval(tickTimer);
      tickTimer = setInterval(() => { if (ticker) ticker.textContent = secs(performance.now() - run.started); }, 100);
      render();
      el.setAttribute('aria-busy', 'true');
    },
    /** The run's `stopping` flag changed. */
    updateRunning: drawStop,
    endRunning() {
      clearInterval(tickTimer);
      el.removeAttribute('aria-busy');
    },
    dispose() {
      clearInterval(tickTimer);
      currentGrid?.destroy();
      extraGrids.forEach((g) => g.destroy());
    },
  };
}
