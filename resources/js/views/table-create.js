/**
 * Create-table view (#/c/{conn}/db/{db}[@schema]/create): table name, inline column editor with
 * primary-key flags, indexes, foreign keys and options; the generated CREATE statement is
 * previewed live (debounced table.create {preview:true}); "Create" executes it and opens the new
 * table's structure tab.
 */
import { h, debounce } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { toast, toastError } from '../ui/toast.js';
import { skeleton, errorState, callout, spinner, readOnlyState } from '../ui/feedback.js';
import { t } from '../i18n/index.js';
import { api } from '../api.js';
import { href, navigate, setLeaveGuard } from '../router.js';
import { confirmDialog } from '../ui/modal.js';
import { getObjects, invalidate } from '../data.js';
import {
  loadMeta, idColumn, toDefinition, createColumnRows, openIndexDialog, openFkDialog, sqlBlock,
} from './_table-editor.js';
import { followColumns } from './_staged-keys.js';

/** Running preview request. */
let abort = null;

const fieldBox = (id, label, control, help) => h('div', {}, h('label', { class: 'label', for: id }, label), control, help ? h('p', { class: 'help' }, help) : null);
const section = (title, actions, ...body) => h('section', { class: 'space-y-2' },
  h('div', { class: 'flex flex-wrap items-center gap-2' }, h('h2', { class: 'me-auto text-[15px] font-semibold' }, title), actions), ...body);
const smallBtn = (ic, label, onClick, extra = '') => h('button', { type: 'button', class: `btn btn-sm ${extra}`, onClick }, icon(ic), label);

/**
 * Fields for the table options of this engine.
 * @param {object} meta  loadMeta()
 * @param {object} caps
 * @param {(key: string, value: string|boolean) => void} set  '' / false = server default
 */
function optionFields(meta, caps, set) {
  const P = meta.prof;
  const fields = [];
  if (P.engine && meta.engines.length) {
    const sel = h('select', { id: 'ct-engine', class: 'select', onChange: () => { set('engine', sel.value); } },
      h('option', { value: '' }, t('createTable.serverDefault')), meta.engines.map((e) => h('option', { value: e }, e)));
    fields.push(fieldBox('ct-engine', t('structure.opt.engine'), sel));
  }
  if (P.tableCollation && meta.collations.length) {
    const sel = h('select', { id: 'ct-coll', class: 'select', onChange: () => { set('collation', sel.value); } },
      h('option', { value: '' }, t('createTable.dbDefault')), meta.collations.map((c) => h('option', { value: c }, c)));
    fields.push(fieldBox('ct-coll', t('structure.opt.collation'), sel));
  }
  if (P.comments) {
    const inp = h('input', { id: 'ct-comment', class: 'input', dir: 'auto', onInput: () => { set('comment', inp.value); } });
    fields.push(fieldBox('ct-comment', t('structure.opt.comment'), inp));
  }
  if (P.sqliteOptions) {
    const cb = (key, label, help) => {
      const c = h('input', { type: 'checkbox', class: 'checkbox', onChange: () => { set(key, c.checked); } });
      return h('div', {}, h('label', { class: 'flex min-h-9 items-center gap-2 text-[13px]' }, c, label), h('p', { class: 'help' }, help));
    };
    fields.push(cb('without_rowid', 'WITHOUT ROWID', t('createTable.withoutRowidHelp')));
    // STRICT tables need SQLite 3.37 (capability strict_tables).
    if (caps.strict_tables !== false) fields.push(cb('strict', 'STRICT', t('createTable.strictHelp')));
  }
  return fields;
}

