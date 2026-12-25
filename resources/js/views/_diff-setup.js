/**
 * Schema diff: the setup card (source and target pickers, options, compare button).
 * @module views/_diff-setup
 */
import { h, cls, uid, setChildren } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { toastError } from '../ui/toast.js';
import { callout } from '../ui/feedback.js';
import { t } from '../i18n/index.js';
import { href } from '../router.js';
import { storage } from '../store.js';
import { connections, isReadOnly } from '../session.js';
import { getCaps, getDatabases, getSchemas } from '../data.js';

const DEFAULT_OPTIONS = {
  include: { tables: true, views: true, routines: true, triggers: true, events: true },
  ignore: { comments: false, auto_increment: true, collation: false, column_order: false, definer: true },
  detect_renames: false,
};
/** Not offered as the default source database (still selectable). */
const SYSTEM_DBS = new Set(['information_schema', 'mysql', 'performance_schema', 'sys', 'postgres', 'master', 'tempdb', 'model', 'msdb']);

export const loadOptions = () => {
  const saved = storage.get('diff.options', null);
  const o = JSON.parse(JSON.stringify(DEFAULT_OPTIONS));
  if (saved && typeof saved === 'object') {
    for (const g of ['include', 'ignore']) for (const k of Object.keys(o[g])) if (typeof saved[g]?.[k] === 'boolean') o[g][k] = saved[g][k];
    if (typeof saved.detect_renames === 'boolean') o.detect_renames = saved.detect_renames;
  }
  return o;
};

const connLabel = (c) => `${c.label || `${c.user || ''}@${c.host || c.driver}`} · ${c.driver}`;

/** Collapsible include / ignore / heuristics options; edits `o` in place and remembers it. */
function optionsBox(o, onChange) {
  const save = () => { storage.set('diff.options', o); onChange(); };
  const box = (group, key, label, help) => {
    const id = uid('do');
    const cb = h('input', {
      id, type: 'checkbox', class: 'checkbox mt-0.5', checked: group ? o[group][key] : o[key],
      onChange: () => { if (group) o[group][key] = cb.checked; else o[key] = cb.checked; save(); },
    });
    return h('div', { class: 'flex items-start gap-2' }, cb, h('label', { for: id, class: 'text-[13px] leading-5' }, label,
      help ? h('span', { class: 'block text-xs text-muted' }, help) : null));
  };
  return h('details', { class: 'overflow-hidden rounded-lg border border-border', open: storage.get('diff.optionsOpen', false) || undefined, onToggle: (e) => storage.set('diff.optionsOpen', e.currentTarget.open) },
    h('summary', { class: 'cursor-pointer select-none px-3 py-2 text-[13px] font-medium' }, t('diff.options')),
    h('div', { class: 'grid gap-4 border-t border-border p-3 md:grid-cols-3' },
      h('fieldset', { class: 'space-y-2' }, h('legend', { class: 'mb-1 text-xs font-semibold text-muted' }, t('diff.opt.include')),
        box('include', 'tables', t('diff.group.table')), box('include', 'views', t('diff.group.view')), box('include', 'routines', t('diff.group.routine')),
        box('include', 'triggers', t('diff.group.trigger')), box('include', 'events', t('diff.group.event'))),
      h('fieldset', { class: 'space-y-2' }, h('legend', { class: 'mb-1 text-xs font-semibold text-muted' }, t('diff.opt.ignore')),
        box('ignore', 'comments', t('diff.opt.comments')), box('ignore', 'auto_increment', t('diff.opt.autoIncrement')),
        box('ignore', 'collation', t('diff.opt.collation')), box('ignore', 'column_order', t('diff.opt.columnOrder')),
        box('ignore', 'definer', t('diff.opt.definer'))),
      h('fieldset', { class: 'space-y-2' }, h('legend', { class: 'mb-1 text-xs font-semibold text-muted' }, t('diff.opt.heuristics')),
        box(null, 'detect_renames', t('diff.opt.renames'), t('diff.opt.renamesHelp')))));
}

/**
 * @typedef {{conn: string, db: string, schema: string}} DiffSide
 */

/**
 * @param {object} o
 * @param {object} o.ctx  route context
 * @param {{source: DiffSide, target: DiffSide}} o.sides  edited in place
 * @param {object} o.options                              edited in place
 * @param {() => boolean} o.isComparing
 * @param {() => void} o.onCompare
 * @param {() => void} o.onReset  the choice changed: a shown result no longer belongs to it
 */
