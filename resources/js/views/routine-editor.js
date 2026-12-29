/**
 * Routine / trigger / event editor (#/c/{conn}/db/{db}[@schema]/{routine|trigger|event}[/{name}]).
 * One component for the three kinds: a kind-specific header form (name, parameters, return type,
 * characteristics / timing + events / schedule) next to the body in the SQL editor component.
 * Actions: Save (routine.save … preview → review dialog → execute), Execute (routines: parameter
 * dialog → result sets + OUT values via the shared result view), Copy as SQL, Open in SQL editor,
 * Drop (typed confirmation). Read-only connections: view only, functions can still be executed.
 * Query: ?new=procedure|function (routine) / ?new=1 (trigger, event), ?type=, ?sig= (PG overload),
 * ?table= (trigger: preset / disambiguation), ?returns=trigger (new PG trigger function).
 */
import { h, on, isMobile, setChildren } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { openModal, confirmDialog } from '../ui/modal.js';
import { bindMenu } from '../ui/menu.js';
import { copyWithToast, toast, toastError } from '../ui/toast.js';
import { skeleton, errorState, callout } from '../ui/feedback.js';
import { createSqlEditor } from '../ui/sqleditor.js';
import { t } from '../i18n/index.js';
import { api } from '../api.js';
import { appStore } from '../store.js';
import { href, navigate, setLeaveGuard } from '../router.js';
import { getObjects, getOverview, getCompletions, invalidate } from '../data.js';
import { loadMeta, reviewSqlDialog } from './_table-editor.js';
import { DRIVERS, blankDef, hasBody, toDefinition, definitionError } from './_routine-defs.js';
import { createRoutineForm } from './_routine-form.js';
import { bodyLine } from './_routine-error.js';
import { createExecutor } from './_routine-execute.js';

let cleanup = [];
let gen = 0; // render generation: a render that awaited past its destroy() stops there

/** "New procedure" / "New trigger" … */
const newLabel = (kind, type) => t(kind === 'trigger' ? 'routines.newTrigger' : kind === 'event' ? 'routines.newEvent' : String(type).toUpperCase() === 'FUNCTION' ? 'routines.newFunction' : 'routines.newProcedure');

/** Server info, type groups, objects and (existing object) its definition. */
async function load({ conn, db, schema, caps, kind, object, params }) {
  const base = { conn, db, schema, name: object };
  const loadInfo = {
    routine: () => api('routine.info', { ...base, type: params.type || undefined, ...(params.sig !== undefined ? { signature: params.sig } : {}) }),
    trigger: () => api('trigger.info', { ...base, table: params.table || undefined }),
    event: () => api('event.info', base),
  }[kind];
  const { info: server } = await getOverview(conn);
  const [meta, objects, info] = await Promise.all([
    loadMeta(conn, caps).catch(() => ({ types: {} })),
    getObjects(conn, db, schema).catch(() => ({ tables: [], views: [], routines: [], triggers: [] })),
    object ? loadInfo() : null,
  ]);
  if (!DRIVERS[server.driver]) throw new Error(t('routines.unsupported'));
  return { driver: server.driver, currentUser: server.user || '', types: meta.types, objects, info: info || null };
}

/**
 * The edited object.
 * @typedef {object} EditedObject
 * @property {'routine'|'trigger'|'event'} kind
 * @property {string} driver
 * @property {{conn: string, db: string, schema?: string}} base
 * @property {object} def        definition being edited
 * @property {object|null} info  *.info as loaded (null: new object)
 * @property {boolean} readOnly
 * @property {boolean} dirty     unsaved changes
 * @property {boolean} [saving]  preview or review of the save is open
 */

/* ------------------------------------------------------------------ actions */

const warningText = (w) => {
  const key = `routines.warn.${w}`;
  const txt = t(key);
  return txt === key ? w : txt;
};

/** The object as it was loaded, for the save actions (undefined: new object). */
const originalOf = (info) => (info ? { name: info.name, type: info.type, signature: info.signature, table: info.table } : undefined);

const routinesNamed = ({ conn, db, schema }, name) => getObjects(conn, db, schema)
  .then((o) => (o.routines || []).filter((r) => r.name === name).map((r) => r.arguments), () => []);

/** Signature that tells the saved routine from others of its name; undefined: there are none. */
function savedOverload(before, after, info) {
  if (after.length < 2) return undefined;
  return after.find((signature) => !before.includes(signature)) ?? info?.signature;
}

