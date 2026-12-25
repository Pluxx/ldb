/**
 * Routine / trigger / event editor: the form next to the body (name, parameters, characteristics /
 * timing + events / schedule).
 * @module views/_routine-form
 */
import { h, cls, uid, setChildren } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { callout } from '../ui/feedback.js';
import { t } from '../i18n/index.js';
import { href } from '../router.js';
import { getTableInfo } from '../data.js';
import { createTypePicker } from './_table-editor.js';
import { DRIVERS } from './_routine-defs.js';

const DATA_ACCESS = ['CONTAINS SQL', 'NO SQL', 'READS SQL DATA', 'MODIFIES SQL DATA'];
const VOLATILITY = ['VOLATILE', 'STABLE', 'IMMUTABLE'];
const PARALLEL = ['UNSAFE', 'RESTRICTED', 'SAFE'];
const PG_LANGS = ['plpgsql', 'sql'];
const INTERVAL_UNITS = ['SECOND', 'MINUTE', 'HOUR', 'DAY', 'WEEK', 'MONTH', 'QUARTER', 'YEAR',
  'MINUTE_SECOND', 'HOUR_SECOND', 'HOUR_MINUTE', 'DAY_SECOND', 'DAY_MINUTE', 'DAY_HOUR', 'YEAR_MONTH'];
const EVENT_STATUS = ['ENABLE', 'DISABLE', 'DISABLE ON SLAVE'];

/** Datetime from the server ("2026-01-01 10:00:00") → datetime-local value and back. */
const toLocalInput = (v) => (v ? String(v).replace(' ', 'T').slice(0, 19) : '');
const fromLocalInput = (v) => (v ? String(v).replace('T', ' ') : '');

/**
 * @typedef {object} RoutineFormOptions
 * @property {'routine'|'trigger'|'event'} kind
 * @property {string} driver
 * @property {{conn: string, db: string, schema?: string}} base
 * @property {object} def        definition, edited in place
 * @property {object|null} info  *.info of the server (null for a new object)
 * @property {object} types      type groups for the type pickers
 * @property {object} objects    db.objects (tables, trigger functions, other triggers)
 * @property {string} currentUser
 * @property {boolean} readOnly
 * @property {() => void} onChange
 */

/**
 * @param {RoutineFormOptions} o
 * @returns {{el: HTMLElement, draw: () => void, focus: () => void}}
 */
export function createRoutineForm(o) {
  const form = h('div', { class: 'space-y-5' });
  const el = h('fieldset', { class: 'min-w-0 space-y-5', disabled: o.readOnly }, form);
  const build = { routine: routineForm, trigger: triggerForm, event: eventForm }[o.kind];
  const fields = createFields(o.def, o.onChange);
  const controls = () => [...form.querySelectorAll('input, select, textarea, button')];
  const draw = () => {
    const focused = document.activeElement;
    const index = controls().indexOf(focused);
    setChildren(form, ...build(o, fields, draw));
    const same = controls()[index];
    if (same && same.type === focused.type) same.focus(); // also keeps a list usable with the arrow keys
  };
  return { el, draw, focus: () => form.querySelector('[data-autofocus]')?.focus() };
}

/* ------------------------------------------------------------------ form controls */

const field = (label, control, help, extra) => {
  const id = control.id || uid('re');
  control.id = id;
  return h('div', { class: cls('min-w-0', extra) }, h('label', { class: 'label', for: id }, label), control, help ? h('p', { class: 'help' }, help) : null);
};
const section = (title, ...body) => h('section', { class: 'space-y-3' }, h('h2', { class: 'text-[13px] font-semibold text-muted' }, title), ...body);
/** Two-column grid of fields. */
const grid = (...children) => h('div', { class: 'grid gap-3 sm:grid-cols-2' }, ...children);
const splitList = (text, separator) => text.split(separator).map((x) => x.trim()).filter(Boolean);

