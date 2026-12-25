/**
 * Table operations: rename, copy (structure / structure + data, optional target database or
 * schema), move, maintenance (optimize / analyze / check / repair / vacuum per
 * driver, results in a grid), comment / engine / collation (table.alter options with SQL
 * review) and the danger zone (empty / truncate / drop with typed confirmation).
 */
import { h } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { confirmDialog } from '../ui/modal.js';
import { toast, toastError } from '../ui/toast.js';
import { skeleton, errorState, callout } from '../ui/feedback.js';
import { createDataGrid } from '../ui/datagrid.js';
import { t, plural } from '../i18n/index.js';
import { api } from '../api.js';
import { href, navigate } from '../router.js';
import { getTableInfo, getDatabases, getSchemas, invalidate } from '../data.js';
import { loadMeta, previewAndAlter } from './_table-editor.js';

const MAINTENANCE = {
  mysql: ['optimize', 'analyze', 'check', 'repair'],
  pgsql: ['vacuum', 'analyze', 'optimize'],
  sqlite: ['analyze', 'check', 'optimize', 'vacuum'],
  sqlsrv: ['analyze', 'optimize', 'check'],
};

let grid = null;

/* ------------------------------------------------------------------ building blocks */

const card = (id, title, desc, ...body) => h('section', { class: 'card space-y-3 p-4', 'aria-labelledby': id },
  h('div', {}, h('h2', { id, class: 'text-[15px] font-semibold' }, title), desc ? h('p', { class: 'mt-0.5 text-[13px] text-muted' }, desc) : null),
  ...body);
const fieldBox = (id, label, control, help) => h('div', { class: 'min-w-0' }, h('label', { class: 'label', for: id }, label), control, help ? h('p', { class: 'help' }, help) : null);
const nameInput = (id, value) => h('input', { id, class: 'input font-mono', value, dir: 'auto', autocomplete: 'off', spellcheck: 'false' });
const inlineForm = (field, button) => h('div', { class: 'flex flex-col gap-2 sm:flex-row sm:items-end' }, h('div', { class: 'flex-1' }, field), button);
/** Address of the table for the API. */
const addressOf = ({ conn, db, schema, table }) => ({ conn, db, schema, table });

/** Button that is disabled while its action runs. */
function actionButton(ic, label, run, { className = 'btn btn-primary', title } = {}) {
  const b = h('button', {
    type: 'button', class: className, title,
    onClick: async () => { b.disabled = true; try { await run(); } finally { if (b.isConnected) b.disabled = false; } },
  }, icon(ic), label);
  return b;
}

/**
 * Where a table can be copied / moved to: other databases (MySQL) or schemas of this database
 * (PostgreSQL, SQL Server).
 */
async function loadTargets({ conn, db, schema, caps }, driver) {
  let names = [];
  let kind = null;
  try {
    if (caps.schemas) { names = await getSchemas(conn, db); kind = 'schema'; }
    else if (driver === 'mysql') { names = (await getDatabases(conn)).map((d) => d.name).filter((n) => !/^(information_schema|performance_schema|mysql|sys)$/i.test(n)); kind = 'db'; }
  } catch { names = []; }
  const current = kind === 'schema' ? (schema || '') : db;
  return {
    current,
    count: names.length,
    label: () => t(kind === 'schema' ? 'ops.targetSchema' : 'ops.targetDb'),
    select: (id) => h('select', { id, class: 'select' }, [...new Set([current, ...names])].filter((x) => x !== undefined).map((n) => h('option', { value: n, selected: n === current }, n || t('ops.defaultSchema')))),
    /** Structure tab of a table in the target. */
    href: (target, name) => (kind === 'schema' ? href.table(conn, db, target || undefined, name, 'structure') : href.table(conn, target || db, schema, name, 'structure')),
  };
}

/* ------------------------------------------------------------------ sections */