async function save(doc) {
  if (doc.saving) return;
  doc.saving = true;
  try { await reviewAndSave(doc); } finally { doc.saving = false; }
}

/** Check, preview, review, save; then open the saved object. */
async function reviewAndSave(doc) {
  const { kind, driver, base, info } = doc;
  const definition = toDefinition(kind, driver, doc.def);
  const err = definitionError(kind, driver, definition);
  if (err) { toast.error(err); return; }
  const { name } = definition;
  const action = `${kind}.save`;
  const params = { ...base, definition, original: originalOf(info) };
  let prev;
  try { prev = await api(action, { ...params, preview: true }); } catch (e) { toastError(e, t('routines.saveFailed')); return; }
  const before = kind === 'routine' ? await routinesNamed(base, name) : [];
  const warnings = prev.warnings || [];
  const res = await reviewSqlDialog({
    title: info ? t('routines.reviewSave', { name }) : t('routines.reviewCreate', { name }),
    sql: prev.sql || [],
    danger: warnings.length > 0 ? true : undefined,
    notes: warnings.map((w) => callout('warning', warningText(w))),
    confirmLabel: t('common.save'),
    execute: () => api(action, params).catch((e) => {
      const line = bodyLine(e.message, e.sql || '', definition.body || '');
      if (line) e.message += ` (${t('routines.bodyLine', { n: line })})`;
      throw e;
    }),
  });
  if (!res) return;
  doc.dirty = false;
  toast.success(t('routines.saved', { name }));
  invalidate(base.conn, base.db);
  const query = {};
  if (kind === 'routine') {
    query.type = definition.type.toLowerCase();
    query.sig = savedOverload(before, await routinesNamed(base, name), info);
  }
  if (kind === 'trigger' && driver === 'pgsql') query.table = definition.table;
  navigate(href.dbObject(base.conn, base.db, base.schema, kind, name, query), { replace: true });
}

/** Script that saves the edited definition (as loaded when it can't be edited or has no name yet). */
async function scriptText({ kind, driver, base, def, info, readOnly, dirty }) {
  if (readOnly || !String(def.name || '').trim()) return info?.sql || '';
  try {
    const res = await api(`${kind}.save`, { ...base, definition: toDefinition(kind, driver, def), original: originalOf(info), preview: true });
    return res.script || (res.sql || []).join(';\n\n');
  } catch (e) {
    if (info?.sql && !dirty) return info.sql;
    throw e;
  }
}

async function copyScript(doc) {
  try { await copyWithToast(await scriptText(doc)); } catch (e) { toastError(e); }
}

async function openInEditor(doc) {
  const { conn, db, schema } = doc.base;
  try {
    const s = await scriptText(doc);
    appStore.set({ pendingSql: { sql: s, db, schema } });
    navigate(href.sql(conn, { db, schema }));
  } catch (e) { toastError(e); }
}

async function drop(doc) {
  const { kind, base, info } = doc;
  const { name } = info;
  const ok = await confirmDialog({
    title: t('routines.dropTitle', { name }), message: t('routines.dropMessage'), requireText: name, danger: true, confirmLabel: t('common.drop'),
  });
  if (!ok) return;
  try {
    await api(`${kind}.drop`, { ...base, name, type: info.type, ...(info.signature !== undefined ? { signature: info.signature } : {}), table: info.table || undefined });
    doc.dirty = false;
    toast.success(t('routines.dropped', { name }));
    invalidate(base.conn, base.db);
    navigate(href.db(base.conn, base.db, base.schema));
  } catch (e) { toastError(e); }
}

/* ------------------------------------------------------------------ page */

/**
 * Title, badges and actions.
 * @param {EditedObject} doc
 * @param {{execute: (() => void)|null, bodyFullscreen: (() => void)|null}} actions  null: not offered
 */
