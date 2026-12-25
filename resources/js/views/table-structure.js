/**
 * Table structure editor: columns (edit / drop / move, inline "add column" rows), indexes,
 * foreign keys (+ incoming references), triggers with DDL viewer and table options. Every
 * change is staged in a pending AlterSpec; "Review & apply" previews it through
 * table.alter {preview:true}, shows the generated SQL and executes it on confirm.
 */
import { h, isMobile, setChildren } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { confirmDialog, viewerDialog } from '../ui/modal.js';
import { toast, toastError } from '../ui/toast.js';
import { skeleton, errorState, callout, refreshButton } from '../ui/feedback.js';
import { t, plural, fmtNumber } from '../i18n/index.js';
import { api } from '../api.js';
import { href, setLeaveGuard } from '../router.js';
import { getTableInfo, getObjects, invalidate } from '../data.js';
import {
  loadMeta, colToDef, openColumnDialog, createColumnRows, openIndexDialog, openFkDialog, previewAndAlter,
} from './_table-editor.js';
import { createStructureChanges } from './_structure-changes.js';
import { columnsTable, indexesTable, foreignKeysTable, triggersTable, referencesList } from './_structure-tables.js';


const addButton = (label, onClick, extra = '') => h('button', { type: 'button', class: `btn btn-sm ${extra}`, onClick }, icon('plus'), h('span', {}, label));
const card = (...body) => h('div', { class: 'card overflow-hidden' }, ...body);

/** Section with a heading and an optional item count. */
function createSection(id, title, { count = null, actions = null }, ...body) {
  const counter = count !== null ? h('span', { class: 'text-xs font-normal text-muted' }, fmtNumber(count)) : null;
  const heading = h('h2', { id, tabindex: '-1', class: 'me-auto flex items-center gap-2 text-[15px] font-semibold' }, title, counter);
  const el = h('section', { class: 'space-y-2', 'aria-labelledby': id },
    h('div', { class: 'flex flex-wrap items-center gap-2' },
      heading,
      actions),
    ...body);
  return { el, focus: () => heading.focus(), setCount(n) { counter.textContent = fmtNumber(n); } };
}

/** Editable table options (engine, collation, comment, auto-increment) of this engine. */
function optionsForm({ info, meta, changes, onChange }) {
  const P = meta.prof;
  const o = info.options || {};
  const fields = [];
  const setOpt = (key, value, original) => {
    if (String(value ?? '') === String(original ?? '')) delete changes.options[key];
    else changes.options[key] = key === 'auto_increment' ? (value === '' ? null : Number(value)) : value;
    onChange();
  };
  const fieldBox = (id, label, control, help) => h('div', {}, h('label', { class: 'label', for: id }, label), control, help ? h('p', { class: 'help' }, help) : null);
  if (P.engine && meta.engines.length) {
    const sel = h('select', { id: 'st-engine', class: 'select', onChange: () => setOpt('engine', sel.value, o.engine) },
      [...new Set([o.engine, ...meta.engines].filter(Boolean))].map((e) => h('option', { value: e, selected: e === (changes.options.engine ?? o.engine) }, e)));
    fields.push(fieldBox('st-engine', t('structure.opt.engine'), sel));
  }
  if (P.tableCollation && meta.collations.length) {
    const sel = h('select', { id: 'st-coll', class: 'select', onChange: () => setOpt('collation', sel.value, o.collation) },
      [...new Set([o.collation, ...meta.collations].filter(Boolean))].map((c) => h('option', { value: c, selected: c === (changes.options.collation ?? o.collation) }, c)));
    fields.push(fieldBox('st-coll', t('structure.opt.collation'), sel, t('structure.opt.collationHelp')));
  }
  if (P.comments) {
    const inp = h('input', { id: 'st-comment', class: 'input', dir: 'auto', value: changes.options.comment ?? o.comment ?? '', onInput: () => setOpt('comment', inp.value, o.comment ?? '') });
    fields.push(fieldBox('st-comment', t('structure.opt.comment'), inp));
  }
  if (P.autoIncrement && info.columns.some((c) => c.auto_increment)) {
    const inp = h('input', { id: 'st-ai', class: 'input tabular-nums', type: 'number', min: '1', inputmode: 'numeric', value: changes.options.auto_increment ?? o.auto_increment ?? '', onInput: () => setOpt('auto_increment', inp.value, o.auto_increment ?? '') });
    fields.push(fieldBox('st-ai', t('structure.opt.autoIncrement'), inp, t('structure.opt.autoIncrementHelp')));
  }
  return fields.length
    ? h('div', { class: 'card grid gap-4 p-4 sm:grid-cols-2' }, fields)
    : h('p', { class: 'text-[13px] text-muted' }, t('structure.opt.none'));
}

