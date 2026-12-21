/**
 * Row selection of the grid (no DOM): the selected data rows and the anchor of Shift ranges.
 * @module ui/_grid-selection
 */
export class RowSelection {
  /** @param {import('./_grid-model.js').GridModel} model */
  constructor(model) {
    this.model = model;
    this.selected = new Set(); // data rows
    this.anchor = null;        // display row a Shift range starts from
  }

  get size() { return this.selected.size; }

  has(di) { return this.selected.has(di); }

  /** Selected data rows, ascending. */
  list() { return [...this.selected].sort((a, b) => a - b); }

  clear() { this.selected.clear(); }

  selectAll() { this.model.rows.forEach((_, i) => this.selected.add(i)); }

  /** Select exactly these data rows (unknown indexes are ignored). */
  set(indexes) {
    this.selected.clear();
    (indexes || []).forEach((i) => { if (i >= 0 && i < this.model.rows.length) this.selected.add(i); });
  }

  /** Forget rows that no longer exist. */
  trim() { this.selected.forEach((i) => { if (i >= this.model.rows.length) this.selected.delete(i); }); }

  /** Add the display rows between two positions (inclusive, either direction). */
  addRange(fromR, toR) {
    const [a, b] = fromR < toR ? [fromR, toR] : [toR, fromR];
    for (let r = a; r <= b; r++) this.selected.add(this.model.order[r]);
  }

  /** Toggle a display row, or (Shift) add everything from the anchor to it. */
  toggle(r, shift) {
    const di = this.model.order[r];
    if (shift && this.anchor !== null) this.addRange(this.anchor, r);
    else if (this.selected.has(di)) this.selected.delete(di);
    else this.selected.add(di);
    if (!shift || this.anchor === null) this.anchor = r;
  }

  /** Data rows an action on a display row applies to: the selection when the row is part of it, else the row. */
  targets(r) {
    const di = this.model.order[r];
    return this.selected.has(di) ? this.list() : [di];
  }
}