function headerContent(doc, { execute, bodyFullscreen }) {
  const { kind, def, info, readOnly } = doc;
  const { conn, db, schema } = doc.base;
  const isFunction = kind === 'routine' && def.type === 'FUNCTION';
  const kindLabel = kind === 'routine' ? (isFunction ? t('routines.type.function') : t('routines.type.procedure')) : t(`routines.kind.${kind}`);
  const kindIcon = { routine: 'function', trigger: 'zap', event: 'calendar' }[kind];
  const button = (ic, label, fn, extra = '', labelClass = '') => h('button', { type: 'button', class: `btn btn-sm ${extra}`, onClick: fn }, icon(ic), h('span', { class: labelClass }, label));
  const copy = () => copyScript(doc);
  const open = () => openInEditor(doc);
  const canDrop = info && !readOnly;
  const more = h('button', { type: 'button', class: 'btn btn-sm btn-icon', 'aria-label': t('common.more') }, icon('ellipsis'));
  bindMenu(more, () => [
    { label: t('routines.copySql'), icon: 'copy', onSelect: copy },
    { label: t('routines.openInEditor'), icon: 'external-link', onSelect: open },
    ...(bodyFullscreen ? [{ label: t('routines.bodyFullscreen'), icon: 'maximize', onSelect: bodyFullscreen }] : []),
    ...(info ? [{ label: t('table.tab.ddl'), icon: 'file-code', onSelect: () => navigate(href.table(conn, db, schema, info.name, 'ddl', { type: kind === 'routine' ? String(info.type).toLowerCase() : kind })) }] : []),
    ...(canDrop ? [{ separator: true }, { label: t('common.drop'), icon: 'trash', danger: true, onSelect: () => drop(doc) }] : []),
  ], { align: 'end' });
  return [
    h('h1', { class: 'flex min-w-0 items-center gap-2 text-[15px] font-semibold' }, icon(kindIcon, 'text-muted'),
      h('span', { class: 'truncate font-mono', dir: 'auto' }, info ? info.name : newLabel(kind, def.type)),
      info ? h('span', { class: 'badge' }, kindLabel) : null,
      doc.dirty ? h('span', { class: 'badge badge-warning' }, t('routines.unsaved')) : null,
      readOnly ? h('span', { class: 'badge' }, icon('lock', 'size-3'), t('routines.readOnly')) : null),
    h('div', { class: 'flex-1' }),
    execute ? button('play', isFunction ? t('routines.execute') : t('routines.call'), execute, '', 'max-md:sr-only') : null,
    button('copy', t('routines.copySql'), copy, 'max-lg:hidden'),
    button('external-link', t('routines.openInEditor'), open, 'max-lg:hidden'),
    canDrop ? button('trash', t('common.drop'), () => drop(doc), 'btn-ghost text-danger max-lg:hidden') : null,
    more,
    readOnly ? null : h('button', { type: 'button', class: 'btn btn-primary btn-sm', onClick: () => save(doc), 'aria-keyshortcuts': 'Control+S Meta+S' }, icon('save'), t('common.save')),
  ];
}

/**
 * The body in the SQL editor, which can move into a full-screen sheet (phones).
 * @returns {{pane: HTMLElement, fullscreen: () => void}}
 */
