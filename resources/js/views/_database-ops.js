/**
 * Database settings: copy, rename (MySQL / MariaDB: move all objects into a new database) and the
 * danger zone (drop).
 * @module views/_database-ops
 */
import { h, cls } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { confirmDialog, openModal } from '../ui/modal.js';
import { toast, toastError } from '../ui/toast.js';
import { callout } from '../ui/feedback.js';
import { t, plural } from '../i18n/index.js';
import { api } from '../api.js';
import { href, navigate } from '../router.js';
import { invalidate } from '../data.js';
import { reviewSqlDialog } from './_table-editor.js';
import { card, fieldError, busy, warnNotes, alterDatabase } from './_database-forms.js';

/** @typedef {import('./_database-forms.js').DatabasePage} DatabasePage */

/** The database and the server's database list have changed. */
function changed(conn, db) {
  invalidate(conn, db);
  invalidate(conn);
}

/** db.copy preview → review → execute; shows the report. Returns the result or null. */
async function copyDatabase(conn, db, target, dropSource) {
  const prev = await api('db.copy', { conn, db, target, drop_source: dropSource, preview: true });
  const notes = warnNotes(prev.warnings);
  if (prev.skipped?.length) notes.push(callout('warning', t('dbOps.copy.willSkip', { list: prev.skipped.map((s) => `${s.type} ${s.name}`).join(', ') })));
  return reviewSqlDialog({
    title: dropSource ? t('dbOps.move.reviewTitle', { db, target }) : t('dbOps.copy.reviewTitle', { db, target }),
    sql: prev.sql, notes, danger: dropSource,
    confirmLabel: dropSource ? t('dbOps.move.submit') : t('dbOps.copy.submit'),
    execute: () => api('db.copy', { conn, db, target, drop_source: dropSource }),
  });
}

/** Objects that could not be copied. `kept`: the source database was not dropped because of them. */
function showSkipped(db, res, kept) {
  if (!res?.skipped?.length) return;
  const list = h('ul', { class: 'divide-y divide-border rounded-lg border border-border text-[13px]' },
    res.skipped.map((s) => h('li', { class: 'px-3 py-2' },
      h('div', { class: 'font-medium' }, h('span', { class: 'badge me-2' }, s.type), h('span', { dir: 'auto' }, s.name)),
      h('div', { class: 'mt-0.5 break-words text-xs text-muted', dir: 'auto' }, s.error))));
  openModal({
    title: t('dbOps.copy.skippedTitle'),
    description: kept ? t('dbOps.move.keptSource', { db }) : plural('dbOps.copy.skippedCount', res.skipped.length),
    size: 'lg', body: list,
    actions: [h('button', { type: 'button', class: 'btn btn-primary', onClick: (e) => e.target.closest('dialog')?.close() }, t('common.close'))],
  });
}

/**
 * One operation: heading, explanation, name input and button.
 * @param {object} o
 * @param {string} o.id
 * @param {string} o.title
 * @param {string} o.desc
 * @param {HTMLElement|null} [o.warning]
 * @param {string} o.label     of the input (screen readers)
 * @param {string} o.value
 * @param {string} o.db        current name: not accepted
 * @param {boolean} [o.disabled]
 * @param {HTMLButtonElement} o.button
 * @param {(target: string) => Promise<void>} o.run
 */
function nameOperation(o) {
  const inp = h('input', { id: o.id, class: 'input font-mono', value: o.value, dir: 'auto', autocomplete: 'off', spellcheck: 'false', disabled: o.disabled });
  const err = fieldError(inp);
  o.button.disabled = !!o.disabled;
  o.button.addEventListener('click', () => busy(o.button, async () => {
    err.set(null);
    const target = inp.value.trim();
    if (!target || target === o.db) { err.set(t('dbOps.nameInvalid')); return; }
    try { await o.run(target); } catch (e) { toastError(e); }
  }));
  inp.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); o.button.click(); } });
  return h('div', { class: 'space-y-2' },
    h('h3', { class: 'text-[13.5px] font-medium' }, o.title),
    h('p', { class: 'text-[12.5px] text-muted' }, o.desc),
    o.warning,
    h('div', { class: 'flex flex-col gap-2 sm:flex-row sm:items-start' },
      h('div', { class: 'min-w-0 flex-1' }, h('label', { class: 'sr-only', for: o.id }, o.label), inp, err.el), o.button));
}

