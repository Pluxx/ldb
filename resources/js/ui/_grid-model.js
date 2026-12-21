/**
 * Data side of the grid (no DOM): columns, rows, sorting, and the mapping between what is displayed
 * and the data ("display" rows / columns are positions on screen, "data" ones index `rows` / `columns`).
 * @module ui/_grid-model
 */
import { isMobile } from './dom.js';

const NUMERIC_TYPE = /^(tiny|small|medium|big)?int|^integer|^dec|^numeric|^float|^double|^real|^money|^smallmoney|^serial|^bigserial|^number|^bit\b|^year/i;
const CHECK_W = 40;

const sameNames = (a, b) => a.length === b.length && a.every((c, i) => c.name === b[i]?.name);

export class GridModel {
  /**
   * @param {object} o
   * @param {boolean} o.selectable  a checkbox column precedes the data columns
   * @param {boolean} o.localSort   sort the rows here (else they arrive sorted)
   * @param {{column: string, dir: 'ASC'|'DESC'}[]} [o.sort]
   */
  constructor({ selectable, localSort, sort }) {
    this.columns = [];
    this.rows = [];
    this.order = [];     // display row → data row
    this.display = [];   // display col → data col
    this.visible = null; // optional Set of column names to show (others hidden)
    this.widths = [];    // per data col
    this.numeric = [];   // per data col
    this.sort = sort ? [...sort] : [];
    this.localSort = localSort;
    this.leadCols = selectable ? 1 : 0;
    this.leadWidth = selectable ? CHECK_W : 0;
  }

  /**
   * Take over new data (see DataGrid.setData).
   * @returns {{newColumns: boolean, relayout: boolean}}  other columns than before / the displayed columns changed
   */
  update(d) {
    const newColumns = !!d.columns && !sameNames(d.columns, this.columns);
    let relayout = newColumns;
    if (d.columns) this.columns = d.columns;
    if (newColumns) this.widths = [];
    if (d.visible !== undefined) {
      const next = d.visible ? new Set(d.visible) : null;
      if (String(next && [...next]) !== String(this.visible && [...this.visible])) { this.visible = next; relayout = true; }
    }
    if (relayout) this.arrangeColumns();
    if (d.sort) this.sort = [...d.sort];
    this.rows = d.rows || [];
    this.numeric = this.columns.map((c, i) => (c.type ? NUMERIC_TYPE.test(c.type) : this.rows.slice(0, 20).some((r) => typeof r[i] === 'number')));
    if (!this.widths.length) this.widths = this.columns.map((c, i) => this.estimateWidth(c, i));
    this.sortRows();
    return { newColumns, relayout };
  }

  /** Displayed columns: the first primary-key column leads, hidden ones are left out. */
  arrangeColumns() {
    const pk = this.columns.findIndex((c) => c.primary);
    this.display = this.columns.map((_, i) => i);
    if (pk > 0) { this.display.splice(pk, 1); this.display.unshift(pk); }
    if (this.visible) this.display = this.display.filter((i) => this.visible.has(this.columns[i].name));
  }

  sortRows() {
    const { rows, columns } = this;
    this.order = rows.map((_, i) => i);
    if (this.localSort && this.sort.length) {
      const keys = this.sort.map((s) => ({ i: columns.findIndex((c) => c.name === s.column), dir: s.dir === 'DESC' ? -1 : 1 })).filter((k) => k.i >= 0);
      const coll = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });
      this.order.sort((a, b) => {
        for (const k of keys) {
          const va = rows[a][k.i];
          const vb = rows[b][k.i];
          if (va === vb) continue;
          if (va === null) return -1 * k.dir;
          if (vb === null) return 1 * k.dir;
          const r = typeof va === 'number' && typeof vb === 'number' ? va - vb : coll.compare(String(va), String(vb));
          if (r) return r * k.dir;
        }
        return a - b;
      });
    }
  }

  /** Next sort state of a column (ascending → descending → off); `multi` keeps the other sort columns. */
  cycleSort(name, multi) {
    const idx = this.sort.findIndex((s) => s.column === name);
    let next;
    if (idx < 0) next = { column: name, dir: 'ASC' };
    else if (this.sort[idx].dir === 'ASC') next = { column: name, dir: 'DESC' };
    else next = null;
    if (multi) {
      this.sort = this.sort.filter((s) => s.column !== name);
      if (next) { if (idx >= 0) this.sort.splice(idx, 0, next); else this.sort.push(next); }
    } else {
      this.sort = next ? [next] : [];
    }
  }

  estimateWidth(c, i) {
    // header = name + (from sm) the type in a smaller font, side by side
    let chars = c.name.length + (c.primary || c.fk ? 3 : 0) + 2;
    if (c.type && !isMobile()) chars += Math.ceil(Math.min(c.type.length, 16) * 0.8) + 1;
    for (let r = 0; r < Math.min(this.rows.length, 40); r++) {
      const v = this.rows[r][i];
      const len = v === null ? 4 : typeof v === 'object' ? 10 : String(v).length;
      if (len > chars) chars = len;
    }
    return Math.max(72, Math.min(340, Math.round(chars * 7.4 + 28)));
  }

  totalWidth() {
    return this.display.reduce((s, ci) => s + this.widths[ci], this.leadWidth);
  }
}
