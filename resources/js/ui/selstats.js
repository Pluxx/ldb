/**
 * Selection statistics for the data grid's status bar (pure, no DOM): count, non-null count and,
 * for numeric columns, sum / average / min / max; for date and time columns min / max.
 *
 * Only values that are loaded in the grid are used (the caller labels the bar accordingly).
 * Decimal strings (DECIMAL, BIGINT beyond 2^53 …) are summed exactly with BigInt, so money
 * columns do not show 0.30000000000000004; values in exponent notation switch to floats.
 * @module ui/selstats
 */

// declared types plus the driver result-set types (pdo_mysql native_type: long, longlong, tiny,
// short, newdecimal …; pgsql oid_name: int4, float8, numeric …)
export const NUMERIC_TYPE = /^(tiny|small|medium|big)?int(?!erval)|^integer|^dec|^numeric|^newdecimal|^float|^double|^real|^money|^smallmoney|^serial|^bigserial|^number|^year|^(?:tiny|short|long|longlong)$/i;
const DATE_TYPE = /date|time|^year$/i;
const DECIMAL = /^([-+]?)(\d+)(?:\.(\d+))?$/;
const ISO_DATE = /^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/;
const TIME = /^-?\d{1,3}:\d{2}(?::\d{2}(?:\.\d+)?)?$/;
const MAX_SCALE = 30;

/**
 * Kind of a column for the statistics.
 * @param {string|undefined|null} type  column type (may be missing for SQL results)
 * @param {any[]} values  sample of values (used when the type is unknown)
 * @returns {'number'|'date'|'text'}
 */
export function columnKind(type, values = []) {
  const ty = String(type || '').trim();
  if (ty) {
    if (/^bit\b|^bool/i.test(ty)) return 'text';
    if (NUMERIC_TYPE.test(ty)) return 'number';
    if (DATE_TYPE.test(ty)) return 'date';
    return 'text';
  }
  const present = values.filter((v) => v !== null && v !== undefined);
  if (!present.length) return 'text';
  if (present.every((v) => typeof v === 'number')) return 'number';
  if (present.every((v) => typeof v === 'string' && (ISO_DATE.test(v) || TIME.test(v)))) return 'date';
  return 'text';
}

/** Parse a plain decimal into {int: BigInt, scale}; null for anything else. */
function parseDecimal(v) {
  const s = typeof v === 'number' ? (Number.isFinite(v) ? String(v) : '') : typeof v === 'string' ? v.trim() : '';
  const m = DECIMAL.exec(s);
  if (!m) return null;
  const frac = m[3] || '';
  if (frac.length > MAX_SCALE) return null;
  return { int: BigInt(`${m[1] === '-' ? '-' : ''}${m[2]}${frac}`), scale: frac.length };
}

const rescale = (d, scale) => d.int * 10n ** BigInt(scale - d.scale);

/** BigInt scaled by 10^scale → decimal string without trailing fraction zeros. */
function toDecimalString(int, scale) {
  const neg = int < 0n;
  let digits = (neg ? -int : int).toString();
  if (scale > 0) {
    digits = digits.padStart(scale + 1, '0');
    const frac = digits.slice(-scale).replace(/0+$/, '');
    digits = digits.slice(0, -scale) + (frac ? `.${frac}` : '');
  }
  return (neg && digits !== '0' ? '-' : '') + digits;
}

/** Numeric value of a cell, or null when it is not a number (e.g. 'NaN' text). */
function toNumber(v) {
  if (typeof v === 'number') return Number.isFinite(v) ? v : null;
  if (typeof v !== 'string' || !v.trim()) return null;
  const n = Number(v);
  return Number.isFinite(n) ? n : null;
}

/**
 * Statistics of one column over the selected rows.
 * @param {any[]} values  the column's values of the selected rows
 * @param {'number'|'date'|'text'} kind
 * @returns {{kind: string, count: number, nonNull: number, numeric?: number,
 *   sum?: string|number, avg?: number, min?: any, max?: any}}
 *   numbers: `sum` is an exact decimal string when every value is a plain decimal, else a number;
 *   `min` / `max` are the original cell values
 */
export function selectionStats(values, kind) {
  const out = { kind, count: values.length, nonNull: 0 };
  const present = [];
  for (const v of values) {
    if (v === null || v === undefined) continue;
    out.nonNull++;
    present.push(v);
  }
  if (kind === 'number') {
    const nums = [];
    for (const v of present) {
      const n = toNumber(v);
      if (n !== null) nums.push({ v, n, d: parseDecimal(v) });
    }
    out.numeric = nums.length;
    if (!nums.length) return out;
    let min = nums[0];
    let max = nums[0];
    const exact = nums.every((x) => x.d);
    const scale = exact ? Math.max(...nums.map((x) => x.d.scale)) : 0;
    let big = 0n;
    let float = 0;
    for (const x of nums) {
      if (exact) {
        const s = rescale(x.d, scale);
        big += s;
        if (s < rescale(min.d, scale)) min = x;
        if (s > rescale(max.d, scale)) max = x;
      } else {
        float += x.n;
        if (x.n < min.n) min = x;
        if (x.n > max.n) max = x;
      }
    }
    out.sum = exact ? toDecimalString(big, scale) : float;
    out.avg = Number(out.sum) / nums.length;
    out.min = min.v;
    out.max = max.v;
    return out;
  }
  if (kind === 'date') {
    const strs = present.map((v) => String(v));
    if (!strs.length) return out;
    // ISO / SQL date-time text sorts chronologically as text (same column = same format)
    out.min = strs.reduce((a, b) => (b < a ? b : a));
    out.max = strs.reduce((a, b) => (b > a ? b : a));
  }
  return out;
}

/**
 * Format a number or exact decimal string for a locale (exact for strings where Intl supports it).
 * @param {number|string} v
 * @param {string} locale
 * @param {number} [maxFraction=6]
 */
export function formatNumber(v, locale, maxFraction = 6) {
  const nf = new Intl.NumberFormat(locale, { maximumFractionDigits: maxFraction });
  if (typeof v === 'string') {
    const d = parseDecimal(v);
    // Intl.NumberFormat v3 formats decimal strings exactly; older engines go through Number.
    return d ? nf.format(/** @type {any} */ (v)) : v;
  }
  return nf.format(v);
}
