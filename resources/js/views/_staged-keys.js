/**
 * Indexes and foreign keys staged for a table whose columns can still be renamed or removed. No DOM.
 * @module views/_staged-keys
 */

/** Staged key → ids of its columns (`refs`: referenced columns of a foreign key to the table itself). */
const bound = new WeakMap();

/** 'title(10)' (index prefix) → the column and what follows its name. */
function bindColumn(text, columns) {
  const column = columns.find((c) => c.name === text) || columns.find((c) => c.name === text.replace(/\(\d+\)$/, ''));
  return column ? { id: column.id, suffix: text.slice(column.name.length) } : null;
}

/**
 * Give staged keys the current names of their columns and take out those that lost a column. A key is bound to
 * its columns when it is first seen.
 * @param {object[]} keys  staged indexes or foreign keys (changed in place)
 * @param {{id: string, name: string}[]} columns  current columns of the table
 * @param {string} table  current name of the table
 * @returns {object[]} the keys taken out
 */
export function followColumns(keys, columns, table) {
  const names = new Map(columns.map((c) => [c.id, c.name]));
  const isLost = (list) => !!list?.some((c) => !c || !names.has(c.id));
  const current = (list) => list.map((c) => names.get(c.id) + c.suffix);
  const removed = [];
  for (const key of [...keys]) {
    if (!bound.has(key)) {
      const bind = (list) => list.map((text) => bindColumn(text, columns));
      bound.set(key, { columns: bind(key.columns), refs: key.ref_columns && key.ref_table === table ? bind(key.ref_columns) : null });
    }
    const { columns: own, refs } = bound.get(key);
    if (isLost(own) || isLost(refs)) {
      removed.push(key);
      keys.splice(keys.indexOf(key), 1);
      continue;
    }
    key.columns = current(own);
    if (refs) Object.assign(key, { ref_table: table, ref_columns: current(refs) });
  }
  return removed;
}

/** Bind the keys anew when next seen: the table has changed on the server. */
export const forgetColumns = (keys) => keys.forEach((key) => bound.delete(key));