/** Controls that edit `def` in place. */
function createFields(def, onChange) {
  const input = (key, o = {}) => {
    const inp = h('input', {
      class: cls('input', o.mono && 'font-mono'), value: def[key] ?? '', dir: o.mono ? 'ltr' : 'auto',
      autocomplete: 'off', spellcheck: 'false', placeholder: o.placeholder || '', type: 'text',
      onInput: () => { def[key] = inp.value; onChange(); },
    });
    return inp;
  };
  const select = (value, options, onPick, o = {}) => {
    const sel = h('select', { class: cls('select', o.small && 'input-sm'), 'aria-label': o.label, onChange: () => { onPick(sel.value); onChange(); } },
      options.map((op) => (typeof op === 'string' ? { value: op, label: op } : op)).map((op) => h('option', { value: op.value, selected: String(op.value) === String(value ?? '') }, op.label)));
    return sel;
  };
  const checkbox = (key, label, help) => {
    const c = h('input', { type: 'checkbox', class: 'checkbox', checked: !!def[key], onChange: () => { def[key] = c.checked; onChange(); } });
    return h('div', {}, h('label', { class: 'flex min-h-9 items-center gap-2 text-[13px]' }, c, label), help ? h('p', { class: 'help' }, help) : null);
  };
  /** Text input for a value that is parsed on input. */
  const parsedInput = (value, placeholder, onInput) => h('input', { class: 'input font-mono', dir: 'ltr', value, placeholder, spellcheck: 'false', onInput: (e) => { onInput(e.target.value); onChange(); } });
  const nameField = () => {
    const nameIn = input('name', { mono: true, placeholder: t('routines.namePlaceholder') });
    nameIn.setAttribute('data-autofocus', '');
    return field(t('routines.name'), nameIn);
  };
  return { input, select, checkbox, parsedInput, nameField };
}

/** MySQL: DEFINER account. */
const definerField = (input, currentUser) => field(t('routines.definer'), input('definer', { mono: true, placeholder: currentUser || 'CURRENT_USER' }), t('routines.definerHelp'));

/* ------------------------------------------------------------------ routine */

/** @param {RoutineFormOptions} o */
function routineForm(o, fields, redraw) {
  const { driver, def, info } = o;
  const { select, input, nameField } = fields;
  const typeSel = select(def.type, [{ value: 'PROCEDURE', label: t('routines.type.procedure') }, { value: 'FUNCTION', label: t('routines.type.function') }], (v) => {
    def.type = v;
    const allowed = DRIVERS[driver].modes[v];
    def.parameters.forEach((p) => { if (!allowed.includes(p.mode)) p.mode = 'IN'; });
    redraw();
  });
  const characteristics = { mysql: mysqlCharacteristics, pgsql: pgsqlCharacteristics, sqlsrv: sqlsrvCharacteristics }[driver];
  return [
    grid(nameField(), field(t('routines.typeLabel'), typeSel)),
    section(t('routines.parameters'), parameterList(o, fields, redraw)),
    def.type === 'FUNCTION' ? returnType(o) : null,
    section(t('routines.characteristics'), grid(
      info?.overloads > 1 ? h('div', { class: 'sm:col-span-2' }, callout('info', t('routines.overloadNote', { n: info.overloads, sig: `${info.name}(${info.signature})` }))) : null,
      characteristics ? characteristics(o, fields) : null,
      field(t('routines.comment'), input('comment'), null, 'sm:col-span-2'))),
  ];
}

function returnType({ driver, def, types, onChange }) {
  const picker = createTypePicker({ value: def.returns || '', groups: types, label: t('routines.returns'), onChange: (v) => { if (v !== (def.returns || '')) { def.returns = v; onChange(); } } });
  const help = driver === 'pgsql' ? t('routines.returnsHelpPg') : driver === 'sqlsrv' ? t('routines.returnsHelpSqlsrv') : null;
  return field(t('routines.returns'), picker.input, help);
}

function mysqlCharacteristics({ def, currentUser }, { input, select, checkbox }) {
  return [
    checkbox('deterministic', 'DETERMINISTIC', t('routines.deterministicHelp')),
    field(t('routines.dataAccess'), select(def.data_access, DATA_ACCESS, (v) => { def.data_access = v; })),
    field(t('routines.security'), select(def.security, ['DEFINER', 'INVOKER'], (v) => { def.security = v; }), t('routines.securityHelp')),
    definerField(input, currentUser),
  ];
}

function pgsqlCharacteristics({ def, currentUser, onChange }, { input, select, checkbox }) {
  const langs = [...new Set([...PG_LANGS, def.language].filter(Boolean))];
  const securityDefiner = h('input', { type: 'checkbox', class: 'checkbox', checked: def.security === 'DEFINER', onChange: (e) => { def.security = e.target.checked ? 'DEFINER' : 'INVOKER'; onChange(); } });
  const config = h('textarea', { class: 'textarea font-mono text-[12.5px]', rows: 2, dir: 'ltr', spellcheck: 'false', placeholder: 'search_path = public, pg_temp', onInput: () => { def.config = splitList(config.value, '\n'); onChange(); } });
  config.value = (def.config || []).join('\n');
  return [
    field(t('routines.language'), select(def.language, langs, (v) => { def.language = v; })),
    def.type === 'FUNCTION' ? [
      field(t('routines.volatility'), select(def.volatility, VOLATILITY, (v) => { def.volatility = v; }), t('routines.volatilityHelp')),
      field(t('routines.parallel'), select(def.parallel || 'UNSAFE', PARALLEL, (v) => { def.parallel = v; })),
      checkbox('strict', 'STRICT', t('routines.strictHelp')),
    ] : null,
    h('div', {}, h('label', { class: 'flex min-h-9 items-center gap-2 text-[13px]' }, securityDefiner, 'SECURITY DEFINER'), h('p', { class: 'help' }, t('routines.securityHelp'))),
    field(t('routines.owner'), input('definer', { mono: true, placeholder: currentUser })),
    field(t('routines.config'), config, t('routines.configHelp'), 'sm:col-span-2'),
  ];
}