function createBodyPane(editor, helpText) {
  const host = h('div', { class: 'flex min-h-0 flex-1 flex-col' }, editor.el);
  function fullscreen() {
    const holder = h('div', { class: 'flex h-[calc(100dvh-8rem)] min-h-0 flex-col sm:h-[70dvh]' });
    holder.appendChild(editor.el);
    const m = openModal({ title: t('routines.body'), size: 'full', body: holder, actions: [h('button', { type: 'button', class: 'btn btn-primary', onClick: () => m.close() }, t('common.close'))] });
    editor.refresh();
    editor.focus();
    m.closed.then(() => { host.appendChild(editor.el); editor.refresh(); });
  }
  const pane = h('div', { class: 'flex min-h-[55dvh] flex-1 flex-col lg:min-h-0' },
    h('div', { class: 'flex items-center gap-2 border-b border-border bg-surface-2/60 px-3 py-1.5' },
      h('span', { class: 'text-xs font-semibold text-muted' }, t('routines.body')),
      h('span', { class: 'min-w-0 flex-1 truncate text-xs text-subtle' }, helpText),
      h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon', 'aria-label': t('routines.bodyFullscreen'), title: t('routines.bodyFullscreen'), onClick: fullscreen }, icon('maximize'))),
    host);
  return { pane, fullscreen };
}

export default {
  title: (ctx) => ctx.object || newLabel(ctx.kind, ctx.params?.new || ctx.params?.type),

  async render(el, ctx) {
    this.destroy();
    const myGen = gen;
    const { conn, db, schema, caps, kind } = ctx;
    const readOnly = !!ctx.readOnly;
    const root = h('div', { class: 'flex min-h-0 flex-1 flex-col' }, skeleton({ rows: 8 }));
    el.replaceChildren(root);
    const capKey = { routine: 'routines', trigger: 'triggers', event: 'events' }[kind];
    if (!caps[capKey]) { root.replaceChildren(errorState(new Error(t('routines.unsupported')))); return; }

    let loaded;
    try {
      loaded = await load(ctx);
    } catch (e) {
      if (myGen !== gen) return;
      root.replaceChildren(errorState(e, { onRetry: () => this.render(el, ctx) }));
      return;
    }
    if (myGen !== gen) return;
    const { driver, currentUser, types, objects, info } = loaded;
    const base = { conn, db, schema };
    const def = info ? structuredClone(info) : blankDef(kind, driver, ctx);
    delete def.sql;
    /** @type {EditedObject} */
    const doc = { kind, driver, base, def, info, readOnly, dirty: false };
    const quote = driver === 'mysql' ? '`' : '"';

    const header = h('div', { class: 'flex flex-wrap items-center gap-2 border-b border-border bg-surface px-3 py-2 sm:px-4' });
    const drawHeader = () => setChildren(header, ...headerContent(doc, { execute: canExecute ? executor.open : null, bodyFullscreen: hasBody(kind, driver) ? body.fullscreen : null }));
    let shownType = def.type;
    const markDirty = () => {
      if (doc.dirty && def.type === shownType) return;
      doc.dirty = true;
      shownType = def.type;
      drawHeader();
    };
    setLeaveGuard(el, {
      dirty: () => doc.dirty,
      confirm: () => confirmDialog({ title: t('routines.discardTitle'), message: t('routines.discardMessage'), danger: true, confirmLabel: t('routines.discard') }),
    });

    const executor = createExecutor({ base, info, driver, quote, isDirty: () => doc.dirty });
    const canExecute = kind === 'routine' && !!info && (!readOnly || info.type === 'FUNCTION');

    const editor = createSqlEditor({
      value: def.body || '',
      quote,
      dialect: driver,
      ariaLabel: t('routines.body'),
      placeholder: t('routines.bodyPlaceholder'),
      className: 'min-h-0 flex-1',
      onChange: (v) => { def.body = v; markDirty(); },
      onFormat: async (sql) => (await api('sql.format', { sql, driver })).sql,
      onRun: () => { if (canExecute) executor.open(); },
    });
    if (readOnly) editor.textarea.readOnly = true;
    cleanup.push(() => editor.destroy());
    getCompletions(conn, db, schema).then((c) => editor.setCompletions({ ...c, scopes: [db, schema].filter(Boolean) })).catch(() => {});

    const form = createRoutineForm({ kind, driver, base, def, info, types, objects, currentUser, readOnly, onChange: markDirty });
    const body = createBodyPane(editor, kind === 'trigger' && driver === 'sqlite' ? t('routines.bodyHelpSqlite') : driver === 'pgsql' ? t('routines.bodyHelpPg') : t('routines.bodyHelp'));
    let bodyPane = body.pane;
    if (!hasBody(kind, driver)) {
      bodyPane = h('div', { class: 'flex min-h-0 flex-1 flex-col p-4' }, callout('info', t('routines.trigger.pgBody')));
      editor.el.hidden = true;
    }

    // keyboard: Ctrl/Cmd+S saves, also from the full-screen body, but not behind another dialog
    const otherDialog = () => [...document.querySelectorAll('dialog[open]')].some((d) => !d.contains(editor.el));
    cleanup.push(on(window, 'keydown', (e) => {
      if ((e.ctrlKey || e.metaKey) && !e.shiftKey && !e.altKey && (e.key === 's' || e.key === 'S') && !readOnly) {
        e.preventDefault();
        if (!otherDialog()) save(doc);
      }
    }));

    root.replaceChildren(header, h('div', { class: 'flex min-h-0 flex-1 flex-col overflow-auto lg:flex-row lg:overflow-hidden' },
      h('div', { class: 'min-h-0 overflow-auto border-border p-3 sm:p-4 lg:w-[30rem] lg:shrink-0 lg:border-e xl:w-[34rem]' }, form.el),
      h('div', { class: 'flex min-h-0 min-w-0 flex-1 flex-col' }, bodyPane, executor.box)));
    drawHeader();
    form.draw();
    if (!info) form.focus();
    if (isMobile()) editor.refresh();
  },

  destroy() {
    gen++;
    cleanup.forEach((f) => { try { f(); } catch { /* ignore */ } });
    cleanup = [];
  },
};
