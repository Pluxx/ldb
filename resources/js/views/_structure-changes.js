/**
 * Staged changes of the table structure editor: an AlterSpec (table.alter) under construction.
 * New columns live in the inline column rows; everything else is staged here. No DOM.
 * @module views/_structure-changes
 */
import { t } from '../i18n/index.js';
import { colToDef, toDefinition } from './_column-definition.js';
import { followColumns, forgetColumns } from './_staged-keys.js';

const sameDef = (a, b, P) => JSON.stringify({ ...toDefinition(a, P), p: a._position || '' }) === JSON.stringify({ ...toDefinition(b, P), p: b._position || '' });

/**
 * @param {object} P  driver profile (meta.prof)
 * @param {() => object[]} newColumns  editable definitions of the columns to add
 */
export function createStructureChanges(P, newColumns) {
  /** The columns once applied; an id stays the same when a column is renamed. */
  const currentColumns = (columns) => [
    ...columns.filter((c) => !changes.drop.has(c.name)).map((c) => ({ id: `old:${c.name}`, name: changes.nameOf(c) })),
    ...newColumns().map((d) => ({ id: `new:${d._key}`, name: String(d.name || '').trim() })),
  ];
  /** `_position` holds the name before the change, the server expects the one after it. */
  const posToSpec = (v) => (v === 'first' ? { first: true } : v ? { after: changes.currentName(v.slice(6)) } : {});
  const changes = {
    /** @type {Map<string, object>} column name → editable definition (`_position` when moved) */
    modify: new Map(),
    drop: new Set(),
    addIndex: [],
    dropIndex: new Set(),
    addFk: [],
    dropFk: new Set(),
    options: {},

    /** Name of an existing column after the change. */
    nameOf: (col) => changes.currentName(col.name),
    currentName: (name) => changes.modify.get(name)?.name || name,
    /** Stage an edited definition; one equal to the original unstages the column. */
    setColumn(col, def) {
      if (sameDef(def, colToDef(col), P)) changes.modify.delete(col.name);
      else changes.modify.set(col.name, def);
    },
    moveColumn(col, position) {
      const def = changes.modify.get(col.name) || colToDef(col);
      def._position = position;
      changes.modify.set(col.name, def);
    },
    /** Column names once applied. */
    columnNames: (columns) => currentColumns(columns).map((c) => c.name).filter(Boolean),
    /**
     * After columns were renamed or dropped: staged keys take the new names, a position "after" a dropped column
     * becomes one after its predecessor.
     * @param {object[]} columns  columns of the TableInfo
     * @param {string} table
     * @returns {object[]} staged keys that lost a column and are gone
     */
    settle(columns, table) {
      for (const [own, def] of [...changes.modify, ...newColumns().map((d) => [null, d])]) {
        if (!def._position?.startsWith('after:')) continue;
        const chosen = columns.findIndex((c) => c.name === def._position.slice(6));
        if (chosen < 0 || !changes.drop.has(columns[chosen].name)) continue;
        const before = columns.slice(0, chosen).reverse().find((c) => c.name !== own && !changes.drop.has(c.name));
        def._position = before ? `after:${before.name}` : 'first';
      }
      const now = currentColumns(columns);
      return [...followColumns(changes.addIndex, now, table), ...followColumns(changes.addFk, now, table)];
    },
    hasPrimary: (indexes) => indexes.some((x) => x.primary && !changes.dropIndex.has(x.name)) || changes.addIndex.some((x) => x.primary),

    clear() {
      changes.modify.clear();
      changes.drop.clear();
      changes.addIndex = [];
      changes.dropIndex.clear();
      changes.addFk = [];
      changes.dropFk.clear();
      changes.options = {};
    },

    /**
     * Unstage what a failed apply left applied: its first statements, in the order in which MySQL
     * runs them (dropped foreign keys, everything else in one ALTER, new foreign keys).
     * @param {number} applied  number of statements
     * @returns {boolean} the new columns were added, too
     */
    unstage(applied) {
      const { drop_fk: dropFk, add_fk: addFk, ...rest } = changes.toSpec();
      const steps = [dropFk && 'dropFk', Object.keys(rest).length && 'rest', addFk && 'addFk'].filter(Boolean).slice(0, applied);
      if (steps.includes('dropFk')) changes.dropFk.clear();
      if (!steps.includes('rest')) return false;
      const pendingFk = changes.addFk;
      forgetColumns(pendingFk);
      changes.clear();
      changes.addFk = pendingFk;
      return true;
    },

    /** One [icon, text] per change, for the pending bar. */
    list() {
      const modified = [...changes.modify].filter(([column]) => !changes.drop.has(column));
      const label = (x) => x.name || x.columns.join(', ');
      return [
        ...newColumns().map((d) => ['plus', t('structure.change.addColumn', { name: d.name || '?' })]),
        ...modified.map(([column, def]) => ['pencil', def.name !== column ? t('structure.change.renameColumn', { name: column, to: def.name }) : t('structure.change.modifyColumn', { name: column })]),
        ...[...changes.drop].map((name) => ['trash', t('structure.change.dropColumn', { name })]),
        ...changes.addIndex.map((x) => ['plus', t('structure.change.addIndex', { name: label(x) })]),
        ...[...changes.dropIndex].map((name) => ['trash', t('structure.change.dropIndex', { name })]),
        ...changes.addFk.map((x) => ['plus', t('structure.change.addFk', { name: label(x) })]),
        ...[...changes.dropFk].map((name) => ['trash', t('structure.change.dropFk', { name })]),
        ...Object.keys(changes.options).map((k) => ['settings', t('structure.change.option', { name: t(`structure.opt.${k === 'auto_increment' ? 'autoIncrement' : k}`) })]),
      ];
    },
    count: () => changes.list().length,

    /** AlterSpec for table.alter. */
    toSpec() {
      const spec = {};
      const definition = (d) => ({ ...toDefinition(d, P), ...posToSpec(d._position) });
      const add = newColumns().map(definition);
      const modify = [...changes.modify].filter(([column]) => !changes.drop.has(column)).map(([column, def]) => ({ column, definition: definition(def) }));
      if (add.length) spec.add = add;
      if (modify.length) spec.modify = modify;
      if (changes.drop.size) spec.drop = [...changes.drop];
      if (changes.addIndex.length) spec.add_index = changes.addIndex;
      if (changes.dropIndex.size) spec.drop_index = [...changes.dropIndex];
      if (changes.addFk.length) spec.add_fk = changes.addFk;
      if (changes.dropFk.size) spec.drop_fk = [...changes.dropFk];
      if (Object.keys(changes.options).length) spec.options = { ...changes.options };
      return spec;
    },
  };
  return changes;
}