function sqlsrvCharacteristics({ def }, { select, checkbox }) {
  return [
    field('EXECUTE AS', select(def.execute_as || '', [{ value: '', label: 'CALLER' }, 'OWNER', 'SELF'], (v) => { def.execute_as = v; })),
    def.type === 'FUNCTION' ? checkbox('schemabinding', 'SCHEMABINDING') : checkbox('recompile', 'RECOMPILE'),
  ];
}

function parameterList(o, { select }, redraw) {
  const { driver, def, types, readOnly, onChange } = o;
  const profile = DRIVERS[driver];
  const params = def.parameters;
  const modes = profile.modes[def.type] || ['IN'];
  const change = () => { onChange(); redraw(); };

  const row = (p, i) => {
    const nameIn = h('input', { class: 'input input-sm font-mono', value: p.name || '', dir: 'ltr', spellcheck: 'false', autocomplete: 'off', 'aria-label': t('routines.param.nameN', { n: i + 1 }), placeholder: driver === 'sqlsrv' ? '@name' : t('routines.param.name'), onInput: () => { p.name = nameIn.value; onChange(); } });
    const picker = createTypePicker({ value: p.type || '', groups: types, small: true, label: t('routines.param.typeN', { n: i + 1 }), onChange: (v) => { if (v !== (p.type || '')) { p.type = v; onChange(); } } });
    const modeSel = modes.length > 1 ? select(p.mode || 'IN', modes, (v) => { p.mode = v; }, { small: true, label: t('routines.param.modeN', { n: i + 1 }) }) : null;
    const defIn = profile.defaults ? h('input', { class: 'input input-sm font-mono', value: p.default ?? '', dir: 'ltr', spellcheck: 'false', autocomplete: 'off', 'aria-label': t('routines.param.defaultN', { n: i + 1 }), placeholder: t('routines.param.default'), onInput: () => { p.default = defIn.value === '' ? null : defIn.value; onChange(); } }) : null;
    const move = (d) => { const j = i + d; if (j < 0 || j >= params.length) return; [params[i], params[j]] = [params[j], params[i]]; change(); };
    const iconBtn = (ic, label, fn, disabled) => h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon', 'aria-label': label, title: label, disabled, onClick: fn }, icon(ic));
    return h('div', { class: 'flex flex-wrap items-center gap-1.5 rounded-lg border border-border p-1.5 sm:flex-nowrap', role: 'group', 'aria-label': t('routines.param.groupN', { n: i + 1 }) },
      modeSel ? h('div', { class: 'w-24 shrink-0' }, modeSel) : null,
      h('div', { class: 'min-w-0 flex-1 basis-28' }, nameIn),
      h('div', { class: 'min-w-0 flex-1 basis-32' }, picker.input),
      defIn ? h('div', { class: 'min-w-0 flex-1 basis-24' }, defIn) : null,
      h('div', { class: 'flex shrink-0 items-center' },
        iconBtn('arrow-up', t('routines.param.up'), () => move(-1), i === 0),
        iconBtn('arrow-down', t('routines.param.down'), () => move(1), i === params.length - 1),
        iconBtn('x', t('routines.param.remove'), () => { params.splice(i, 1); change(); })));
  };

  const list = h('div', { class: 'space-y-2' }, params.length ? params.map(row) : h('p', { class: 'text-[13px] text-muted' }, t('routines.param.none')));
  const add = h('button', { type: 'button', class: 'btn btn-sm', onClick: (e) => {
    const form = e.currentTarget.closest('fieldset');
    params.push({ mode: 'IN', name: `${driver === 'sqlsrv' ? '@' : ''}p${params.length + 1}`, type: driver === 'pgsql' ? 'integer' : driver === 'sqlsrv' ? 'int' : 'INT', default: null });
    change();
    const inputs = form.querySelectorAll('[role=group] input');
    inputs[inputs.length - (profile.defaults ? 3 : 2)]?.focus();
  } }, icon('plus'), t('routines.param.add'));
  return h('div', { class: 'space-y-2' }, list, readOnly ? null : add);
}

