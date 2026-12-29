/**
 * What the row form shows for a column and what it writes back. Pure data, no DOM.
 * @module ui/_row-values
 */

const INT = /^(tiny|small|medium|big)?int|^integer|^serial|^bigserial|^year/i;
const DEC = /^dec|^numeric|^float|^double|^real|^money/i;
const TEXT = /text|clob|^json|^xml|blob|^long/i;

const TIME = '([01]\\d|2[0-3]):[0-5]\\d(:[0-5]\\d(\\.\\d+)?)?';
const DATE = '(?!0000)\\d{4}-(?!00)\\d\\d-(?!00)\\d\\d';
/** Values the browser's pickers can show; others (an offset, 25:00:00, infinity, 0000-00-00) need a text field. */
const PICKER_VALUE = {
  date: new RegExp(`^${DATE}$`),
  datetime: new RegExp(`^${DATE}[ T]${TIME}$`),
  time: new RegExp(`^${TIME}$`),
};

function enumValues(fullType) {
  const m = /^(?:enum|set)\s*\((.*)\)\s*$/is.exec(fullType || '');
  if (!m) return null;
  const out = [];
  const re = /'((?:[^']|'')*)'/g;
  let x;
  while ((x = re.exec(m[1]))) out.push(x[1].replace(/''/g, "'"));
  return out;
}

function kindOfType(col) {
  const type = String(col.type || '').toLowerCase();
  const full = String(col.full_type || col.type || '');
  if (/^enum/i.test(full)) return { kind: 'enum', options: enumValues(full) || [] };
  if (/^set/i.test(full)) return { kind: 'set', options: enumValues(full) || [] };
  if (type === 'bit' && !/^bit(\(1\))?$/i.test(full)) return { kind: 'number' };
  if (/^(bool|boolean|bit)$/.test(type) || /^tinyint\(1\)/i.test(full)) return { kind: 'bool' };
  if (INT.test(type)) return { kind: 'number' };
  if (DEC.test(type)) return { kind: 'decimal' };
  if (HAS_ZONE.test(type)) return { kind: 'text' };
  if (type === 'date') return { kind: 'date' };
  if (/^(datetime|timestamp)/.test(type)) return { kind: 'datetime' };
  if (/^time/.test(type)) return { kind: 'time' };
  if (/json/.test(type)) return { kind: 'json' };
  if (TEXT.test(type)) return { kind: 'textarea' };
  return { kind: 'text' };
}

/** The pickers know no time zone: what they return would silently be another moment. */
const HAS_ZONE = /datetimeoffset|with time zone|tz$/;
const TEMPORAL = /^(small)?date|^time|^interval/i;

/**
 * Input descriptor of a column that starts with `text`.
 * @returns {{kind: string, options?: string[]}}
 */
export function inputKind(col, text = '') {
  const descriptor = kindOfType(col);
  const shown = PICKER_VALUE[descriptor.kind];
  return shown && text && !shown.test(text) ? { kind: 'text' } : descriptor;
}

/** Only the database writes the column: generated / computed, or a rowversion of SQL Server. */
export const isReadOnlyColumn = (col) => (col.generated !== null && col.generated !== undefined) || !!col.read_only;

/** Columns with a field: a new row has no value yet for those the database writes. */
export const formColumns = (columns, mode) => (mode === 'insert' || mode === 'duplicate' ? columns.filter((c) => !isReadOnlyColumn(c)) : columns);

export const hasDefault = (col) => !!col.default_kind && col.default_kind !== 'none';

/** Whether an empty field of a new row stands for the DEFAULT (or the next number). */
export const emptyMeansDefault = (col, mode) => !['edit', 'bulk'].includes(mode) && (!!col.auto_increment || (mode === 'insert' && hasDefault(col)));

/** Digits a JavaScript number keeps exactly. */
const EXACT_DIGITS = 15;

/** A cell that held a number gets one again, unless that would change what was typed (long numbers, blanks). */
export function editedValue(previous, entered) {
  if (typeof previous !== 'number' || !/^-?\d+(\.\d+)?$/.test(entered ?? '')) return entered;
  return entered.replace(/\D/g, '').length > EXACT_DIGITS ? entered : Number(entered);
}

/**
 * What to write for a field; undefined leaves the column out.
 * @param {object} f
 * @param {object} f.col  Column shape
 * @param {'insert'|'edit'|'duplicate'|'bulk'} f.mode
 * @param {string} f.kind  see inputKind
 * @param {any} f.original  value the form was opened with (undefined: none, or left to the DEFAULT)
 * @param {string|null} f.entered  what the field holds now
 * @param {boolean} f.isChanged  it differs from what the field held at first
 */
export function valueToWrite({ col, mode, kind, original, entered, isChanged }) {
  // The original, not the field: inputs drop fractions of a second, reformat JSON and can't show every value.
  if (!isChanged && mode !== 'insert') return mode === 'edit' ? undefined : original;
  if (entered !== '') return entered;
  const allowsEmpty = ['text', 'textarea'].includes(kind) && !TEMPORAL.test(col.type);
  if (mode === 'edit') return allowsEmpty || kind === 'set' || !col.nullable ? '' : null;
  if (mode === 'bulk') return allowsEmpty || kind === 'set' ? '' : undefined;
  if (emptyMeansDefault(col, mode) || (hasDefault(col) && !allowsEmpty)) return undefined;
  // empty non-text field without default: NULL when allowed, otherwise let the DB complain
  return !allowsEmpty && col.nullable ? null : '';
}
