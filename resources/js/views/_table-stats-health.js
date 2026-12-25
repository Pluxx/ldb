/**
 * Health panel of the table Statistics tab (table.health): row counts and sizes, warnings with a
 * link to the matching maintenance operation, auto-increment headroom, maintenance timestamps.
 * @module views/_table-stats-health
 */
import { h, cls } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { callout, statCard } from '../ui/feedback.js';
import { t, fmtNumber, fmtBytes, fmtDate } from '../i18n/index.js';
import { barPercent, levelTone } from './_table-stats-math.js';
import { num, pct, bar, isMissing } from './_table-stats-parts.js';

/** Maintenance operations the Operations tab offers per driver (same list as table-ops.js). */
const MAINT_OPS = {
  mysql: ['optimize', 'analyze'],
  pgsql: ['vacuum', 'analyze'],
  sqlite: ['analyze', 'vacuum'],
  sqlsrv: ['analyze', 'optimize'],
};
const MAINT_KEYS = ['created', 'updated', 'checked', 'stats_updated', 'stats_oldest', 'last_vacuum', 'last_autovacuum', 'last_analyze', 'last_autoanalyze'];
const SEVERITY = { danger: ['circle-alert', 'text-danger'], warning: ['warning', 'text-warning'], info: ['info', 'text-info'] };

const heading = (text) => h('h3', { class: 'text-[12.5px] font-medium text-muted' }, text);

function rowsCard({ exact, estimate }) {
  if (isMissing(exact)) {
    return statCard({ label: t('tstats.health.rows'), icon: 'rows', value: isMissing(estimate) ? null : t('tstats.approx', { n: num(estimate) }), hint: t('tstats.health.rowsEstimate') });
  }
  const was = !isMissing(estimate) && estimate !== exact ? ` · ${t('tstats.health.rowsEstimateWas', { n: num(estimate) })}` : '';
  return statCard({ label: t('tstats.health.rows'), icon: 'rows', value: num(exact), hint: t('tstats.health.rowsExact') + was });
}

/** Dead rows (PostgreSQL) or free space, whichever the engine reports. */
function reclaimableCard(dead, size) {
  if (dead) {
    const total = (dead.live || 0) + (dead.dead || 0);
    return statCard({ label: t('tstats.health.dead'), icon: 'eraser', value: num(dead.dead ?? 0), hint: total > 0 ? t('tstats.health.deadHint', { percent: pct((dead.dead || 0) / total) }) : null });
  }
  if (isMissing(size.free)) return null;
  return statCard({ label: t('tstats.health.free'), icon: 'eraser', value: fmtBytes(size.free), hint: size.free_scope === 'database' ? t('tstats.health.freeDatabase') : t('tstats.health.freeTable') });
}

function statCards(health) {
  const size = health.size || {};
  const bytes = (v) => (isMissing(v) ? null : fmtBytes(v));
  return h('div', { class: 'grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4' },
    rowsCard(health.rows || {}),
    statCard({ label: t('tstats.health.dataSize'), icon: 'hard-drive', value: bytes(size.data) }),
    statCard({ label: t('tstats.health.indexSize'), icon: 'layers', value: bytes(size.index) }),
    reclaimableCard(health.dead, size));
}

/** Warning parameters formatted for the texts. */
function warningTextParams(params) {
  const p = { ...params };
  if (typeof p.percent === 'number') p.percent = fmtNumber(p.percent / 100, { style: 'percent', maximumFractionDigits: 1 });
  if (typeof p.free === 'number') p.size = fmtBytes(p.free);
  if (typeof p.modified === 'number') p.modified = num(p.modified);
  return p;
}