async function showTriggerDdl({ conn, db, schema, table }, tr) {
  let sql;
  try {
    sql = (await api('table.ddl', { conn, db, schema, table: tr.name, type: 'trigger' })).sql;
  } catch {
    sql = `CREATE TRIGGER ${tr.name} ${tr.timing || ''} ${tr.event || ''} ON ${table}\nFOR EACH ROW\n${tr.statement || ''}`;
  }
  viewerDialog({ title: t('structure.trg.ddlFor', { name: tr.name }), text: sql, language: 'sql' });
}

/** Sticky bar with the number of staged changes (expandable list), discard and apply. */
function createPendingBar({ changes, onDiscard, onApply }) {
  const el = h('div', { 'data-toast-avoid': true, class: 'sticky bottom-0 z-10 border-t border-border bg-surface px-3 py-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] sm:px-4', role: 'region', 'aria-label': t('structure.pending.label'), hidden: true });
  let listOpen = false;
  function draw() {
    const list = changes.list();
    el.hidden = !list.length;
    if (!list.length) { el.replaceChildren(); return; }
    const toggle = h('button', { type: 'button', class: 'btn btn-ghost btn-sm', 'aria-expanded': String(listOpen), 'aria-controls': 'st-pending-list', onClick: () => { listOpen = !listOpen; draw(); } },
      icon(listOpen ? 'chevron-down' : 'chevron-up'), h('span', { class: 'font-medium text-fg' }, plural('structure.pending.count', list.length)));
    setChildren(el, // skips the null list while collapsed
      listOpen ? h('ul', { id: 'st-pending-list', class: 'mb-2 max-h-40 space-y-0.5 overflow-auto text-[12.5px]' }, list.map(([ic, text]) => h('li', { class: 'flex items-center gap-2', dir: 'auto' }, icon(ic, 'size-3.5 text-muted'), text))) : null,
      h('div', { class: 'flex flex-wrap items-center gap-2' },
        toggle,
        h('div', { class: 'flex-1' }),
        h('button', { type: 'button', class: 'btn btn-sm', onClick: onDiscard }, icon('x'), t('structure.pending.discard')),
        h('button', { type: 'button', class: 'btn btn-primary btn-sm', onClick: onApply }, icon('play'), t('structure.pending.apply'))));
  }
  return { el, draw };
}

