/**
 * Column definitions of the structure editor: driver profiles, what a type can have, and the way from a
 * TableInfo column to the editable definition and to the ColumnDefinition for the API. No DOM.
 * @module views/_column-definition
 */

const PROFILES = {
  mysql: { positions: true, engine: true, tableCollation: true, unsigned: true, onUpdate: true, prefix: true, indexKinds: ['index', 'unique', 'primary', 'fulltext', 'spatial'], id: { type: 'INT', unsigned: true }, blank: { type: 'VARCHAR', length: '255' } },
  pgsql: { indexKinds: ['index', 'unique', 'primary'], id: { type: 'integer' }, blank: { type: 'character varying', length: '255' } },
  sqlite: { positions: true, sqliteOptions: true, indexKinds: ['index', 'unique', 'primary'], id: { type: 'INTEGER' }, blank: { type: 'TEXT', length: '' } },
  sqlsrv: { indexKinds: ['index', 'unique', 'primary'], id: { type: 'int' }, blank: { type: 'nvarchar', length: '255' } },
};

/**
 * Feature profile of a driver, narrowed by the connection capabilities.
 * @param {string} driver  mysql | pgsql | sqlite | sqlsrv
 * @param {object} caps
 */
export function profile(driver, caps = {}) {
  const p = { ...(PROFILES[driver] || PROFILES.mysql), driver: PROFILES[driver] ? driver : 'mysql' };
  p.comments = caps.comments !== false;
  p.autoIncrement = caps.auto_increment !== false;
  p.unsigned = !!p.unsigned && caps.unsigned !== false;
  p.collations = caps.collations !== false;
  p.engine = !!p.engine && !!caps.engines;
  p.fks = caps.foreign_keys !== false;
  p.alterColumn = caps.alter_column !== false;
  p.dropColumn = caps.drop_column !== false;
  p.quote = p.driver === 'mysql' ? '`' : '"';
  return p;
}

/* ------------------------------------------------------------------ type traits */

const RX_LEN = /^(n?(var)?char|(var)?binary|character( varying)?|bit( varying)?|varbit|nvarchar|nchar)$/;
const RX_PREC = /^(decimal|numeric|dec|fixed)$/;
const RX_FLOAT = /^(float|double|real|double precision)$/;
const RX_VALUES = /^(enum|set)$/;
const RX_FSP = /^(datetime|timestamp|time)( with(out)? time zone)?$|^(datetime2|datetimeoffset)$/;
const RX_INT = /^((tiny|small|medium|big)?int(eger)?|int[248]|(small|big)?serial[248]?)$/;
const RX_TEXT = /char|text|^enum$|^set$|clob|citext|^string$|^sysname$/;

/**
 * Which column attributes are meaningful for a type on this driver.
 * @param {string} type
 * @param {object} prof  from profile()
 */
export function typeTraits(type, prof) {
  const ty = String(type || '').trim().toLowerCase().replace(/(\[\d*\])+$/, '');
  const isInt = RX_INT.test(ty);
  let length = null;
  if (RX_VALUES.test(ty) && prof.driver === 'mysql') length = 'values';
  else if (RX_PREC.test(ty)) length = 'precision';
  else if (RX_LEN.test(ty)) length = 'length';
  else if (RX_FSP.test(ty)) length = 'fsp';
  return {
    length,
    lengthRequired: prof.driver === 'mysql' && (/^var(char|binary)$/.test(ty) || length === 'values'),
    unsigned: prof.unsigned && (isInt || RX_PREC.test(ty) || RX_FLOAT.test(ty)),
    collation: prof.collations && RX_TEXT.test(ty) && !/binary|bytea|blob/.test(ty),
    autoIncrement: prof.autoIncrement && (isInt || (prof.driver === 'sqlsrv' && RX_PREC.test(ty))),
    serial: /serial/.test(ty),
    onUpdate: !!prof.onUpdate && /^(datetime|timestamp)$/.test(ty),
  };
}

/** Length to use after a type change: kept when the kind of length is unchanged, else reset. */
export function lengthAfterTypeChange(d, oldType, prof) {
  const before = typeTraits(oldType, prof).length;
  const tr = typeTraits(d.type, prof);
  if (before === tr.length && String(d.length ?? '') !== '') return d.length;
  return tr.lengthRequired && /^var/i.test(d.type) ? '255' : '';
}