/** Removable list of staged indexes or foreign keys. */
function keyList(items, emptyText, onRemove, content) {
  if (!items.length) return h('p', { class: 'text-[13px] text-muted' }, emptyText);
  return h('ul', { class: 'card divide-y divide-border' }, items.map((x, i) => h('li', { class: 'flex items-center gap-2 px-3 py-2 text-[13px]' },
    content(x),
    h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon', 'aria-label': t('structure.col.removeNamed', { name: x.name || x.columns.join(', ') }), onClick: () => onRemove(i) }, icon('x')))));
}

export default {
  title: (ctx) => t('createTable.title', { db: ctx.schema ? `${ctx.db}.${ctx.schema}` : ctx.db }),

  async render(el, ctx) {
    const { conn, db, schema, caps } = ctx;
    const scroller = h('div', { class: 'flex min-h-0 flex-1 flex-col overflow-auto' }, skeleton({ rows: 8 }));
    el.replaceChildren(scroller);
    if (ctx.readOnly) { scroller.replaceChildren(readOnlyState()); return; }
    let meta;
    try { meta = await loadMeta(conn, caps); } catch (e) { scroller.replaceChildren(errorState(e, { onRetry: () => this.render(el, ctx) })); return; }
    const P = meta.prof;
    const indexes = [];
    const fks = [];
    const opts = { engine: '', collation: '', comment: '', without_rowid: false, strict: false };

    // ----- table card
    const nameIn = h('input', { id: 'ct-name', class: 'input font-mono', dir: 'auto', autocomplete: 'off', spellcheck: 'false', 'data-autofocus': '', placeholder: t('createTable.namePlaceholder'), onInput: () => { nameIn.removeAttribute('aria-invalid'); changed(); } });

    // ----- columns
    const rows = createColumnRows({ meta, mode: 'create', rows: [idColumn(P)], onChange: () => changed() });
    const addCol = () => { if (window.matchMedia('(max-width: 639.98px)').matches) rows.addViaDialog(); else rows.add(); };

    // ----- indexes & foreign keys
    const idxList = h('div');
    const fkList = h('div');
    const primaryKey = () => rows.getDefs().filter((d) => d._pk && String(d.name || '').trim()).map((d) => d.name.trim());
    const colNames = () => rows.getDefs().map((d) => String(d.name || '').trim()).filter(Boolean);
    function drawLists() {
      const removable = (list) => (i) => { list.splice(i, 1); changed(); };
      idxList.replaceChildren(keyList(indexes, t('structure.idx.none'), removable(indexes), (ix) => [
        h('span', { class: 'badge' }, ix.type || (ix.unique ? 'UNIQUE' : 'INDEX')),
        h('span', { class: 'min-w-0 flex-1 truncate font-mono', dir: 'auto' }, `${ix.name ? `${ix.name} ` : ''}(${ix.columns.join(', ')})`),
      ]));
      fkList.replaceChildren(keyList(fks, t('structure.fk.none'), removable(fks), (fk) => [
        icon('link', 'text-muted'),
        h('span', { class: 'min-w-0 flex-1 truncate font-mono', dir: 'ltr' }, `(${fk.columns.join(', ')}) → ${fk.ref_table} (${fk.ref_columns.join(', ')})`),
      ]));
    }
    async function addIndex() {
      if (!colNames().length) { toast.warning(t('createTable.needColumns')); return; }
      const res = await openIndexDialog({ meta, table: nameIn.value.trim() || 'table', columns: colNames(), hasPrimary: rows.getDefs().some((d) => d._pk) || indexes.some((x) => x.primary), names: indexes.map((x) => x.name).filter(Boolean) });
      if (!res) return;
      indexes.push(res);
      changed();
    }
    async function addFk() {
      if (!colNames().length) { toast.warning(t('createTable.needColumns')); return; }
      let tables = [];
      try { tables = ((await getObjects(conn, db, schema)).tables || []).filter((x) => x.type !== 'view').map((x) => x.name); } catch (e) { toastError(e); return; }
      const res = await openFkDialog({ meta, base: { conn, db, schema }, table: nameIn.value.trim() || 'table', columns: colNames(), tables, selfColumns: colNames(), selfPrimary: primaryKey(), names: fks.map((x) => x.name).filter(Boolean) });
      if (!res) return;
      fks.push(res);
      changed();
    }

    // ----- SQL preview
    const previewBox = h('div', { class: 'min-h-16', 'aria-live': 'polite' });
    const previewStatus = h('span', { class: 'text-xs text-muted' });

    function definition() {
      const defs = rows.getDefs();
      return {
        name: nameIn.value.trim(),
        columns: defs.map((d) => toDefinition(d, P)),
        primary_key: primaryKey(),
        indexes,
        foreign_keys: fks,
        options: Object.fromEntries(Object.entries(opts).filter(([, value]) => value)), // the rest: server default
      };
    }

    async function preview() {
      if (!scroller.isConnected) return; // the view was left during the delay
      abort?.abort();
      const def = definition();
      if (!def.name || !def.columns.length || def.columns.some((c) => !c.name || !c.type)) {
        previewStatus.textContent = '';
        previewBox.replaceChildren(h('p', { class: 'text-[13px] text-muted' }, t('createTable.previewHint')));
        return;
      }
      abort = new AbortController();
      const my = abort;
      previewStatus.replaceChildren(spinner({ size: 'size-3.5' }));
      try {
        const res = await api('table.create', { conn, db, schema, definition: def, preview: true }, { signal: my.signal });
        if (my !== abort) return;
        previewBox.replaceChildren(sqlBlock(res.sql || [], 'max-h-[50dvh]'));
        previewStatus.textContent = '';
      } catch (e) {
        if (e.code === 'aborted' || my !== abort) return;
        previewStatus.textContent = '';
        previewBox.replaceChildren(callout('danger', e.message));
      }
    }
    const debouncedPreview = debounce(preview, 400);
    /** Staged keys follow renamed and removed columns, and the name of the table. */
    function changed() {
      const columns = rows.getDefs().map((d) => ({ id: d._key, name: String(d.name || '').trim() }));
      const lost = [indexes, fks].flatMap((keys) => followColumns(keys, columns, nameIn.value.trim() || 'table'));
      if (lost.length) toast.info(t('structure.keysRemoved', { names: lost.map((x) => x.name || x.columns.join(', ')).join(', ') }));
      drawLists();
      debouncedPreview();
    }

    // ----- create
    const createBtn = h('button', { type: 'button', class: 'btn btn-primary', onClick: () => create() }, icon('check'), t('createTable.create'));
    async function create() {
      const def = definition();
      let err = null;
      if (!def.name) { err = t('createTable.err.name'); nameIn.setAttribute('aria-invalid', 'true'); nameIn.focus(); }
      else if (!def.columns.length) err = t('createTable.needColumns');
      else err = rows.validate();
      if (err) { toast.error(err, { timeout: 8000 }); return; } // the field is marked, too
      createBtn.disabled = true;
      try {
        await api('table.create', { conn, db, schema, definition: def });
        untouched = entered();
        toast.success(t('createTable.created', { name: def.name }));
        invalidate(conn, db);
        navigate(href.table(conn, db, schema, def.name, 'structure'));
      } catch (e) {
        toastError(e, t('createTable.failed'));
        createBtn.disabled = false;
      }
    }

    scroller.replaceChildren(
      h('div', { class: 'w-full flex-[1_0_auto] space-y-6 p-3 sm:p-6' },
        h('div', { class: 'flex flex-wrap items-center gap-2' },
          h('h1', { class: 'page-title min-w-0 flex items-center gap-2.5' }, icon('table', 'size-5 text-muted'),
            h('span', { class: 'truncate' }, t('createTable.heading')),
            h('span', { class: 'truncate text-[14px] font-normal text-muted', dir: 'auto' }, schema ? `${db}.${schema}` : db))),
        h('div', { class: 'card grid gap-4 p-4 sm:grid-cols-2' },
          fieldBox('ct-name', t('createTable.name'), nameIn),
          optionFields(meta, caps, (key, value) => { opts[key] = value; changed(); })),
        section(t('structure.columns'), smallBtn('plus', t('structure.col.add'), addCol, 'btn-primary'),
          h('div', { class: 'card overflow-hidden px-2 py-1' }, rows.el),
          h('p', { class: 'help max-sm:hidden' }, t('createTable.columnsHelp')),
          h('p', { class: 'help sm:hidden' }, t('createTable.columnsHelpPhone'))),
        section(t('structure.indexes'), smallBtn('plus', t('structure.idx.add'), addIndex), idxList),
        P.fks ? section(t('structure.fks'), smallBtn('plus', t('structure.fk.add'), addFk), fkList) : null,
        section(t('createTable.preview'), previewStatus, previewBox)),
      h('div', { 'data-toast-avoid': true, class: 'sticky bottom-0 z-10 flex items-center justify-end gap-2 border-t border-border bg-surface px-3 py-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] sm:px-6' },
        h('a', { class: 'btn', href: href.db(conn, db, schema) }, t('common.cancel')),
        createBtn));
    drawLists();
    preview();
    nameIn.focus();

    const entered = () => JSON.stringify([nameIn.value.trim(), rows.getDefs(), indexes, fks, opts]);
    let untouched = entered();
    setLeaveGuard(el, {
      dirty: () => entered() !== untouched,
      confirm: () => confirmDialog({ title: t('routines.discardTitle'), message: t('createTable.leaveMessage'), confirmLabel: t('routines.discard'), danger: true }),
    });
  },

  destroy() {
    abort?.abort();
    abort = null;
  },
};
