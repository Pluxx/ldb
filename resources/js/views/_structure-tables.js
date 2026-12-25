/**
 * Tables of the structure view: columns, indexes, foreign keys and triggers. Each function draws
 * the rows for the loaded TableInfo plus the staged changes (_structure-changes.js); the buttons
 * in the rows stage a change and call `redraw`.
 * @module views/_structure-tables
 */
import { h, cls } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { bindMenu } from '../ui/menu.js';
import { copyWithToast } from '../ui/toast.js';
import { t } from '../i18n/index.js';
import { href } from '../router.js';
import { colToDef, typeLabel, defaultLabel } from './_table-editor.js';

/** Table with an actions column at the end. @param {[string, string?][]} head  [label, class] */
function grid(head, rows, emptyText) {
  return h('div', { class: 'overflow-x-auto' }, h('table', { class: 'table-grid' },
    h('thead', {}, h('tr', {}, head.map(([label, className]) => h('th', { class: className }, label)),
      h('th', {}, h('span', { class: 'sr-only' }, t('common.actions'))))),
    h('tbody', {}, rows.length ? rows
      : h('tr', {}, h('td', { colspan: String(head.length + 1), class: 'py-6 text-center text-[13px] text-muted' }, emptyText)))));
}

const stateBadge = (kind) => h('span', { class: cls('badge', kind === 'drop' ? 'badge-danger' : kind === 'new' ? 'badge-success' : 'badge-warning') }, kind === 'new' ? icon('plus') : null, t(`structure.state.${kind}`));

function undoButton(name, onClick) {
  const label = t('structure.undoFor', { name });
  return h('button', { type: 'button', class: 'btn btn-ghost btn-sm', 'aria-label': `${t('structure.undo')}: ${label}`, title: label, onClick }, icon('history'), h('span', { class: 'max-sm:hidden' }, t('structure.undo')));
}

/** Name cell of an index / foreign key: marked when dropped or new. */
function nameCell(name, state) {
  return h('td', {}, h('span', { class: cls('font-mono text-[13px] font-medium', state === 'drop' && 'line-through'), dir: 'auto' }, name),
    state ? h('span', { class: 'ms-2' }, stateBadge(state)) : null);
}