/* ------------------------------------------------------------------ column definitions */

let keySeq = 0;
const nextKey = () => `c${++keySeq}`;

/** A fresh column definition for this driver. */
export function blankColumn(prof, patch = {}) {
  return {
    _key: nextKey(), name: '', type: prof.blank.type, length: prof.blank.length, unsigned: false, nullable: false,
    default_kind: 'none', default: '', auto_increment: false, comment: '', collation: '', on_update: '', extra: null, generated: null,
    ...patch,
  };
}

/** Starter primary key column (driver-appropriate auto-increment integer). */
export const idColumn = (prof) => blankColumn(prof, { name: 'id', ...prof.id, length: '', auto_increment: prof.autoIncrement, _pk: true });

/** Editable definition from a TableInfo Column. */
export function colToDef(col) {
  const m = /on update ([a-z_]+(?:\(\d*\))?)/i.exec(col.extra || '');
  return {
    _key: nextKey(),
    name: col.name, type: col.type || '', length: col.length ?? '', unsigned: !!col.unsigned, nullable: !!col.nullable,
    default_kind: col.default_kind || 'none', default: col.default ?? '', auto_increment: !!col.auto_increment,
    comment: col.comment ?? '', collation: col.collation ?? '', on_update: m ? m[1] : '',
    extra: col.extra || null, generated: col.generated || null, _was: { type: col.type || '', length: col.length ?? '' },
  };
}

/** Whether an existing column still has its type: attributes the form hides for that type are then kept. */
const isTypeKept = (d) => !!d._was && String(d.type || '').trim().toLowerCase() === d._was.type.toLowerCase();

/** Length as entered; one the form does not show, like the 1 of tinyint(1), stays with its type. */
function lengthOf(d, prof) {
  const length = typeTraits(d.type, prof).length ? d.length : isTypeKept(d) ? d._was.length : '';
  return String(length ?? '').trim();
}

/**
 * Clean ColumnDefinition for the API (drops UI-only keys and attributes the type/driver ignore).
 * @param {object} d  editable definition
 * @param {object} prof
 */
export function toDefinition(d, prof) {
  const tr = typeTraits(d.type, prof);
  const kept = isTypeKept(d);
  const out = {
    name: String(d.name || '').trim(),
    type: String(d.type || '').trim(),
    length: lengthOf(d, prof) || null,
    unsigned: (tr.unsigned || kept) && !!d.unsigned,
    nullable: !!d.nullable,
    default_kind: d.default_kind || 'none',
    default: null,
    auto_increment: tr.autoIncrement && !!d.auto_increment,
    comment: prof.comments && String(d.comment ?? '').trim() !== '' ? String(d.comment) : null,
    collation: (tr.collation || kept) && d.collation ? d.collation : null,
  };
  if (out.default_kind === 'value' || out.default_kind === 'expression') out.default = String(d.default ?? '');
  if (out.default_kind === 'null' && !out.nullable) out.default_kind = 'none';
  if (out.auto_increment) { out.default_kind = 'none'; out.default = null; }
  if (d.generated) { out.generated = d.generated; out.default_kind = 'none'; out.default = null; }
  if (prof.driver === 'mysql') {
    // keep generated STORED/VIRTUAL; ON UPDATE comes from the explicit field only
    const extra = String(d.extra || '').replace(/on update [a-z_]+(\(\d*\))?/ig, '').replace(/auto_increment/ig, '').trim();
    if (extra) out.extra = extra;
    if (tr.onUpdate && d.on_update) out.on_update = d.on_update;
  } else if (d.extra) {
    out.extra = d.extra;
  }
  return out;
}

/** Display string of a definition's type, e.g. "VARCHAR(255) UNSIGNED". */
export function typeLabel(d, prof) {
  const tr = typeTraits(d.type, prof);
  const len = lengthOf(d, prof);
  return `${d.type || '?'}${len ? `(${len})` : ''}${tr.unsigned && d.unsigned ? ' UNSIGNED' : ''}`;
}

/** Display string of a definition's default. */
export function defaultLabel(d) {
  if (d.auto_increment || d.generated) return '';
  if (d.default_kind === 'null') return 'NULL';
  if (d.default_kind === 'value') return `'${d.default ?? ''}'`;
  if (d.default_kind === 'expression') return String(d.default ?? '');
  return '';
}