function warningsList(warnings, ops, onMaintenance) {
  if (!warnings.length) return callout('success', t('tstats.health.ok'));
  return h('ul', { class: 'divide-y divide-border rounded-lg border border-border', 'aria-label': t('tstats.health.warnings') }, warnings.map((w) => {
    const [ic, color] = SEVERITY[w.severity] || SEVERITY.info;
    const p = warningTextParams(w.params);
    return h('li', { class: 'flex flex-col gap-2 p-3 sm:flex-row sm:items-start' },
      h('span', { class: cls('mt-0.5 shrink-0', color) }, icon(ic)),
      h('div', { class: 'min-w-0 flex-1 space-y-0.5', dir: 'auto' },
        h('div', { class: 'text-[13.5px] font-medium' }, t(`tstats.warn.${w.id}.title`, p)),
        h('p', { class: 'text-[13px] text-muted' }, t(`tstats.warn.${w.id}.detail`, p))),
      w.action && ops.includes(w.action)
        ? h('button', { type: 'button', class: 'btn btn-sm shrink-0', onClick: onMaintenance },
          icon(w.action === 'analyze' ? 'gauge' : 'sparkles'), t('tstats.health.runOp', { op: t(`ops.maint.${w.action}`) }))
        : null);
  }));
}

/** How much of the value range the auto-increment / identity columns have used. */
function identityHeadroom(identity) {
  if (!identity.length) return null;
  return h('div', { class: 'space-y-2' },
    heading(t('tstats.health.identity')),
    identity.map((idn) => {
      const tone = levelTone(idn.level);
      const value = isMissing(idn.current) ? t('tstats.health.identityUnknown')
        : t('tstats.health.identityValue', { current: num(idn.current), max: num(idn.max) });
      return h('div', { class: 'grid grid-cols-1 items-center gap-x-3 gap-y-1 sm:grid-cols-[minmax(8rem,14rem)_1fr_auto]' },
        h('div', { class: 'min-w-0 truncate text-[13px]' }, h('span', { class: 'font-mono', dir: 'auto' }, idn.column), ' ', h('span', { class: 'text-xs text-muted', dir: 'ltr' }, idn.type)),
        h('div', { role: 'meter', 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-valuenow': String(idn.percent ?? 0), 'aria-label': t('tstats.health.identityFor', { column: idn.column }) }, bar(barPercent((idn.percent ?? 0) / 100), tone, 'h-2')),
        h('div', { class: cls('text-xs tabular-nums', tone === 'success' ? 'text-muted' : `text-${tone}`) },
          // <bdi>: keeps "12% · 6 of 255" in order in right-to-left layouts
          isMissing(idn.percent) ? null : [h('bdi', {}, fmtNumber(idn.percent / 100, { style: 'percent', maximumFractionDigits: 2 })), ' · '], h('bdi', {}, value)));
    }));
}

/** Maintenance timestamps (only the keys the engine reports). */
function maintenanceDates(maintenance) {
  const keys = MAINT_KEYS.filter((k) => Object.prototype.hasOwnProperty.call(maintenance, k));
  if (!keys.length) return null;
  return h('div', { class: 'space-y-1.5' },
    heading(t('tstats.health.maintenance')),
    h('dl', { class: 'grid grid-cols-1 gap-x-6 gap-y-1 text-[13px] sm:grid-cols-2' }, keys.map((k) => h('div', { class: 'flex min-w-0 justify-between gap-3 border-b border-border py-1' },
      h('dt', { class: 'text-muted' }, t(`tstats.m.${k}`)),
      // NULL: "never" for VACUUM/ANALYZE runs, unknown for the rest (e.g. MySQL UPDATE_TIME after a restart)
      h('dd', { class: 'truncate tabular-nums' }, maintenance[k] ? fmtDate(maintenance[k]) : (k.startsWith('last_') ? t('tstats.health.never') : '—'))))));
}

/**
 * @param {object} health  table.health answer
 * @param {object} o
 * @param {boolean} o.canMaintain  offer the maintenance operation of a warning
 * @param {() => void} o.onMaintenance  go to the maintenance operations
 * @returns {(HTMLElement|null)[]}
 */
export function healthPanel(health, { canMaintain, onMaintenance }) {
  if (health.is_view) return [callout('info', t('tstats.health.view'))];
  return [
    statCards(health),
    warningsList(health.warnings || [], canMaintain ? MAINT_OPS[health.driver] || [] : [], onMaintenance),
    identityHeadroom(health.identity || []),
    maintenanceDates(health.maintenance || {}),
    (health.unavailable || []).length ? h('p', { class: 'text-xs text-muted' }, t('tstats.health.unavailable')) : null,
  ];
}