/** Drop / undo button of an existing index or foreign key. */
function dropCell(name, dropped, labels, redraw) {
  return h('td', { class: 'w-px whitespace-nowrap text-end' }, dropped.has(name)
    ? undoButton(name, () => { dropped.delete(name); redraw(); })
    : h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon', title: labels.title, 'aria-label': labels.label, onClick: () => { dropped.add(name); redraw(); } }, icon('trash')));
}

/** Remove button of a staged new index or foreign key. */
function unstageCell(list, i, redraw) {
  const { name, columns } = list[i];
  return h('td', { class: 'w-px text-end' }, h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon', 'aria-label': t('structure.col.removeNamed', { name: name || columns.join(', ') }), onClick: () => { list.splice(i, 1); redraw(); } }, icon('x')));
}

/** Structure of the other table of a foreign key; on MySQL its schema is a database. */
function otherTableHref({ conn, db, schema }, driver, otherSchema, table) {
  return driver === 'mysql' ? href.table(conn, otherSchema || db, undefined, table, 'structure')
    : href.table(conn, db, otherSchema || schema, table, 'structure');
}

const monoCell = (...content) => h('td', { class: 'font-mono text-[12.5px]', dir: 'ltr' }, ...content);

/** AUTO_INCREMENT / GENERATED / ON UPDATE … as shown in the "Extra" column. */
function extraText(col, d, P) {
  const mysql = P.driver === 'mysql';
  return [
    d.auto_increment && !(!mysql && /identity|serial|autoincrement/i.test(col.extra || '')) ? 'AUTO_INCREMENT' : null,
    d.generated ? `GENERATED (${d.generated})` : null,
    d.on_update ? `ON UPDATE ${d.on_update}` : null,
    col.extra && !/auto_?increment|on update|generated|identity|serial/i.test(col.extra) ? col.extra : null,
    !mysql && col.extra && /identity|serial|autoincrement/i.test(col.extra) ? col.extra.replace(/^serial: .*/, 'serial') : null,
  ].filter(Boolean).join(' ');
}

function defaultValue(d) {
  if (d.default_kind === 'null') return d.nullable && !d.auto_increment ? h('span', { class: 'badge badge-null' }, 'NULL') : h('span', { class: 'text-subtle' }, '—');
  const label = defaultLabel(d);
  return label ? h('span', { class: 'font-mono text-xs', dir: 'auto', title: label }, label) : h('span', { class: 'text-subtle' }, '—');
}

/**
 * @param {object} o
 * @param {object} o.ctx  view context (route address)
 * @param {object} o.info  TableInfo
 * @param {object} o.P  driver profile
 * @param {object} o.changes  createStructureChanges()
 * @param {boolean} o.editable
 * @param {(col: object) => void} o.onEdit
 * @param {() => void} o.redraw
 */
export function columnsTable({ ctx, info, P, changes, editable, onEdit, redraw }) {
  function badges(col, d, state) {
    const fk = info.foreign_keys.find((f) => f.columns.includes(col.name));
    const indexes = info.indexes.filter((ix) => !ix.primary && ix.columns.some((c) => c === col.name || c.startsWith(`${col.name}(`)));
    return [
      col.primary ? h('span', { class: 'badge badge-accent', title: t('structure.badge.pkTitle') }, icon('key'), 'PK') : null,
      fk ? h('a', { class: 'badge', href: otherTableHref(ctx, P.driver, fk.ref_schema, fk.ref_table), title: t('structure.badge.fkTitle', { table: fk.ref_table, column: fk.ref_columns[fk.columns.indexOf(col.name)] || '' }) }, icon('link'), 'FK') : null,
      indexes.length ? h('span', { class: 'badge', title: indexes.map((x) => x.name).join(', ') }, indexes.some((x) => x.unique) ? 'UQ' : 'IDX') : null,
      state ? stateBadge(state) : null,
      d._position ? h('span', { class: 'badge', dir: 'auto' }, d._position === 'first' ? t('structure.pos.first') : t('structure.pos.after', { name: changes.currentName(d._position.slice(6)) })) : null,
    ];
  }

  function actions(col) {
    if (!editable) return [];
    if (changes.drop.has(col.name)) return [undoButton(col.name, () => { changes.drop.delete(col.name); redraw(); })];
    const more = h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon', 'aria-label': t('common.moreActionsFor', { name: col.name }) }, icon('ellipsis'));
    bindMenu(more, () => menuItems(col), { align: 'end' });
    return [
      P.alterColumn ? h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon', title: t('structure.col.edit'), 'aria-label': t('structure.col.editNamed', { name: col.name }), onClick: () => onEdit(col) }, icon('pencil')) : null,
      more,
    ];
  }

  function menuItems(col) {
    const items = [];
    const moveTo = (position) => { changes.moveColumn(col, position); redraw(); };
    if (P.positions && P.alterColumn) {
      const names = info.columns.map((c) => c.name).filter((name) => !changes.drop.has(name));
      const i = names.indexOf(col.name);
      items.push(
        { label: t('structure.moveUp', { name: col.name }), icon: 'arrow-up', disabled: i === 0, onSelect: () => moveTo(i <= 1 ? 'first' : `after:${names[i - 2]}`) },
        { label: t('structure.moveDown', { name: col.name }), icon: 'arrow-down', disabled: i === names.length - 1, onSelect: () => moveTo(`after:${names[i + 1]}`) },
        { label: t('structure.moveFirst'), icon: 'chevrons-left', disabled: i === 0, onSelect: () => moveTo('first') },
        { separator: true },
      );
    }
    if (changes.modify.has(col.name)) items.push({ label: t('structure.revert'), icon: 'history', onSelect: () => { changes.modify.delete(col.name); redraw(); } });
    items.push({ label: t('common.copyName'), icon: 'copy', onSelect: () => copyWithToast(col.name) });
    if (P.dropColumn) {
      items.push({ separator: true }, {
        label: t('structure.col.drop'), icon: 'trash', danger: true,
        disabled: info.columns.length - changes.drop.size <= 1,
        onSelect: () => { changes.drop.add(col.name); redraw(); },
      });
    }
    return items;
  }

  function row(col, i) {
    const modified = changes.modify.get(col.name);
    const dropped = changes.drop.has(col.name);
    const d = modified || colToDef(col);
    const extra = extraText(col, d, P);
    return h('tr', { class: cls(dropped && 'text-muted line-through', modified && !dropped && 'bg-warning/5'), 'data-col': col.name },
      h('td', { class: 'w-10 text-xs tabular-nums text-muted max-sm:hidden' }, String(i + 1)),
      h('td', { class: 'max-w-[18rem]' },
        h('div', { class: 'flex flex-wrap items-center gap-1.5' },
          h('span', { class: cls('truncate font-mono text-[13px] font-medium', dropped && 'line-through'), dir: 'auto' }, d.name !== col.name ? `${col.name} → ${d.name}` : col.name),
          badges(col, d, dropped ? 'drop' : modified ? 'modified' : null))),
      h('td', {}, h('span', { class: cls('font-mono text-[12.5px]', dropped && 'line-through'), dir: 'ltr' }, typeLabel(d, P)),
        d.collation && P.driver === 'mysql' ? h('div', { class: 'hidden font-mono text-xs text-muted lg:block' }, d.collation) : null),
      h('td', { class: 'text-[12.5px]' }, d.nullable ? t('structure.yes') : h('span', { class: 'text-muted' }, t('structure.no'))),
      h('td', { class: 'max-w-[12rem] truncate max-md:hidden' }, defaultValue(d)),
      h('td', { class: 'max-w-[14rem] truncate font-mono text-xs text-muted max-md:hidden', title: extra, dir: 'ltr' }, extra),
      h('td', { class: 'max-w-[16rem] truncate text-[12.5px] text-muted max-lg:hidden', dir: 'auto', title: d.comment || '' }, d.comment || ''),
      h('td', { class: 'w-px whitespace-nowrap text-end' }, actions(col)));
  }

  return grid([
    ['#', 'max-sm:hidden'],
    [t('structure.col.name')],
    [t('structure.col.type')],
    [t('structure.col.null')],
    [t('structure.col.default'), 'max-md:hidden'],
    [t('structure.col.extra'), 'max-md:hidden'],
    [t('structure.col.comment'), 'max-lg:hidden'],
  ], info.columns.map(row), t('structure.noColumns'));
}

/** @param {{info: object, changes: object, editable: boolean, redraw: () => void}} o  as in columnsTable() */
export function indexesTable({ info, changes, editable, redraw }) {
  const special = (ix) => /fulltext|spatial/i.test(ix.type || '');
  const kindOf = (ix) => (ix.primary ? 'PRIMARY' : special(ix) ? String(ix.type).toUpperCase() : ix.unique ? 'UNIQUE' : 'INDEX');
  const existing = info.indexes.map((ix) => {
    const dropped = changes.dropIndex.has(ix.name);
    return h('tr', { class: cls(dropped && 'text-muted line-through') },
      nameCell(ix.name, dropped ? 'drop' : null),
      h('td', {}, h('span', { class: cls('badge', ix.primary && 'badge-accent') }, kindOf(ix)), ix.type && !special(ix) ? h('span', { class: 'ms-1.5 text-xs text-muted max-sm:hidden' }, ix.type) : null),
      monoCell(ix.columns.map((c, i) => (ix.desc?.[i] ? `${c} DESC` : c)).join(', '), ix.invisible ? ' INVISIBLE' : '', ix.deferrable ? ` ${ix.deferrable}` : ''),
      editable ? dropCell(ix.name, changes.dropIndex, { title: t('structure.idx.drop'), label: t('structure.idx.dropNamed', { name: ix.name }) }, redraw) : h('td', { class: 'w-px whitespace-nowrap text-end' }));
  });
  const added = changes.addIndex.map((ix, i) => h('tr', { class: 'bg-success/5' },
    nameCell(ix.name || t('structure.idx.autoName'), 'new'),
    h('td', {}, h('span', { class: 'badge' }, ix.primary ? 'PRIMARY' : ix.type || (ix.unique ? 'UNIQUE' : 'INDEX'))),
    monoCell(ix.columns.join(', ')),
    unstageCell(changes.addIndex, i, redraw)));
  return grid([[t('structure.idx.name')], [t('structure.idx.kind')], [t('structure.idx.columns')]], [...existing, ...added], t('structure.idx.none'));
}

/** @param {{ctx: object, info: object, P: object, changes: object, editable: boolean, redraw: () => void}} o  as in columnsTable() */
export function foreignKeysTable({ ctx, info, P, changes, editable, redraw }) {
  const { db, schema } = ctx;
  const target = (fk) => `${fk.ref_schema && fk.ref_schema !== (schema || db) ? `${fk.ref_schema}.` : ''}${fk.ref_table}`;
  const actionsCell = (fk) => h('td', { class: 'text-xs text-muted max-md:hidden' },
    [fk.on_delete ? `ON DELETE ${fk.on_delete}` : null, fk.on_update ? `ON UPDATE ${fk.on_update}` : null, fk.deferrable].filter(Boolean).join(' · '));
  const existing = info.foreign_keys.map((fk) => {
    const dropped = changes.dropFk.has(fk.name);
    return h('tr', { class: cls(dropped && 'text-muted line-through') },
      nameCell(fk.name, dropped ? 'drop' : null),
      monoCell(fk.columns.join(', ')),
      monoCell(h('a', { class: 'link', href: otherTableHref(ctx, P.driver, fk.ref_schema, fk.ref_table) }, target(fk)), ` (${fk.ref_columns.join(', ')})`),
      actionsCell(fk),
      editable ? dropCell(fk.name, changes.dropFk, { title: t('structure.fk.drop'), label: t('structure.fk.dropNamed', { name: fk.name }) }, redraw) : h('td', { class: 'w-px whitespace-nowrap text-end' }));
  });
  const added = changes.addFk.map((fk, i) => h('tr', { class: 'bg-success/5' },
    nameCell(fk.name || t('structure.idx.autoName'), 'new'),
    monoCell(fk.columns.join(', ')),
    monoCell(`${fk.ref_table} (${fk.ref_columns.join(', ')})`),
    actionsCell(fk),
    unstageCell(changes.addFk, i, redraw)));
  return grid([[t('structure.fk.name')], [t('structure.fk.columns')], [t('structure.fk.references')], [t('structure.fk.actions'), 'max-md:hidden']], [...existing, ...added], t('structure.fk.none'));
}

/** @param {{ctx: object, triggers: object[], onShowDdl: (trigger: object) => void}} o */
export function triggersTable({ ctx, triggers, onShowDdl }) {
  const { conn, db, schema, table, readOnly } = ctx;
  const rows = triggers.map((tr) => h('tr', {},
    h('td', {}, h('span', { class: 'font-mono text-[13px] font-medium', dir: 'auto' }, tr.name)),
    h('td', {}, h('span', { class: 'badge' }, `${tr.timing || ''} ${tr.event || ''}`.trim())),
    h('td', { class: 'max-w-[28rem] truncate font-mono text-xs text-muted max-md:hidden', dir: 'ltr', title: tr.statement || '' }, String(tr.statement || '').replace(/\s+/g, ' ')),
    h('td', { class: 'w-px whitespace-nowrap text-end' },
      h('a', { class: 'btn btn-ghost btn-sm', href: href.dbObject(conn, db, schema, 'trigger', tr.name, { table }), 'aria-label': t('routines.editNamed', { name: tr.name }) }, icon(readOnly ? 'eye' : 'pencil'), h('span', { class: 'max-sm:hidden' }, readOnly ? t('routines.view') : t('routines.edit'))),
      h('button', { type: 'button', class: 'btn btn-ghost btn-sm', 'aria-label': `${t('structure.trg.ddl')}: ${t('structure.trg.ddlFor', { name: tr.name })}`, onClick: () => onShowDdl(tr) }, icon('file-code'), h('span', { class: 'max-sm:hidden' }, t('structure.trg.ddl'))))));
  return grid([[t('structure.trg.name')], [t('structure.trg.when')], [t('structure.trg.statement'), 'max-md:hidden']], rows, t('structure.trg.none'));
}

/** Foreign keys of other tables that point here. */
export function referencesList(ctx, driver, references) {
  return h('ul', { class: 'divide-y divide-border' }, references.map((r) => h('li', { class: 'flex flex-wrap items-center gap-x-2 gap-y-0.5 px-4 py-2 text-[13px]' },
    icon('link', 'text-muted'),
    h('a', { class: 'link inline-flex min-h-[24px] items-center font-mono font-medium', dir: 'auto', href: otherTableHref(ctx, driver, r.schema, r.table) }, r.table),
    h('span', { class: 'font-mono text-xs text-muted', dir: 'ltr' }, `(${r.columns.join(', ')}) → (${r.ref_columns.join(', ')})`),
    h('span', { class: 'text-xs text-muted' }, r.name))));
}
