/**
 * Routine / trigger / event editor: what each engine supports, blank definitions for new objects,
 * and the definition sent to the server (no DOM).
 * @module views/_routine-defs
 */
import { t } from '../i18n/index.js';

/** Per engine: parameter modes, trigger timings / events and which optional parts exist. */
export const DRIVERS = {
  mysql: {
    modes: { PROCEDURE: ['IN', 'OUT', 'INOUT'], FUNCTION: ['IN'] }, defaults: false, paramNamesOptional: false,
    timings: ['BEFORE', 'AFTER'], events: ['INSERT', 'UPDATE', 'DELETE'], multiEvent: false, triggerBody: true,
  },
  pgsql: {
    modes: { PROCEDURE: ['IN', 'OUT', 'INOUT', 'VARIADIC'], FUNCTION: ['IN', 'OUT', 'INOUT', 'VARIADIC'] }, defaults: true, paramNamesOptional: true,
    timings: ['BEFORE', 'AFTER', 'INSTEAD OF'], events: ['INSERT', 'UPDATE', 'DELETE', 'TRUNCATE'], multiEvent: true, triggerBody: false, levels: true, when: true, updateOf: true,
  },
  sqlsrv: {
    modes: { PROCEDURE: ['IN', 'OUT'], FUNCTION: ['IN'] }, defaults: true, paramNamesOptional: false,
    timings: ['AFTER', 'INSTEAD OF'], events: ['INSERT', 'UPDATE', 'DELETE'], multiEvent: true, triggerBody: true,
  },
  sqlite: {
    modes: { PROCEDURE: [], FUNCTION: [] }, defaults: false,
    timings: ['BEFORE', 'AFTER', 'INSTEAD OF'], events: ['INSERT', 'UPDATE', 'DELETE'], multiEvent: false, triggerBody: true, when: true, updateOf: true,
  },
};

/** Blank definition for a new object. */
export function blankDef(kind, driver, ctx) {
  const p = ctx.params || {};
  if (kind === 'trigger') {
    const d = { name: '', table: p.table || '', timing: DRIVERS[driver].timings[0], events: ['INSERT'], level: 'ROW', columns: [], when: '', body: '' };
    if (driver === 'mysql') d.body = 'BEGIN\n  \nEND';
    if (driver === 'sqlsrv') { d.timing = 'AFTER'; d.body = 'BEGIN\n  SET NOCOUNT ON;\n  \nEND'; }
    if (driver === 'pgsql') { d.function = ''; d.function_schema = ''; d.arguments = []; }
    return d;
  }
  if (kind === 'event') {
    return { name: '', schedule: { type: 'every', interval_value: '1', interval_field: 'DAY', starts: '', ends: '', at: '' }, preserve: false, status: 'ENABLE', comment: '', definer: '', body: 'BEGIN\n  \nEND' };
  }
  const type = String(p.new || p.type || 'procedure').toUpperCase() === 'FUNCTION' ? 'FUNCTION' : 'PROCEDURE';
  const d = { name: '', type, parameters: [], returns: '', body: '', comment: '' };
  if (driver === 'mysql') Object.assign(d, { deterministic: false, data_access: 'CONTAINS SQL', security: 'DEFINER', definer: '', body: type === 'FUNCTION' ? 'BEGIN\n  RETURN NULL;\nEND' : 'BEGIN\n  \nEND', returns: type === 'FUNCTION' ? 'INT' : '' });
  if (driver === 'pgsql') {
    Object.assign(d, { language: 'plpgsql', volatility: 'VOLATILE', strict: false, security: 'INVOKER', parallel: 'UNSAFE', config: [], definer: '', returns: type === 'FUNCTION' ? (p.returns === 'trigger' ? 'trigger' : 'integer') : '' });
    d.body = p.returns === 'trigger' ? 'BEGIN\n  RETURN NEW;\nEND;' : (type === 'FUNCTION' ? 'BEGIN\n  RETURN NULL;\nEND;' : 'BEGIN\n  \nEND;');
  }
  if (driver === 'sqlsrv') Object.assign(d, { execute_as: '', schemabinding: false, recompile: false, returns: type === 'FUNCTION' ? 'int' : '', body: type === 'FUNCTION' ? 'BEGIN\n  RETURN NULL;\nEND' : 'BEGIN\n  SET NOCOUNT ON;\n  \nEND' });
  return d;
}

/** Triggers of PostgreSQL call a function instead of having a body. */
export const hasBody = (kind, driver) => kind !== 'trigger' || DRIVERS[driver].triggerBody;

/** Cleaned-up copy of the edited definition, as the save action expects it. */
export function toDefinition(kind, driver, def) {
  const d = structuredClone(def);
  d.name = String(d.name || '').trim();
  if (kind === 'routine') {
    d.parameters = (d.parameters || []).map((p) => ({ ...p, name: String(p.name || '').trim(), type: String(p.type || '').trim() }));
    if (d.type !== 'FUNCTION') d.returns = null;
  }
  if (kind === 'trigger' && driver === 'mysql' && d.order && !d.order.trigger) delete d.order;
  if (kind === 'event') {
    const s = d.schedule;
    d.schedule = s.type === 'at' ? { type: 'at', at: s.at } : { type: 'every', interval_value: s.interval_value, interval_field: s.interval_field, starts: s.starts || null, ends: s.ends || null };
  }
  return d;
}

/**
 * First problem of a definition as a message, or null.
 * @param {object} d  from toDefinition()
 */
export function definitionError(kind, driver, d) {
  const profile = DRIVERS[driver];
  if (!d.name) return t('routines.err.name');
  if (kind === 'routine') {
    for (const [i, p] of d.parameters.entries()) {
      if (!p.name && !profile.paramNamesOptional) return t('routines.err.paramName', { n: i + 1 });
      if (!p.type) return t('routines.err.paramType', { n: i + 1 });
    }
    if (d.type === 'FUNCTION' && !String(d.returns || '').trim() && !(driver === 'pgsql' && d.parameters.some((p) => p.mode === 'OUT' || p.mode === 'INOUT'))) return t('routines.err.returns');
  }
  if (kind === 'trigger') {
    if (!d.table) return t('routines.err.table');
    if (!(d.events || []).length) return t('routines.err.events');
    if (driver === 'pgsql' && !d.function) return t('routines.err.function');
  }
  if (hasBody(kind, driver) && !String(d.body || '').trim()) return t('routines.err.body');
  return null;
}