function renameSection(ctx) {
  const { conn, db, schema, table } = ctx;
  const inp = nameInput('ops-rename', table);
  const b = actionButton('pencil', t('ops.rename.submit'), async () => {
    const nn = inp.value.trim();
    if (!nn || nn === table) { inp.focus(); return; }
    try {
      await api('table.rename', { ...addressOf(ctx), new_name: nn });
      toast.success(t('ops.rename.done', { name: nn }));
      invalidate(conn, db);
      navigate(href.table(conn, db, schema, nn, 'ops'));
    } catch (e) { toastError(e); }
  });
  inp.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); b.click(); } });
  return card('ops-h-rename', t('ops.rename.title'), null, inlineForm(fieldBox('ops-rename', t('ops.rename.newName'), inp), b));
}

function copySection(ctx, targets) {
  const { conn, table } = ctx;
  const inp = nameInput('ops-copy-name', `${table}_copy`);
  const tgt = targets.count ? targets.select('ops-copy-target') : null;
  const modeName = `ops-copy-mode-${Date.now()}`;
  const radio = (value, label, checked) => h('label', { class: 'flex min-h-9 items-center gap-2 text-[13px]' }, h('input', { type: 'radio', class: 'checkbox', name: modeName, value, checked }), label);
  const modes = h('div', { class: 'flex flex-wrap gap-x-5', role: 'radiogroup', 'aria-label': t('ops.copy.mode') }, radio('structure', t('ops.copy.structure'), false), radio('data', t('ops.copy.structureData'), true));
  const b = actionButton('copy', t('ops.copy.submit'), async () => {
    const nn = inp.value.trim();
    const target = tgt ? tgt.value : targets.current;
    if (!nn || (nn === table && target === targets.current)) { inp.focus(); toast.warning(t('ops.copy.sameName')); return; }
    const withData = modes.querySelector('input:checked')?.value === 'data';
    const params = { ...addressOf(ctx), new_name: nn, with_data: withData, target_db: tgt && target !== targets.current ? target : undefined };
    try {
      const { skipped } = await api('table.copy', { ...params, preview: true });
      if (skipped.length) {
        const list = skipped.map((s) => `${s.type} ${s.name}`).join(', ');
        if (!await confirmDialog({ title: t('ops.copy.title'), message: t('dbOps.copy.willSkip', { list }), confirmLabel: t('ops.copy.submit') })) return;
      }
      await api('table.copy', params);
      invalidate(conn);
      toast.success(t('ops.copy.done', { name: nn }), { action: { label: t('ops.open'), onClick: () => navigate(targets.href(target, nn)) } });
    } catch (e) { toastError(e); }
  });
  return card('ops-h-copy', t('ops.copy.title'), t('ops.copy.desc'),
    h('div', { class: 'grid gap-3 sm:grid-cols-2' }, fieldBox('ops-copy-name', t('ops.copy.newName'), inp), tgt ? fieldBox('ops-copy-target', targets.label(), tgt) : null),
    modes, h('div', { class: 'flex justify-end' }, b));
}

function moveSection(ctx, targets) {
  const { conn, table } = ctx;
  const tgt = targets.select('ops-move-target');
  const b = actionButton('arrow-right', t('ops.move.submit'), async () => {
    const target = tgt.value;
    if (target === targets.current) { toast.warning(t('ops.move.sameTarget')); return; }
    const ok = await confirmDialog({ title: t('ops.move.confirmTitle', { name: table, target }), message: t('ops.move.confirmMessage'), confirmLabel: t('ops.move.submit'), danger: true });
    if (!ok) return;
    try {
      await api('table.move', { ...addressOf(ctx), target_db: target });
      invalidate(conn);
      toast.success(t('ops.move.done', { name: table, target }));
      navigate(targets.href(target, table));
    } catch (e) { toastError(e); }
  }, { className: 'btn' });
  return card('ops-h-move', t('ops.move.title'), t('ops.move.desc'), inlineForm(fieldBox('ops-move-target', targets.label(), tgt), b));
}

/**
 * Comment / engine / collation via table.alter; null when this engine has none of them.
 * @param {object} ctx
 * @param {object} meta  loadMeta()
 * @param {object} saved  options of the table; updated after a successful change
 */
