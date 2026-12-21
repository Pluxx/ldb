/**
 * Server monitor: what is charted and shown as KPI tiles per engine.
 * @module views/_monitor-kpis
 */
import { t, fmtNumber, fmtBytes, fmtDuration } from '../i18n/index.js';
import { summary } from './_monitor-math.js';
import { timeChart } from './_monitor-chart.js';

const C = ['var(--mon-1)', 'var(--mon-2)', 'var(--mon-3)', 'var(--mon-4)'];

const num = (v, d = 1) => fmtNumber(v, { maximumFractionDigits: v !== null && Math.abs(v) < 10 ? d : 0 });
const compact = (v) => fmtNumber(v, { notation: 'compact', maximumFractionDigits: 1 });
const pct = (v) => (v === null || v === undefined ? '—' : `${fmtNumber(v, { maximumFractionDigits: v >= 99 ? 2 : 1 })} %`);
const rateBytes = (v) => `${fmtBytes(v)}/s`;

/** Time-series charts of the engine, in display order. */
export function engineCharts(driver) {
  const isMy = driver === 'mysql';
  const isPg = driver === 'pgsql';
  return [
    timeChart({ title: t(isPg ? 'monitor.chart.tps' : isMy ? 'monitor.chart.qps' : 'monitor.chart.batches'), series: [{ key: 'qps', label: t(isPg ? 'monitor.kpi.tps' : isMy ? 'monitor.kpi.qps' : 'monitor.kpi.batches'), color: C[0] }], fmt: (v, axis) => (axis ? compact(v) : num(v)) }),
    isMy || isPg ? timeChart({
      title: t(isPg ? 'monitor.chart.mixRows' : 'monitor.chart.mix'), stacked: true, fmt: (v, axis) => (axis ? compact(v) : num(v)),
      series: ['select', 'insert', 'update', 'delete'].map((k, i) => ({ key: k, label: t(`monitor.mix.${isPg ? `${k}Rows` : k}`), color: C[i] })),
    }) : null,
    timeChart({
      title: t('monitor.chart.connections'), fmt: (v, axis) => (axis ? compact(v) : fmtNumber(v)),
      series: [{ key: 'connections', label: t('monitor.series.connected'), color: C[0] }, { key: 'running', label: t(isPg ? 'monitor.series.active' : 'monitor.series.running'), color: C[1] },
        ...(isPg ? [{ key: 'idle_in_tx', label: t('monitor.series.idleInTx'), color: C[2] }] : [])],
    }),
    timeChart({ title: t(isMy ? 'monitor.chart.bufferPool' : 'monitor.chart.cache'), zero: false, max: 100, minSpan: 5, series: [{ key: 'hit', label: t('monitor.kpi.hit'), color: C[2] }], fmt: pct }),
    isMy ? timeChart({ title: t('monitor.chart.traffic'), fmt: rateBytes, series: [{ key: 'bytes_in', label: t('monitor.series.in'), color: C[0] }, { key: 'bytes_out', label: t('monitor.series.out'), color: C[1] }] }) : null,
  ].filter(Boolean);
}

const lastValue = (points, key) => summary(points.slice(-3), key)?.last ?? null;

/**
 * KPI tiles (options of statCard).
 * @param {string} driver
 * @param {object[]} points  derived samples (rates)
 * @param {object|null} snap  latest server.metrics result
 * @param {number} windowMs  averages cover this time
 */
export function kpiTiles(driver, points, snap, windowMs) {
  const isMy = driver === 'mysql';
  const isPg = driver === 'pgsql';
  const g = snap?.gauges || {};
  const recent = points.filter((p) => p.ts >= Date.now() - windowMs);
  const avg = (k) => { const v = recent.map((p) => p[k]).filter(Number.isFinite); return v.length ? v.reduce((a, b) => a + b, 0) / v.length : null; };
  const q = lastValue(points, 'qps');
  const hit = lastValue(points, 'hit');
  const tiles = [
    { label: t(isPg ? 'monitor.kpi.tps' : isMy ? 'monitor.kpi.qps' : 'monitor.kpi.batches'), value: q === null ? '—' : num(q), hint: avg('qps') === null ? null : t('monitor.kpi.avg', { v: num(avg('qps')) }), icon: 'zap' },
    { label: t('monitor.kpi.connections'), value: g.connections === undefined ? '—' : (g.max_connections ? `${fmtNumber(g.connections)} / ${fmtNumber(g.max_connections)}` : fmtNumber(g.connections)), hint: g.max_connections ? t('monitor.kpi.ofMax', { pct: fmtNumber(g.connections / g.max_connections * 100, { maximumFractionDigits: 0 }) }) : null, icon: 'plug' },
    { label: t(isPg ? 'monitor.kpi.active' : 'monitor.kpi.running'), value: g.running === undefined ? '—' : fmtNumber(g.running), hint: isPg && g.idle_in_tx !== undefined ? t('monitor.kpi.idleInTx', { n: fmtNumber(g.idle_in_tx) }) : null, icon: 'activity' },
    { label: t(isMy ? 'monitor.kpi.bpHit' : 'monitor.kpi.hit'), value: pct(hit ?? g.cache_hit_ratio ?? null), hint: g.cache_hit_ratio !== undefined && hit !== null ? t('monitor.kpi.sinceStart', { v: pct(g.cache_hit_ratio) }) : null, icon: 'gauge' },
  ];
  return [...tiles, ...(isMy ? mysqlTiles(points, snap) : isPg ? pgsqlTiles(snap) : sqlsrvTiles(snap))];
}

function mysqlTiles(points, snap) {
  const sl = lastValue(points, 'slow');
  const rx = lastValue(points, 'bytes_in');
  const tx = lastValue(points, 'bytes_out');
  return [
    { label: t('monitor.kpi.slow'), value: sl === null ? '—' : num(sl), hint: snap ? t('monitor.kpi.total', { n: fmtNumber(snap.counters.slow_queries) }) : null, icon: 'timer' },
    { label: t('monitor.kpi.traffic'), value: rx === null ? '—' : `↓ ${rateBytes(rx)}`, hint: tx === null ? null : `↑ ${rateBytes(tx)}`, icon: 'arrow-up-down' },
  ];
}

function pgsqlTiles(snap) {
  const g = snap?.gauges || {};
  return [
    { label: t('monitor.kpi.waiting'), value: g.waiting === undefined ? '—' : fmtNumber(g.waiting), icon: 'timer' },
    g.replication_lag !== undefined
      ? { label: t('monitor.kpi.replLag'), value: fmtDuration(g.replication_lag * 1000), hint: g.replicas ? t('monitor.kpi.replicas', { n: fmtNumber(g.replicas) }) : null, icon: 'network' }
      : { label: t('monitor.kpi.deadlocks'), value: snap ? fmtNumber(snap.counters.deadlocks) : '—', hint: t('monitor.kpi.sinceStartShort'), icon: 'warning' },
  ];
}

function sqlsrvTiles(snap) {
  const g = snap?.gauges || {};
  return [
    { label: t('monitor.kpi.ple'), value: g.page_life_expectancy === undefined ? '—' : fmtDuration(g.page_life_expectancy * 1000), icon: 'timer' },
    { label: t('monitor.kpi.blocked'), value: g.blocked === undefined ? '—' : fmtNumber(g.blocked), icon: 'warning' },
  ];
}