/* ------------------------------------------------------------------ trigger */

/** @param {RoutineFormOptions} o */
function triggerForm(o, fields, redraw) {
  const { driver, def, info } = o;
  const { select, nameField } = fields;
  const profile = DRIVERS[driver];
  const tables = [...(o.objects.tables || []).filter((x) => x.type !== 'view'), ...(o.objects.views || []), ...(o.objects.tables || []).filter((x) => x.type === 'view')].map((x) => x.name);
  const names = [...new Set([def.table, ...tables].filter(Boolean))];
  const tableSel = select(def.table, [{ value: '', label: t('routines.trigger.chooseTable') }, ...names], (v) => { def.table = v; delete def.order; redraw(); });
  const timingSel = select(def.timing, profile.timings, (v) => { def.timing = v; });
  const more = [
    profile.levels ? field(t('routines.trigger.level'), select(def.level || 'ROW', [{ value: 'ROW', label: 'FOR EACH ROW' }, { value: 'STATEMENT', label: 'FOR EACH STATEMENT' }], (v) => { def.level = v; })) : null,
    profile.updateOf && (def.events || []).includes('UPDATE') ? updateOfField(o, fields) : null,
    profile.when ? field(t('routines.trigger.when'), fields.parsedInput(def.when || '', driver === 'pgsql' ? 'OLD.status IS DISTINCT FROM NEW.status' : 'NEW.qty > 0', (v) => { def.when = v; }), t('routines.trigger.whenHelp'), 'sm:col-span-2') : null,
    ...(driver === 'pgsql' ? triggerFunctionFields(o, fields, redraw) : []),
    ...(driver === 'mysql' ? [definerField(fields.input, o.currentUser), triggerOrder(o, fields)] : []),
  ].filter(Boolean);
  return [
    grid(
      nameField(),
      field(t('routines.trigger.table'), tableSel),
      field(t('routines.trigger.timing'), timingSel, driver === 'pgsql' || driver === 'sqlite' ? t('routines.trigger.insteadHelp') : null),
      h('div', {}, h('div', { class: 'label' }, t('routines.trigger.events')), eventChoice(o, redraw))),
    info?.constraint ? callout('warning', t('routines.trigger.constraint')) : null,
    more.length ? section(t('routines.characteristics'), grid(more)) : null,
  ];
}

/** Events that fire the trigger: checkboxes, or radio buttons where only one is possible. */
function eventChoice({ driver, def, onChange }, redraw) {
  const { events, multiEvent } = DRIVERS[driver];
  const name = uid('ev');
  return h('div', { class: 'flex flex-wrap gap-x-4 gap-y-1', role: multiEvent ? 'group' : 'radiogroup', 'aria-label': t('routines.trigger.events') }, events.map((ev) => {
    const c = h('input', {
      type: multiEvent ? 'checkbox' : 'radio', name, class: 'checkbox', checked: (def.events || []).includes(ev),
      onChange: () => {
        def.events = multiEvent ? events.filter((x) => (x === ev ? c.checked : def.events.includes(x))) : [ev];
        onChange();
        redraw();
      },
    });
    return h('label', { class: 'flex min-h-9 items-center gap-2 font-mono text-[13px]' }, c, ev);
  }));
}

/** UPDATE OF columns, with the columns of the table as suggestions. */
function updateOfField({ base: { conn, db, schema }, def }, { parsedInput }) {
  const cols = parsedInput((def.columns || []).join(', '), 'col1, col2', (v) => { def.columns = splitList(v, ','); });
  const el = field(t('routines.trigger.updateOf'), cols, t('routines.trigger.updateOfHelp'));
  if (def.table) {
    getTableInfo(conn, db, schema, def.table).then((ti) => {
      const dl = h('datalist', { id: uid('cols') }, (ti.columns || []).map((c) => h('option', { value: c.name })));
      cols.setAttribute('list', dl.id);
      cols.after(dl);
    }).catch(() => {});
  }
  return el;
}

