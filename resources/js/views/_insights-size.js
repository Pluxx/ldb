/**
 * Size breakdown for the database insights (pure, runs under node:test): base tables sorted by
 * total size (data + index + free), the largest `top` individually, the rest folded into "others",
 * shares of the database total and a totals row. Views are ignored.
 * @module views/_insights-size
 */

const n = (v) => (Number.isFinite(Number(v)) && v !== null && v !== '' ? Number(v) : 0);

/**
 * @param {Array<{name: string, type?: string, rows?: number|null, data_size?: number|null, index_size?: number|null, free_size?: number|null}>} tables
 * @param {number} [top]
 * @returns {{items: Array<{name, rows, data, index, free, total, share}>, others: {count, rows, data, index, free, total, share}|null,
 *   totals: {count, rows, data, index, free, total}, max: number, hasFree: boolean, hasSizes: boolean}}
 */
export function breakdown(tables, top = 20) {
  const list = (tables || []).filter((x) => x && x.type !== 'view').map((x) => {
    const data = n(x.data_size);
    const index = n(x.index_size);
    const free = n(x.free_size);
    return { name: x.name, rows: x.rows === null || x.rows === undefined ? null : n(x.rows), data, index, free, total: data + index + free };
  });
  list.sort((a, b) => b.total - a.total || String(a.name).localeCompare(String(b.name)));
  const sum = (arr, k) => arr.reduce((s, x) => s + (x[k] || 0), 0);
  const totals = { count: list.length, rows: sum(list, 'rows'), data: sum(list, 'data'), index: sum(list, 'index'), free: sum(list, 'free'), total: sum(list, 'total') };
  const share = (v) => (totals.total > 0 ? (v / totals.total) * 100 : 0);
  // Fold the rest only when it saves at least two rows (a lone "others" row would hide one table).
  const cut = list.length > top + 1 ? top : list.length;
  const items = list.slice(0, cut).map((x) => ({ ...x, share: share(x.total) }));
  const restList = list.slice(cut);
  const others = restList.length ? {
    count: restList.length, rows: sum(restList, 'rows'), data: sum(restList, 'data'), index: sum(restList, 'index'),
    free: sum(restList, 'free'), total: sum(restList, 'total'), share: share(sum(restList, 'total')),
  } : null;
  const max = Math.max(0, ...items.map((x) => x.total), others ? others.total : 0);
  return {
    items, others, totals, max,
    hasFree: (tables || []).some((x) => x && x.type !== 'view' && x.free_size !== null && x.free_size !== undefined),
    hasSizes: (tables || []).some((x) => x && x.type !== 'view' && (x.data_size !== null && x.data_size !== undefined)),
  };
}

/** Bar segment widths in % of `max` (0 when max is 0). */
export function segments(x, max) {
  const pct = (v) => (max > 0 ? Math.max(0, (v / max) * 100) : 0);
  return { data: pct(x.data), index: pct(x.index), free: pct(x.free) };
}