export default {
  title: (ctx) => t('table.title.structure', { table: ctx.table }),

  async render(el, ctx) {
    const { conn, db, schema, table, caps } = ctx;
    const scroller = h('div', { class: 'min-h-0 flex-1 overflow-auto' }, skeleton({ rows: 10 }));
    el.replaceChildren(scroller);

    let meta;
    let info;
    try {
      [meta, info] = await Promise.all([loadMeta(conn, caps), getTableInfo(conn, db, schema, table, true)]);
    } catch (e) {
      scroller.replaceChildren(errorState(e, { onRetry: () => this.render(el, ctx) }));
      return;
    }
    const P = meta.prof;
    const isView = info.type === 'view';
    const ro = !!ctx.readOnly; // read-only connection: structure is shown but not editable
    const editable = !isView && !ro;

    const changes = createStructureChanges(P, () => addRows.getDefs());
    setLeaveGuard(el, { dirty: () => changes.count() > 0, confirm: confirmDiscard });

    const positionOptions = () => [
      { value: '', label: t('structure.pos.end') },
      { value: 'first', label: t('structure.pos.first') },
      ...info.columns.filter((c) => !changes.drop.has(c.name)).map((c) => ({ value: `after:${c.name}`, label: t('structure.pos.after', { name: changes.nameOf(c) }) })),
    ];
    const addRows = createColumnRows({
      meta, mode: 'add',
      existingNames: () => info.columns.map(changes.nameOf),
      positionOptions: P.positions ? positionOptions : undefined,
      onChange: () => { syncAddRows(); settle(); drawKeys(); bar.draw(); },
    });
    const addRowsBox = h('div', { class: 'border-t border-border px-2 py-1' }, addRows.el);
    const syncAddRows = () => addRowsBox.classList.toggle('hidden', !addRows.count());
    syncAddRows();

    // ----- page: sections redraw their own bodies
    const colsBody = h('div');
    const idxBody = h('div');
    const fkBody = h('div');
    const trigBody = h('div');
    const refBody = h('div');
    const optBody = h('div');
    const bar = createPendingBar({ changes, onDiscard: () => discard(), onApply: () => apply() });

    const columnsSection = createSection('st-cols', t('structure.columns'), {
      count: info.columns.length,
      actions: h('div', { class: 'flex gap-1.5' },
        editable ? addButton(t('structure.col.add'), addColumn, 'btn-primary') : null,
        refreshButton(() => reload())),
    }, card(colsBody, addRowsBox));
    const indexSection = createSection('st-idx', t('structure.indexes'), {
      count: info.indexes.length,
      actions: editable ? addButton(t('structure.idx.add'), () => addIndex()) : null,
    }, card(idxBody));
    const fkSection = P.fks && !isView ? createSection('st-fk', t('structure.fks'), {
      count: info.foreign_keys.length,
      actions: ro ? null : addButton(t('structure.fk.add'), () => addFk()),
    }, card(fkBody)) : null;
    const refSection = (info.referenced_by || []).length
      ? createSection('st-ref', t('structure.referencedBy'), { count: info.referenced_by.length }, card(refBody)) : null;
    const triggerSection = caps.triggers !== false && !isView ? createSection('st-trg', t('structure.triggers'), {
      count: (info.triggers || []).length,
      actions: ro ? null : h('a', { class: 'btn btn-sm', href: href.dbObject(conn, db, schema, 'trigger', null, { new: 1, table }) }, icon('plus'), t('routines.newTrigger')),
    }, card(trigBody)) : null;
    const optionsSection = isView ? null : createSection('st-opt', t('structure.options'), {}, optBody);

    scroller.replaceChildren(
      h('div', { class: 'w-full space-y-6 p-3 sm:p-4' },
        isView ? callout('info', t('structure.viewReadonly')) : ro ? callout('info', t('readonly.badgeTitle')) : null,
        [columnsSection, indexSection, fkSection, refSection, triggerSection, optionsSection].map((s) => s?.el)),
      bar.el);
    redraw();
    drawFixedParts();

    // ----- drawing
    /** Staged keys and positions follow the staged columns. */
    function settle() {
      const lost = changes.settle(info.columns, table);
      if (lost.length) toast.info(t('structure.keysRemoved', { names: lost.map((x) => x.name || x.columns.join(', ')).join(', ') }));
    }

    function drawKeys() {
      const o = { ctx, info, P, changes, editable, redraw };
      idxBody.replaceChildren(indexesTable(o));
      if (fkSection) fkBody.replaceChildren(foreignKeysTable(o));
    }

    /** What staged changes affect. */
    function redraw() {
      settle();
      columnsSection.setCount(info.columns.length);
      indexSection.setCount(info.indexes.length);
      fkSection?.setCount(info.foreign_keys.length);
      triggerSection?.setCount((info.triggers || []).length);
      colsBody.replaceChildren(columnsTable({ ctx, info, P, changes, editable, onEdit: editColumn, redraw }));
      addRows.refresh();
      syncAddRows();
      drawKeys();
      bar.draw();
    }

    /** What only a (re)load or discarding everything changes. */
    function drawFixedParts() {
      drawOptions();
      trigBody.replaceChildren(triggersTable({ ctx, triggers: info.triggers || [], onShowDdl: (tr) => showTriggerDdl(ctx, tr) }));
      refBody.replaceChildren(referencesList(ctx, P.driver, info.referenced_by || []));
    }

    function drawOptions() {
      optBody.replaceChildren(optionsForm({ info, meta, changes, onChange: bar.draw }));
      if (ro) optBody.querySelectorAll('input, select, textarea').forEach((x) => { x.disabled = true; });
    }

    // ----- staging changes
    async function addColumn() {
      if (isMobile()) await addRows.addViaDialog();
      else addRows.add();
    }

    async function editColumn(col) {
      const staged = changes.modify.get(col.name);
      const currentName = changes.nameOf(col);
      const res = await openColumnDialog({
        title: t('structure.col.editTitle', { name: col.name }),
        def: staged || colToDef(col),
        meta,
        otherNames: changes.columnNames(info.columns).filter((n) => n !== currentName),
        position: P.positions ? { value: staged?._position || '', options: [{ value: '', label: t('structure.pos.keep') }, ...positionOptions().slice(1).filter((op) => op.value !== `after:${col.name}`)] } : undefined,
      });
      if (!res) return;
      if (!res._position) delete res._position;
      changes.setColumn(col, res);
      redraw();
    }

    async function addIndex() {
      const res = await openIndexDialog({
        meta, table, columns: changes.columnNames(info.columns), hasPrimary: changes.hasPrimary(info.indexes),
        names: [...info.indexes, ...changes.addIndex].map((x) => x.name).filter(Boolean),
      });
      if (!res) return;
      changes.addIndex.push(res);
      redraw();
    }

    async function addFk() {
      let tables = [];
      try {
        const objs = await getObjects(conn, db, schema);
        tables = (objs.tables || []).filter((x) => x.type !== 'view').map((x) => x.name);
      } catch (e) { toastError(e); return; }
      const res = await openFkDialog({
        meta, base: { conn, db, schema }, table, columns: changes.columnNames(info.columns), tables,
        selfColumns: changes.columnNames(info.columns), selfPrimary: info.columns.filter((c) => c.primary).map(changes.nameOf),
        names: [...info.foreign_keys, ...changes.addFk].map((x) => x.name).filter(Boolean),
      });
      if (!res) return;
      changes.addFk.push(res);
      redraw();
    }

    // ----- applying
    function clearChanges() {
      changes.clear();
      addRows.clear();
    }

    function confirmDiscard() {
      return confirmDialog({ title: t('structure.pending.discardTitle'), message: plural('structure.pending.discardMessage', changes.count()), confirmLabel: t('structure.pending.discard'), danger: true });
    }

    async function discard() {
      if (!(await confirmDiscard())) return;
      clearChanges();
      redraw();
      drawOptions();
      keepFocus();
    }

    async function apply() {
      const err = addRows.validate();
      if (err) { toast.error(err); return; }
      try {
        const done = await previewAndAlter({ conn, db, schema, table }, changes.toSpec(), (applied) => {
          if (changes.unstage(applied)) addRows.clear();
          afterApply();
        });
        if (!done) return;
        toast.success(t('structure.applied', { table }));
        clearChanges();
        await afterApply();
      } catch (e) { toastError(e, t('structure.previewFailed')); }
    }

    async function afterApply() {
      invalidate(conn, db);
      await reload();
      keepFocus();
    }

    /** The focused button went away with the pending bar: go on at the columns. */
    function keepFocus() {
      if ([null, document.body].includes(document.activeElement)) columnsSection.focus();
    }

    async function reload() {
      try {
        info = await getTableInfo(conn, db, schema, table, true);
      } catch (e) { toastError(e); return; }
      redraw();
      drawFixedParts();
    }
  },
};
