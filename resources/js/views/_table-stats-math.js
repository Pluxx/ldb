/**
 * Pure helpers of the table Statistics tab (views/table-stats.js): auto-run decision, bar
 * widths, histogram labels. No DOM, unit-tested in _table-stats-math.test.mjs.
 */

/** Tables below this (estimated or exact) row count are profiled as soon as the tab opens. */
export const AUTO_PROFILE_MAX_ROWS = 10000;
/** …and below this size, so a never-analyzed big table with a 0 estimate does not auto-run. */
export const AUTO_PROFILE_MAX_BYTES = 64 * 1024 * 1024;

/**
 * Whether the column profile may start without a click: small base tables only (views can be
 * arbitrarily expensive queries, unknown sizes are treated as large).
 * @param {object|null} health  table.health answer
 */
export function shouldAutoProfile(health) {
  if (!health || health.is_view) return false;
  const rows = health.rows?.exact ?? health.rows?.estimate;
  if (typeof rows !== 'number' || rows >= AUTO_PROFILE_MAX_ROWS) return false;
  const bytes = (health.size?.data ?? 0) + (health.size?.index ?? 0);
  return bytes < AUTO_PROFILE_MAX_BYTES;
}

/** Share 0..1 → CSS width percentage (0..100), small non-zero shares stay visible. */
export function barPercent(share) {
  if (typeof share !== 'number' || !Number.isFinite(share) || share <= 0) return 0;
  return Math.min(100, Math.max(1, Math.round(share * 1000) / 10));
}

/** Widths (0..100) of bars relative to the largest value. */
export function relativeWidths(values) {
  const max = Math.max(0, ...values.map((v) => (Number.isFinite(v) ? v : 0)));
  return values.map((v) => (max > 0 && Number.isFinite(v) && v > 0 ? Math.max(1, Math.round((v / max) * 1000) / 10) : 0));
}

/** Headroom level → badge / bar tone. */
export const levelTone = (level) => (level === 'danger' ? 'danger' : level === 'warning' ? 'warning' : 'success');

/**
 * Bucket edges for display. Numbers: integers stay integers, others are rounded to a precision
 * that tells neighbouring edges apart; dates (Unix seconds) become Date objects.
 * @param {{from:number,to:number}} b
 * @param {'number'|'date'} kind
 * @param {number} width  bucket width (to - from of a regular bucket)
 * @returns {{from: number|Date, to: number|Date}}
 */
export function bucketEdges(b, kind, width) {
  if (kind === 'date') return { from: new Date(b.from * 1000), to: new Date(b.to * 1000) };
  const digits = Number.isInteger(b.from) && Number.isInteger(b.to) ? 0 : fractionDigits(width);
  const round = (x) => Number(x.toFixed(digits));
  return { from: round(b.from), to: round(b.to) };
}

/** Decimal places needed to show steps of `width` (0..6). */
export function fractionDigits(width) {
  if (!Number.isFinite(width) || width <= 0 || width >= 10) return 0;
  return Math.min(6, Math.max(0, Math.ceil(-Math.log10(width)) + 1));
}

/** Whether a histogram spans more than about two days (show dates) or less (show date + time). */
export const dateSpanNeedsTime = (buckets) => buckets.length > 0 && (buckets[buckets.length - 1].to - buckets[0].from) < 2 * 86400;

/** Random token for table.profile / sql.cancel (server accepts [A-Za-z0-9_-]{8,64}). */
export function newRunId() {
  const b = new Uint8Array(16);
  crypto.getRandomValues(b);
  return Array.from(b, (x) => x.toString(16).padStart(2, '0')).join('');
}
