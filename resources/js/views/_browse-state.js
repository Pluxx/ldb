/**
 * State of the table browse tab: what is asked for (page, order, filters, search), the page the
 * server answered with, the selection and the pending changes, plus what can be derived from it.
 * No DOM; the view owns when it changes and when it is loaded.
 * @module views/_browse-state
 */
import { storage } from '../store.js';
import { createPendingRows } from './_pending-rows.js';

export const PAGE_SIZES = [25, 50, 100, 250, 500, 1000];
const PER_PAGE_KEY = 'grid.perPage';

/** Non-empty JSON array from a route parameter, else null. */
export function jsonList(param) {
  try {
    const x = param ? JSON.parse(param) : null;
    return Array.isArray(x) && x.length ? x : null;
  } catch { return null; }
}

function initialPage(param) {
  const page = Math.floor(Number(param));
  return page >= 1 && page < 1e9 ? page : 1;
}

function initialPerPage(param) {
  return [Number(param), Number(storage.get(PER_PAGE_KEY))].find((n) => PAGE_SIZES.includes(n)) || 50;
}

/** Remember the page size for the next visit. */
export const savePerPage = (n) => storage.set(PER_PAGE_KEY, n);

/**
 * @param {Record<string, string>} params  route params (where, order, search, page, per_page)
 * @param {{readOnly: boolean}} o  read-only connection: rows can't be changed
 */
export function createBrowseState(params, { readOnly }) {
  const state = {
    page: initialPage(params.page),
    perPage: initialPerPage(params.per_page),
    order: jsonList(params.order) || [],
    filters: jsonList(params.where) || [],
    search: params.search || '',
    /** Last table.browse answer. */
    result: null,
    /** Selected row indexes ("di", see _pending-rows.js). */
    selection: [],
    pending: createPendingRows({ columns: [], primaryKey: [] }),

    /** Rows of the grid: the loaded page followed by staged new rows. */
    rows: () => state.pending.rows(),
    columnNames: () => (state.result?.columns || []).map((c) => c.name),
    /** Rows per page as the server cut them (max_rows_browse may be lower than the chosen size). */
    pageSize: () => state.result?.per_page || state.perPage,
    /** Rows counted by "Last page"; replaces the server's estimate until rows may have changed. */
    counted: null,
    /** The total is the server's estimate: the real number of rows is a bit lower or higher. */
    isEstimate: () => !!state.result?.total_estimated && state.counted === null,
    hasNext() {
      const pages = state.totalPages();
      if (!pages || state.isEstimate()) return (state.result?.rows?.length || 0) === state.pageSize();
      return state.page < pages;
    },
    /** 0 = unknown (no total). */
    totalPages: () => (state.result?.total === null || state.result?.total === undefined ? 0 : Math.max(1, Math.ceil(state.result.total / state.pageSize()))),
    /** Existing rows can be updated / deleted. */
    canWrite: () => !readOnly && !!state.result?.editable && !!state.result?.primary_key?.length,

    /** These rows can be edited / deleted: staged new ones need no key. */
    canChange: (rows) => rows.length > 0 && (state.canWrite() || rows.every((di) => state.pending.isNew(di))),

    /** Primary key of a row as {column: value}. */
    keyOf: (row) => Object.fromEntries(state.result.primary_key.map((k) => [k, row[state.result.columns.findIndex((c) => c.name === k)]])),
    /** The same as a comparable string, to find a row again after a reload. */
    rowId: (row) => JSON.stringify(Object.entries(state.keyOf(row)).map(([k, v]) => [k, v === null ? null : String(v)])),
    rowObject: (row) => Object.fromEntries(state.result.columns.map((c, i) => [c.name, row[i]])),
    /** rowId()s of the selected rows that exist on the server and are not about to be deleted; undefined without a primary key. */
    selectedIds: () => (state.result?.primary_key?.length ? state.selection
      .filter((di) => !state.pending.isNew(di) && state.pending.rowState(di) !== 'deleted')
      .map((di) => state.rowId(state.rows()[di])) : undefined),
  };
  return state;
}
