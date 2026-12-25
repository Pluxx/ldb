/**
 * Server monitor: polls server.metrics and keeps the derived samples (ring buffer, ≤ 60 min).
 * Waits while paused or while the browser tab is hidden.
 * @module views/_monitor-sampler
 */
import { api } from '../api.js';
import { Ring, derive } from './_monitor-math.js';

const MAX_MS = 60 * 60 * 1000;
const MAX_FAILURES = 5;

const tabVisible = () => document.visibilityState === 'visible';

/**
 * @param {object} o
 * @param {string} o.conn
 * @param {number} o.interval  seconds
 * @param {(snap: object) => void} o.onSample
 * @param {(e: Error) => void} o.onError
 * @param {() => void} o.onState  paused / live may have changed
 */
export function createSampler({ conn, interval, onSample, onError, onState }) {
  const ring = new Ring(Math.ceil(MAX_MS / 2000) + 4);
  let last = null; // latest snapshot
  let paused = false;
  let stopped = false;
  let timer = null;
  let ctrl = null;
  let failures = 0;

  const schedule = () => { timer = setTimeout(tick, interval * 1000); };

  async function tick() {
    timer = null;
    if (stopped || paused || !tabVisible()) return;
    const request = new AbortController();
    ctrl = request;
    try {
      const snap = await api('server.metrics', { conn }, { signal: request.signal });
      if (stopped || request.signal.aborted) return;
      // Samples closer than 1 s (e.g. right after changing the interval) give noisy rates: skip.
      if (last && snap.ts - last.ts < 1000) { schedule(); return; }
      // After a long gap (paused, tab was hidden, network stall) rates start anew: an average of that time is not the current one.
      const isGap = last && snap.ts - last.ts > interval * 3000;
      const p = derive(isGap ? null : last, snap);
      last = snap;
      ring.push(p).prune(snap.ts - MAX_MS);
      failures = 0;
      onSample(snap);
    } catch (e) {
      if (stopped || e.code === 'aborted') return;
      failures++;
      onError(e);
      if (e.code === 'auth_required' || e.code === 'unsupported' || failures >= MAX_FAILURES) { setPaused(true); return; }
    } finally {
      if (ctrl === request) ctrl = null; // else: a newer request is running
    }
    if (!stopped && !paused && !timer) schedule();
  }

  function halt() { clearTimeout(timer); timer = null; ctrl?.abort(); ctrl = null; }
  function restart() { halt(); onState(); if (!paused) tick(); }
  function setPaused(v) { paused = v; restart(); }
  const onVisibility = () => { if (tabVisible()) restart(); else { halt(); onState(); } };
  document.addEventListener('visibilitychange', onVisibility);

  return {
    start: restart,
    setInterval(seconds) { interval = seconds; restart(); },
    togglePaused() { setPaused(!paused); },
    get paused() { return paused; },
    get live() { return !paused && tabVisible(); },
    get stopped() { return stopped; },
    get last() { return last; },
    points: () => ring.toArray(),
    stop() { stopped = true; halt(); document.removeEventListener('visibilitychange', onVisibility); },
  };
}