function optionsSection(ctx, meta, saved) {
  const P = meta.prof;
  const controls = {};
  const fields = [];
  const choice = (key, id, label, values, help) => {
    controls[key] = h('select', { id, class: 'select' }, [...new Set([saved[key], ...values].filter(Boolean))].map((v) => h('option', { value: v, selected: v === saved[key] }, v)));
    fields.push(fieldBox(id, label, controls[key], help));
  };
  if (P.comments) {
    controls.comment = h('input', { id: 'ops-comment', class: 'input', dir: 'auto', value: saved.comment ?? '' });
    fields.push(fieldBox('ops-comment', t('structure.opt.comment'), controls.comment));
  }
  if (P.engine && meta.engines.length) choice('engine', 'ops-engine', t('structure.opt.engine'), meta.engines);
  if (P.tableCollation && meta.collations.length) choice('collation', 'ops-coll', t('structure.opt.collation'), meta.collations, t('structure.opt.collationHelp'));
  if (!fields.length) return null;

  const b = actionButton('save', t('ops.options.submit'), async () => {
    const options = {};
    for (const [k, control] of Object.entries(controls)) if (control.value !== String(saved[k] ?? '')) options[k] = control.value;
    if (!Object.keys(options).length) { toast.info(t('ops.options.unchanged')); return; }
    try {
      if (await previewAndAlter(addressOf(ctx), { options })) {
        toast.success(t('structure.applied', { table: ctx.table }));
        invalidate(ctx.conn, ctx.db);
        Object.assign(saved, options);
      }
    } catch (e) { toastError(e, t('structure.previewFailed')); }
  });
  return card('ops-h-opt', t('ops.options.title'), null, h('div', { class: 'grid gap-3 sm:grid-cols-2' }, fields), h('div', { class: 'flex justify-end' }, b));
}

function maintenanceSection(ctx, driver) {
  const { conn, db, schema, table } = ctx;
  const icons = { check: 'circle-check', repair: 'wrench', analyze: 'gauge' };
  const result = h('div', { hidden: true });
  const run = async (op) => {
    try {
      const res = await api('table.maintenance', { conn, db, schema, tables: [table], op });
      grid?.destroy?.();
      grid = createDataGrid({ columns: (res.columns || []).map((c) => (typeof c === 'string' ? { name: c } : c)), rows: res.rows || [], selectable: false, ariaLabel: t('ops.maint.result', { op }), className: 'h-48 overflow-hidden rounded-lg border border-border' });
      result.replaceChildren(h('h3', { class: 'mb-1.5 text-[12.5px] font-medium text-muted' }, t('ops.maint.result', { op: t(`ops.maint.${op}`) })), grid.el);
      result.hidden = false;
      invalidate(conn, db);
    } catch (e) { toastError(e); }
  };
  // Read-only connections: only the non-modifying CHECK (the server refuses the others).
  const buttons = MAINTENANCE[driver].filter((op) => !ctx.readOnly || op === 'check')
    .map((op) => actionButton(icons[op] || 'sparkles', t(`ops.maint.${op}`), () => run(op), { className: 'btn', title: t(`ops.maint.help.${op}`) }));
  return card('ops-h-maint', t('ops.maint.title'), t(`ops.maint.desc.${driver}`), h('div', { class: 'flex flex-wrap gap-2' }, buttons), result);
}