/** @param {DatabasePage} page */
function copyOperation({ conn, db, info }) {
  return nameOperation({
    id: 'dbs-copy-name', db, value: `${db}_copy`, label: t('dbOps.copy.newName'),
    title: t('dbOps.copy.title'), desc: t(`dbOps.copy.desc.${info.driver}`),
    button: h('button', { type: 'button', class: 'btn' }, icon('copy'), t('dbOps.copy.submit')),
    async run(target) {
      const res = await copyDatabase(conn, db, target, false);
      if (!res) return;
      changed(conn, db);
      toast.success(t('dbOps.copy.done', { target }), { action: { label: t('dbOps.open'), onClick: () => navigate(href.db(conn, target)) } });
      showSkipped(db, res, false);
    },
  });
}

/** @param {DatabasePage} page */
function renameOperation({ conn, db, schema, info }) {
  const isMove = info.driver === 'mysql';
  async function move(target) {
    const ok = await confirmDialog({ title: t('dbOps.move.confirmTitle', { db, target }), message: t('dbOps.move.confirmMessage'), requireText: db, danger: true, confirmLabel: t('dbOps.move.continue') });
    if (!ok) return;
    const res = await copyDatabase(conn, db, target, true);
    if (!res) return;
    changed(conn, db);
    if (res.dropped) {
      toast.success(t('dbOps.rename.done', { db, target }));
      navigate(href.dbSettings(conn, target));
    } else {
      toast.warning(t('dbOps.move.keptSource', { db }));
      showSkipped(db, res, true);
    }
  }
  async function rename(target) {
    if (await alterDatabase(conn, db, { rename: target }, t('dbOps.rename.reviewTitle', { db, target }))) {
      changed(conn, db);
      toast.success(t('dbOps.rename.done', { db, target }));
      navigate(href.dbSettings(conn, target, schema));
    }
  }
  return nameOperation({
    id: 'dbs-rename-name', db, value: db, label: t('dbOps.rename.newName'),
    title: t('dbOps.rename.title'), desc: t(`dbOps.rename.desc.${info.driver}`),
    warning: isMove ? callout('warning', t('dbOps.rename.mysqlWarning')) : null,
    disabled: !!info.login_database,
    button: h('button', { type: 'button', class: cls('btn', isMove ? 'btn-danger' : 'btn-primary') }, icon('pencil'), t('dbOps.rename.submit')),
    run: isMove ? move : rename,
  });
}

/** @param {DatabasePage} page */
export function renameCopyCard(page) {
  const { db, caps, info } = page;
  return card('dbs-h-rename', t('dbOps.renameCopy.title'), null,
    info.login_database ? callout('info', t('dbOps.rename.loginDb', { db })) : null,
    h('div', { class: 'space-y-5' }, caps.db_copy ? copyOperation(page) : null, caps.db_rename ? renameOperation(page) : null));
}

/** @param {DatabasePage} page */
export function dangerZone({ conn, db, info }) {
  const dropBtn = h('button', { type: 'button', class: 'btn btn-danger shrink-0' }, icon('trash'), t('server.dropDb'));
  dropBtn.addEventListener('click', () => busy(dropBtn, async () => {
    const ok = await confirmDialog({ title: t('server.dropDbTitle', { name: db }), message: t('server.dropDbMessage'), requireText: db, danger: true, confirmLabel: t('server.dropDb') });
    if (!ok) return;
    try {
      await api('db.drop', { conn, name: db });
      invalidate(conn);
      toast.success(t('server.dbDropped', { name: db }));
      navigate(href.server(conn));
    } catch (e) { toastError(e); }
  }));
  return h('section', { class: 'card space-y-3 border-danger/40 p-4', 'aria-labelledby': 'dbs-h-danger' },
    h('h2', { id: 'dbs-h-danger', class: 'flex items-center gap-2 text-[15px] font-semibold text-danger' }, icon('warning'), t('dbOps.danger.title')),
    h('div', { class: 'flex flex-col gap-2 sm:flex-row sm:items-center' },
      h('div', { class: 'min-w-0 flex-1' }, h('div', { class: 'text-[13.5px] font-medium' }, t('server.dropDb')), h('p', { class: 'text-[12.5px] text-muted' }, info.login_database ? t('dbOps.danger.dropLoginDb') : t('dbOps.danger.dropDesc'))),
      dropBtn));
}