/** PostgreSQL: the function a trigger calls, with its arguments. */
function triggerFunctionFields({ base: { conn, db, schema }, def, objects, readOnly }, { select, parsedInput }, redraw) {
  const fns = (objects.routines || []).filter((r) => r.type === 'FUNCTION' && /^trigger$/i.test(String(r.returns || ''))).map((r) => r.name);
  const names = [...new Set([def.function, ...fns].filter(Boolean))];
  const fnSel = select(def.function, [{ value: '', label: t('routines.trigger.chooseFunction') }, ...names], (v) => { def.function = v; def.function_schema = ''; redraw(); });
  const args = parsedInput((def.arguments || []).join(', '), 'arg1, arg2', (v) => { def.arguments = splitList(v, ','); });
  const links = h('div', { class: 'flex flex-wrap gap-2 pt-1' },
    def.function ? h('a', { class: 'btn btn-sm', href: href.dbObject(conn, db, def.function_schema || schema, 'routine', def.function, { type: 'function' }) }, icon('pencil'), t('routines.trigger.editFunction')) : null,
    readOnly ? null : h('a', { class: 'btn btn-sm', href: href.dbObject(conn, db, schema, 'routine', null, { new: 'function', returns: 'trigger' }) }, icon('plus'), t('routines.trigger.newFunction')));
  return [
    field(t('routines.trigger.function'), fnSel, t('routines.trigger.functionHelp')),
    field(t('routines.trigger.arguments'), args, t('routines.trigger.argumentsHelp')),
    h('div', { class: 'sm:col-span-2' }, links),
  ];
}

/** MySQL: position among the other triggers of the table (null when there are none). */
function triggerOrder({ def, info, objects }, { select }) {
  const others = (objects.triggers || []).filter((x) => x.table === def.table && x.name !== (info?.name || def.name)).map((x) => x.name);
  if (!others.length) return null;
  def.order = def.order || { kind: 'FOLLOWS', trigger: '' };
  return h('div', { class: 'grid grid-cols-2 gap-2' },
    field(t('routines.trigger.order'), select(def.order.kind, ['FOLLOWS', 'PRECEDES'], (v) => { def.order.kind = v; })),
    field(t('routines.trigger.orderOf'), select(def.order.trigger, [{ value: '', label: '—' }, ...others], (v) => { def.order.trigger = v; })));
}

/* ------------------------------------------------------------------ event */

/** @param {RoutineFormOptions} o */
function eventForm(o, { input, select, checkbox, nameField }, redraw) {
  const { def, info } = o;
  const status = String(def.status || 'ENABLE').replace('DISABLE ON REPLICA', 'DISABLE ON SLAVE');
  return [
    grid(nameField(), field(t('routines.event.status'), select(status, EVENT_STATUS, (v) => { def.status = v; }))),
    info?.scheduler && !/^(ON|1)$/i.test(info.scheduler) ? callout('warning', t('routines.event.schedulerOff', { value: info.scheduler })) : null,
    section(t('routines.event.schedule'), ...scheduleFields(o, select, redraw)),
    section(t('routines.characteristics'), grid(
      checkbox('preserve', 'ON COMPLETION PRESERVE', t('routines.event.preserveHelp')),
      definerField(input, o.currentUser),
      field(t('routines.comment'), input('comment'), null, 'sm:col-span-2'))),
  ];
}

/** Once at a time, or repeated in an interval. */
function scheduleFields({ def: { schedule: s }, onChange }, select, redraw) {
  const typeName = uid('st');
  const radio = (v, label) => h('label', { class: 'flex min-h-9 items-center gap-2 text-[13px]' },
    h('input', { type: 'radio', class: 'checkbox', name: typeName, checked: s.type === v, onChange: () => { s.type = v; onChange(); redraw(); } }), label);
  const datetime = (key, label) => field(label, h('input', { type: 'datetime-local', step: '1', class: 'input font-mono', dir: 'ltr', value: toLocalInput(s[key]), onInput: (e) => { s[key] = fromLocalInput(e.target.value); onChange(); } }));
  const typeChoice = h('div', { class: 'flex flex-wrap gap-x-5', role: 'radiogroup', 'aria-label': t('routines.event.schedule') }, radio('at', t('routines.event.once')), radio('every', t('routines.event.every')));
  if (s.type === 'at') return [typeChoice, grid(datetime('at', t('routines.event.at')))];

  const compound = /_/.test(s.interval_field || ''); // e.g. DAY_HOUR: '1 12'
  const interval = h('input', { class: 'input font-mono', dir: 'ltr', value: s.interval_value ?? '1', inputmode: compound ? 'text' : 'numeric', onInput: (e) => { s.interval_value = e.target.value; onChange(); } });
  return [typeChoice, grid(
    field(t('routines.event.interval'), interval, compound ? t('routines.event.compoundHelp') : null),
    field(t('routines.event.unit'), select(s.interval_field || 'DAY', INTERVAL_UNITS, (v) => { s.interval_field = v; redraw(); })),
    datetime('starts', t('routines.event.starts')),
    datetime('ends', t('routines.event.ends')))];
}