/** Empty / truncate / drop, confirmed by typing the table name. */
function dangerSection({ conn, db, schema, table }) {
  const row = (title, desc, label, ic, onClick) => h('div', { class: 'flex flex-col gap-2 py-3 first:pt-0 last:pb-0 sm:flex-row sm:items-center' },
    h('div', { class: 'min-w-0 flex-1' }, h('div', { class: 'text-[13.5px] font-medium' }, title), h('p', { class: 'text-[12.5px] text-muted' }, desc)),
    h('button', { type: 'button', class: 'btn btn-danger shrink-0', onClick }, icon(ic), label));
  const run = async (action, kind) => {
    const ok = await confirmDialog({
      title: t(`ops.danger.${kind}.confirmTitle`, { name: table }),
      message: t(`ops.danger.${kind}.confirmMessage`),
      requireText: table, danger: true, confirmLabel: t(`ops.danger.${kind}.submit`),
    });
    if (!ok) return;
    try {
      const res = await api(action, { conn, db, schema, tables: [table] });
      invalidate(conn, db);
      if (kind === 'drop') {
        toast.success(t('ops.danger.drop.done', { name: table }));
        navigate(href.db(conn, db, schema));
      } else {
        toast.success(kind === 'empty' && typeof res?.affected === 'number' ? plural('ops.danger.empty.done', res.affected) : t('ops.danger.truncate.done', { name: table }));
      }
    } catch (e) { toastError(e); }
  };
  return h('section', { class: 'card space-y-3 border-danger/40 p-4', 'aria-labelledby': 'ops-h-danger' },
    h('h2', { id: 'ops-h-danger', class: 'flex items-center gap-2 text-[15px] font-semibold text-danger' }, icon('warning'), t('ops.danger.title')),
    h('div', { class: 'divide-y divide-border' },
      row(t('ops.danger.empty.title'), t('ops.danger.empty.desc'), t('ops.danger.empty.submit'), 'eraser', () => run('table.empty', 'empty')),
      row(t('ops.danger.truncate.title'), t('ops.danger.truncate.desc'), t('ops.danger.truncate.submit'), 'scroll', () => run('table.truncate', 'truncate')),
      row(t('ops.danger.drop.title'), t('ops.danger.drop.desc'), t('ops.danger.drop.submit'), 'trash', () => run('table.drop', 'drop'))));
}

export default {
  title: (ctx) => t('table.title.ops', { table: ctx.table }),

  async render(el, ctx) {
    const { conn, db, schema, table, caps } = ctx;
    const scroller = h('div', { class: 'min-h-0 flex-1 overflow-auto' }, skeleton({ rows: 8 }));
    el.replaceChildren(scroller);
    let meta;
    let info;
    try {
      [meta, info] = await Promise.all([loadMeta(conn, caps), getTableInfo(conn, db, schema, table, true)]);
    } catch (e) {
      scroller.replaceChildren(errorState(e, { onRetry: () => this.render(el, ctx) }));
      return;
    }
    const { driver } = meta.prof;
    const targets = await loadTargets(ctx, driver);

    const canMaintain = caps.maintenance !== false && MAINTENANCE[driver];
    let sections;
    if (ctx.readOnly) {
      // Rename / copy / move / options / danger zone all modify the database.
      const maintenance = canMaintain && MAINTENANCE[driver].includes('check') ? maintenanceSection(ctx, driver) : null;
      sections = [callout('info', h('span', { class: 'inline-flex items-center gap-1.5' }, icon('lock', 'size-3.5'), t('readonly.badgeTitle'))), maintenance];
    } else {
      sections = [
        caps.rename_table !== false ? renameSection(ctx) : null,
        caps.copy_table !== false ? copySection(ctx, targets) : null,
        caps.copy_table !== false && targets.count > 1 ? moveSection(ctx, targets) : null,
        optionsSection(ctx, meta, info.options || {}),
        canMaintain ? maintenanceSection(ctx, driver) : null,
        dangerSection(ctx),
      ];
    }
    scroller.replaceChildren(h('div', { class: 'mx-auto w-full max-w-4xl space-y-4 p-3 sm:p-4' },
      info.type === 'view' ? callout('info', t('ops.viewNote')) : null,
      sections));
    // ?section=maintenance (links from the Statistics tab's health warnings)
    if (ctx.params?.section === 'maintenance') scroller.querySelector('[aria-labelledby="ops-h-maint"]')?.scrollIntoView({ block: 'start' });
  },

  destroy() {
    grid?.destroy?.();
    grid = null;
  },
};