export function createSetup({ ctx, sides, options, isComparing, onCompare, onReset }) {
  // Every load of a side's lists has a number: an answer that is not the newest any more is dropped.
  const loads = { source: 0, target: 0 };
  const loading = { source: false, target: false };
  let closed = false;
  const box = h('section', { class: 'card space-y-4 p-4', 'aria-labelledby': 'diff-setup-h' });
  const driverError = h('div', { hidden: true });
  const compareBtn = h('button', { type: 'button', class: 'btn btn-primary', onClick: () => onCompare() }, icon('git-compare'), t('diff.compare'));

  /** Keep the choice in the URL (see views/schema-diff.js). */
  const syncUrl = () => {
    const { source, target } = sides;
    const tdb = target.conn !== ctx.conn || target.db !== ctx.db ? target.db : undefined;
    const params = {
      sc: source.conn, sdb: source.db, ss: source.schema || undefined,
      tc: target.conn !== ctx.conn ? target.conn : undefined,
      tdb,
      ts: tdb || target.schema !== (ctx.schema || '') ? target.schema : undefined, // without tdb the route's schema is the default
    };
    try { history.replaceState(history.state, '', href.diff(ctx.conn, ctx.db, ctx.schema, params)); } catch { /* ignore */ }
  };

  /** @returns {[string, string]|null} the drivers when they differ */
  function driverMismatch() {
    const a = connections().find((c) => String(c.id) === String(sides.source.conn));
    const b = connections().find((c) => String(c.id) === String(sides.target.conn));
    return !a || !b || a.driver === b.driver ? null : [a.driver, b.driver];
  }
  /** Update button, driver warning and URL to the current choice. */
  function refresh() {
    if (closed) return;
    const { source, target } = sides;
    const mismatch = driverMismatch();
    driverError.hidden = !mismatch;
    if (mismatch) setChildren(driverError, callout('danger', t('diff.driverMismatch', { source: mismatch[0], target: mismatch[1] })));
    const same = source.conn === target.conn && source.db === target.db && (source.schema || '') === (target.schema || '');
    compareBtn.disabled = isComparing() || loading.source || loading.target || !!mismatch || !source.db || !target.db || same;
    compareBtn.title = same ? t('diff.sameDatabase') : '';
    syncUrl();
  }
  function changed() {
    onReset();
    refresh();
  }

  /** Fieldset to pick connection, database and schema of one side. */
  function sidePicker(role) {
    const side = sides[role];
    const ids = { conn: uid('dc'), db: uid('dd'), schema: uid('ds') };
    const connSel = h('select', { id: ids.conn, class: 'select', onChange: () => { side.conn = connSel.value; side.db = ''; side.schema = ''; load(fillDbs); changed(); } },
      connections().map((c) => h('option', { value: String(c.id), selected: String(c.id) === String(side.conn) }, connLabel(c))));
    const dbSel = h('select', { id: ids.db, class: 'select', onChange: () => { side.db = dbSel.value; side.schema = ''; load(fillSchemas); changed(); } });
    const schemaSel = h('select', { id: ids.schema, class: 'select', onChange: () => { side.schema = schemaSel.value; changed(); } });
    const schemaField = h('div', { class: 'min-w-0', hidden: true }, h('label', { class: 'label', for: ids.schema }, t('diff.schema')), schemaSel);
    const roNote = h('p', { class: 'help flex items-center gap-1', hidden: true }, icon('lock', 'size-3.5'), t('diff.targetReadOnly'));

    /** @param {(isCurrent: () => boolean) => Promise<void>} fill */
    async function load(fill) {
      const number = ++loads[role];
      const isCurrent = () => !closed && number === loads[role];
      loading[role] = true;
      try {
        await fill(isCurrent);
      } finally {
        if (isCurrent()) { loading[role] = false; refresh(); }
      }
    }
    async function fillSchemas(isCurrent) {
      schemaField.hidden = true;
      try {
        const caps = await getCaps(side.conn);
        if (!isCurrent() || !caps.schemas || !side.db) return;
        const list = await getSchemas(side.conn, side.db);
        if (!isCurrent()) return;
        if (!side.schema || !list.includes(side.schema)) side.schema = list.includes('public') ? 'public' : (list[0] || '');
        setChildren(schemaSel, list.map((s) => h('option', { value: s, selected: s === side.schema }, s)));
        schemaField.hidden = !list.length;
      } catch { /* schema list optional */ }
    }
    async function fillDbs(isCurrent) {
      setChildren(dbSel, h('option', { value: '' }, t('common.loading')));
      dbSel.disabled = true;
      roNote.hidden = !(role === 'target' && isReadOnly(side.conn));
      try {
        const dbs = await getDatabases(side.conn);
        if (!isCurrent()) return;
        const names = dbs.map((d) => d.name);
        if (!side.db || !names.includes(side.db)) {
          // source defaults: same name as the target on another connection, else another database
          const other = sides.target.db;
          const candidates = names.filter((n) => !SYSTEM_DBS.has(n.toLowerCase()));
          side.db = role === 'source' && names.includes(other) && side.conn !== sides.target.conn ? other
            : (candidates.find((n) => !(role === 'source' && side.conn === sides.target.conn && n === other)) || candidates[0] || names[0] || '');
        }
        setChildren(dbSel, names.map((n) => h('option', { value: n, selected: n === side.db }, n)));
      } catch (e) {
        if (!isCurrent()) return;
        setChildren(dbSel, h('option', { value: '' }, '—'));
        toastError(e);
      }
      dbSel.disabled = false;
      await fillSchemas(isCurrent);
    }
    const title = role === 'source' ? t('diff.source') : t('diff.target');
    const help = role === 'source' ? t('diff.sourceHelp') : t('diff.targetHelp');
    const box = h('fieldset', { class: 'min-w-0 space-y-3 rounded-lg border border-border p-3' },
      h('legend', { class: 'px-1 text-[13px] font-semibold' }, h('span', { class: cls('me-1.5 badge', role === 'source' ? 'badge-accent' : 'badge-warning') }, role === 'source' ? 'A' : 'B'), title),
      h('p', { class: 'text-xs text-muted' }, help),
      h('div', { class: 'min-w-0' }, h('label', { class: 'label', for: ids.conn }, t('diff.connection')), connSel),
      h('div', { class: 'grid gap-3 sm:grid-cols-2' },
        h('div', { class: 'min-w-0' }, h('label', { class: 'label', for: ids.db }, t('diff.database')), dbSel),
        schemaField),
      roNote);
    return { box, fill: () => load(fillDbs) };
  }

  const swapBtn = h('button', {
    type: 'button', class: 'btn btn-sm self-center', 'aria-label': t('diff.swap'), title: t('diff.swap'),
    onClick: () => {
      const s = { ...sides.source };
      Object.assign(sides.source, sides.target);
      Object.assign(sides.target, s);
      onReset();
      draw();
    },
  }, icon('arrow-left-right', 'max-lg:rotate-90'));

  const otherConnHref = () => {
    const next = href.diff(ctx.conn, ctx.db, ctx.schema, {
      sc: '@path', tc: sides.target.conn, tdb: sides.target.db, ts: sides.target.schema || undefined,
    }).replace(/^#/, '');
    return href.login({ add: 1, next });
  };

  /** @returns {Promise<unknown>} the lists are loaded */
  function draw() {
    const s = sidePicker('source');
    const tg = sidePicker('target');
    setChildren(box,
      h('h2', { id: 'diff-setup-h', class: 'sr-only' }, t('diff.setup')),
      h('div', { class: 'flex flex-col gap-3 lg:flex-row lg:items-stretch' },
        h('div', { class: 'min-w-0 flex-1' }, s.box), swapBtn, h('div', { class: 'min-w-0 flex-1' }, tg.box)),
      driverError,
      optionsBox(options, changed),
      h('div', { class: 'flex flex-wrap items-center gap-3' }, compareBtn,
        h('a', { href: otherConnHref(), class: 'inline-flex items-center gap-1 text-[13px] link', onClick: (e) => { e.currentTarget.href = otherConnHref(); } },
          icon('plug', 'size-3.5'), t('diff.otherConnection'))));
    const loaded = Promise.all([s.fill(), tg.fill()]);
    refresh();
    return loaded;
  }

  return { box, compareBtn, draw, refresh, /** The page is left. */ close() { closed = true; } };
}
