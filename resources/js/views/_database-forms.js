/**
 * Database settings: form building blocks, and the settings form of each engine (charset and
 * collation, owner / comment / connection limit, PRAGMAs), saved through db.alter with SQL review.
 * @module views/_database-forms
 */
import { h, cls, uid } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { toast, toastError } from '../ui/toast.js';
import { callout } from '../ui/feedback.js';
import { t, plural, fmtNumber } from '../i18n/index.js';
import { api } from '../api.js';
import { invalidate } from '../data.js';
import { reviewSqlDialog } from './_table-editor.js';

/**
 * @typedef {object} DatabasePage
 * @property {string} conn
 * @property {string} db
 * @property {string} [schema]
 * @property {object} caps
 * @property {object} info          db.info
 * @property {object[]} charsets    server.charsets (MySQL, editable databases)
 * @property {object[]} collations  server.collations (MySQL, SQL Server)
 * @property {() => void} refresh   reload the page
 */

/* ------------------------------------------------------------------ building blocks */

export const card = (id, title, desc, ...body) => h('section', { class: 'card space-y-3 p-4', 'aria-labelledby': id },
  h('div', {}, h('h2', { id, class: 'text-[15px] font-semibold' }, title), desc ? h('p', { class: 'mt-0.5 text-[13px] text-muted' }, desc) : null),
  ...body);
const fieldBox = (id, label, control, help) => {
  const helpId = help ? `${id}-help` : null;
  if (helpId) control.setAttribute('aria-describedby', helpId);
  return h('div', { class: 'min-w-0' }, h('label', { class: 'label', for: id }, label), control, help ? h('p', { id: helpId, class: 'help' }, help) : null);
};
/** Disable a button while its action runs. */
export const busy = async (btn, fn) => { btn.disabled = true; try { await fn(); } finally { if (btn.isConnected) btn.disabled = false; } };
/** Inline field error wired through aria-invalid + aria-describedby. */
export const fieldError = (input) => {
  const id = uid('err');
  const box = h('p', { id, class: 'mt-1 text-[12.5px] text-danger', hidden: true, role: 'alert' });
  const base = () => (input.getAttribute('aria-describedby') || '').split(' ').filter((x) => x && x !== id);
  return {
    el: box,
    set(msg) {
      box.textContent = msg || '';
      box.hidden = !msg;
      if (msg) { input.setAttribute('aria-invalid', 'true'); input.setAttribute('aria-describedby', [...base(), id].join(' ')); input.focus(); }
      else { input.removeAttribute('aria-invalid'); const b = base(); if (b.length) input.setAttribute('aria-describedby', b.join(' ')); else input.removeAttribute('aria-describedby'); }
    },
  };
};

const WARN_KIND = { convert_rewrites_tables: 'warning', move_drops_source: 'danger', pg_rename_exclusive: 'info', pg_template_exclusive: 'info', sqlsrv_exclusive: 'warning', sqlite_vacuum_rewrites: 'warning', sqlite_auto_vacuum_needs_vacuum: 'warning' };
/** Callouts for warning codes of a db.alter / db.copy preview. */
export const warnNotes = (codes) => (codes || []).map((c) => callout(WARN_KIND[c] || 'info', t(`dbOps.warn.${c}`)));

/** db.alter preview → review dialog → execute. Returns true when executed. */
export async function alterDatabase(conn, db, changes, title) {
  const prev = await api('db.alter', { conn, db, changes, preview: true });
  if (!prev.sql?.length) { toast.info(t('dbOps.nothingToChange')); return false; }
  const res = await reviewSqlDialog({
    title, sql: prev.sql, notes: warnNotes(prev.warnings),
    execute: () => api('db.alter', { conn, db, changes }),
  });
  return !!res;
}

/**
 * Save button of a settings form.
 * @param {DatabasePage} page
 * @param {string} label
 * @param {string} reviewTitle
 * @param {() => object|null} collect  db.alter changes, or null when there is nothing (valid) to save
 */
function saveButton({ conn, db, refresh }, label, reviewTitle, collect) {
  const b = h('button', { type: 'button', class: 'btn btn-primary' }, icon('save'), label);
  b.addEventListener('click', () => busy(b, async () => {
    const changes = collect();
    if (!changes) return;
    try {
      if (await alterDatabase(conn, db, changes, reviewTitle)) {
        toast.success(t('dbOps.saved'));
        invalidate(conn, db);
        refresh();
      }
    } catch (e) { toastError(e); }
  }));
  return h('div', { class: 'flex justify-end' }, b);
}
const nothingToChange = () => { toast.info(t('dbOps.nothingToChange')); return null; };

/* ------------------------------------------------------------------ engines */

/**
 * Settings form of the database's engine; null when it has none.
 * @param {DatabasePage} page
 */
export function settingsForm(page) {
  switch (page.info.driver) {
    case 'mysql': return page.info.system ? null : mysqlForm(page);
    case 'pgsql': return pgsqlForm(page);
    case 'sqlite': return sqliteForm(page);
    case 'sqlsrv': return sqlsrvForm(page);
    default: return null;
  }
}

/** Default charset + collation, optionally converting the existing tables. */
function mysqlForm(page) {
  const { db, charsets, collations } = page;
  const { settings: S } = page.info;
  const csSel = h('select', { id: 'dbs-charset', class: 'select' }, charsets.map((c) => h('option', { value: c.name, selected: c.name === S.charset }, c.description ? `${c.name} — ${c.description}` : c.name)));
  if (!charsets.some((c) => c.name === S.charset)) csSel.prepend(h('option', { value: S.charset, selected: true }, S.charset));
  const collSel = h('select', { id: 'dbs-collation', class: 'select font-mono' });
  const fillCollations = (keep) => {
    const cs = csSel.value;
    const list = collations.filter((c) => c.charset === cs).map((c) => c.name);
    const def = charsets.find((c) => c.name === cs)?.default_collation;
    const pick = keep && list.includes(keep) ? keep : (cs === S.charset && list.includes(S.collation) ? S.collation : def);
    collSel.replaceChildren(...[...new Set(list.length ? list : [S.collation])].map((n) => h('option', { value: n, selected: n === pick }, n === def ? `${n} (${t('dbOps.charset.default')})` : n)));
  };
  csSel.addEventListener('change', () => fillCollations(null));
  fillCollations(S.collation);

  const convert = convertTables((page.info.tables || []).filter((x) => x.type === 'table'));
  const save = saveButton(page, t('dbOps.charset.submit'), t('dbOps.charset.reviewTitle', { db }), () => {
    const changes = { charset: csSel.value, collation: collSel.value };
    if (!convert.checkbox.checked) return changes;
    if (!convert.picked.size) { toast.warning(t('dbOps.charset.noneSelected')); return null; }
    changes.convert_tables = true;
    if (convert.picked.size !== convert.total) changes.tables = [...convert.picked];
    return changes;
  });
  return card('dbs-h-charset', t('dbOps.charset.title'), t('dbOps.charset.desc'),
    h('div', { class: 'grid gap-3 sm:grid-cols-2' }, fieldBox('dbs-charset', t('dbOps.info.charset'), csSel), fieldBox('dbs-collation', t('dbOps.info.collation'), collSel)),
    h('div', {},
      h('label', { class: 'flex min-h-9 items-center gap-2 text-[13px] font-medium', for: 'dbs-convert' }, convert.checkbox, t('dbOps.charset.convert')),
      h('p', { id: 'dbs-convert-help', class: 'help ms-6' }, t('dbOps.charset.convertHelp'))),
    convert.list,
    save);
}

/**
 * "Convert existing tables" checkbox with the list of tables to convert (drawn when first needed).
 * @returns {{checkbox: HTMLInputElement, list: HTMLElement, picked: Set<string>, total: number}}
 */
function convertTables(tables) {
  const picked = new Set(tables.map((x) => x.name));
  const convertCb = h('input', { id: 'dbs-convert', type: 'checkbox', class: 'checkbox', 'aria-describedby': 'dbs-convert-help', 'aria-controls': 'dbs-convert-list' });
  const listBox = h('div', { id: 'dbs-convert-list', class: 'space-y-2', hidden: true });
  const countLabel = h('span', { class: 'text-xs text-muted', 'aria-live': 'polite' });
  const updateCount = () => { countLabel.textContent = t('dbOps.charset.selectedCount', { n: fmtNumber(picked.size), total: fmtNumber(tables.length) }); };
  const drawList = () => {
    updateCount();
    listBox.replaceChildren(
      h('div', { class: 'flex flex-wrap items-center gap-2' },
        h('button', { type: 'button', class: 'btn btn-sm', onClick: () => { tables.forEach((x) => picked.add(x.name)); drawList(); } }, t('dbOps.charset.selectAll')),
        h('button', { type: 'button', class: 'btn btn-sm', onClick: () => { picked.clear(); tables.filter((x) => x.differs).forEach((x) => picked.add(x.name)); drawList(); } }, t('dbOps.charset.selectDiffering')),
        h('button', { type: 'button', class: 'btn btn-ghost btn-sm', onClick: () => { picked.clear(); drawList(); } }, t('dbOps.charset.selectNone')),
        h('span', { class: 'flex-1' }), countLabel),
      tables.length ? h('ul', { class: 'max-h-72 divide-y divide-border overflow-auto rounded-lg border border-border', 'aria-label': t('dbOps.charset.tablesLabel') }, tables.map((x) => {
        const id = uid('cvt');
        return h('li', { class: 'flex min-h-10 items-center gap-3 px-3 py-1.5 text-[13px]' },
          h('input', { id, type: 'checkbox', class: 'checkbox', checked: picked.has(x.name), onChange: (e) => { if (e.target.checked) picked.add(x.name); else picked.delete(x.name); updateCount(); } }),
          h('label', { for: id, class: 'min-w-0 flex-1 truncate font-medium', dir: 'auto' }, x.name),
          x.columns_differing ? h('span', { class: 'hidden text-xs text-muted sm:inline' }, plural('dbOps.charset.columnsDiffering', x.columns_differing)) : null,
          h('span', { class: cls('badge font-mono', x.differs && 'badge-warning'), title: x.differs ? t('dbOps.charset.differsHint') : null }, x.differs ? icon('warning') : null, x.collation || '—', x.differs ? h('span', { class: 'sr-only' }, ` (${t('dbOps.charset.differsHint')})`) : null));
      })) : h('p', { class: 'text-[13px] text-muted' }, t('dbOps.charset.noTables')));
  };
  convertCb.addEventListener('change', () => { listBox.hidden = !convertCb.checked; if (convertCb.checked) drawList(); });
  return { checkbox: convertCb, list: listBox, picked, total: tables.length };
}

/** Owner, comment and connection limit. */
function pgsqlForm(page) {
  const { settings: S, roles: allRoles } = page.info;
  const roles = [...new Set([S.owner, ...(allRoles || [])].filter(Boolean))];
  const ownerSel = h('select', { id: 'dbs-owner', class: 'select font-mono' }, roles.map((r) => h('option', { value: r, selected: r === S.owner }, r)));
  const comment = h('textarea', { id: 'dbs-comment', class: 'textarea', rows: 2, dir: 'auto' });
  comment.value = S.comment || '';
  const limit = h('input', { id: 'dbs-limit', type: 'number', class: 'input', min: '-1', step: '1', value: String(S.connection_limit ?? -1), inputmode: 'numeric' });
  const limitErr = fieldError(limit);
  const save = saveButton(page, t('dbOps.pg.submit'), t('dbOps.pg.reviewTitle', { db: page.db }), () => {
    limitErr.set(null);
    const changes = {};
    if (ownerSel.value !== S.owner) changes.owner = ownerSel.value;
    if (comment.value !== (S.comment || '')) changes.comment = comment.value;
    const lv = limit.value.trim();
    if (!/^-?\d+$/.test(lv) || Number(lv) < -1) { limitErr.set(t('dbOps.pg.limitInvalid')); return null; }
    if (Number(lv) !== S.connection_limit) changes.connection_limit = Number(lv);
    return Object.keys(changes).length ? changes : nothingToChange();
  });
  return card('dbs-h-pg', t('dbOps.pg.title'), t('dbOps.pg.desc'),
    h('div', { class: 'grid gap-3 sm:grid-cols-2' },
      fieldBox('dbs-owner', t('dbOps.info.owner'), ownerSel),
      h('div', { class: 'min-w-0' }, fieldBox('dbs-limit', t('dbOps.info.connLimit'), limit, t('dbOps.pg.limitHelp')), limitErr.el)),
    fieldBox('dbs-comment', t('dbOps.info.comment'), comment),
    h('p', { class: 'help' }, t('dbOps.pg.localeNote')),
    save);
}

/** PRAGMAs and VACUUM. */
function sqliteForm(page) {
  const { settings: S } = page.info;
  const opt = (values, cur) => values.map((v) => h('option', { value: v, selected: v === cur }, v.toUpperCase()));
  const jm = h('select', { id: 'dbs-journal', class: 'select font-mono' }, opt(['delete', 'truncate', 'persist', 'wal'], S.journal_mode));
  if (!['delete', 'truncate', 'persist', 'wal'].includes(S.journal_mode)) jm.prepend(h('option', { value: S.journal_mode, selected: true }, String(S.journal_mode).toUpperCase()));
  const av = h('select', { id: 'dbs-autovac', class: 'select font-mono' }, opt(['none', 'full', 'incremental'], S.auto_vacuum));
  const uv = h('input', { id: 'dbs-userver', type: 'number', class: 'input', step: '1', value: String(S.user_version ?? 0), inputmode: 'numeric' });
  const uvErr = fieldError(uv);
  const vac = h('input', { id: 'dbs-vacuum', type: 'checkbox', class: 'checkbox', 'aria-describedby': 'dbs-vacuum-help' });
  const save = saveButton(page, t('dbOps.sqlite.submit'), t('dbOps.sqlite.reviewTitle', { db: page.db }), () => {
    uvErr.set(null);
    const pragmas = {};
    if (jm.value !== S.journal_mode) pragmas.journal_mode = jm.value;
    if (av.value !== S.auto_vacuum) pragmas.auto_vacuum = av.value;
    const u = uv.value.trim();
    if (!/^-?\d+$/.test(u) || Math.abs(Number(u)) > 2147483647) { uvErr.set(t('dbOps.sqlite.userVersionInvalid')); return null; }
    if (Number(u) !== S.user_version) pragmas.user_version = Number(u);
    const changes = { pragmas };
    if (vac.checked) changes.vacuum = true;
    return Object.keys(pragmas).length || vac.checked ? changes : nothingToChange();
  });
  return card('dbs-h-sqlite', t('dbOps.sqlite.title'), t('dbOps.sqlite.desc'),
    h('div', { class: 'grid gap-3 sm:grid-cols-3' },
      fieldBox('dbs-journal', t('dbOps.info.journalMode'), jm, t('dbOps.sqlite.journalHelp')),
      fieldBox('dbs-autovac', t('dbOps.info.autoVacuum'), av, t('dbOps.sqlite.autoVacuumHelp')),
      h('div', { class: 'min-w-0' }, fieldBox('dbs-userver', t('dbOps.info.userVersion'), uv, t('dbOps.sqlite.userVersionHelp')), uvErr.el)),
    h('div', {},
      h('label', { class: 'flex min-h-9 items-center gap-2 text-[13px] font-medium', for: 'dbs-vacuum' }, vac, t('dbOps.sqlite.vacuum')),
      h('p', { id: 'dbs-vacuum-help', class: 'help ms-6' }, t('dbOps.sqlite.vacuumHelp'))),
    h('p', { class: 'help' }, t('dbOps.sqlite.foreignKeysNote')),
    save);
}

/** Collation. */
function sqlsrvForm(page) {
  const { settings: S } = page.info;
  const names = [...new Set([S.collation, ...page.collations.map((c) => c.name)].filter(Boolean))];
  const sel = h('select', { id: 'dbs-mscoll', class: 'select font-mono' }, names.map((n) => h('option', { value: n, selected: n === S.collation }, n)));
  const save = saveButton(page, t('dbOps.charset.submit'), t('dbOps.charset.reviewTitle', { db: page.db }), () => (
    sel.value === S.collation ? nothingToChange() : { collation: sel.value }));
  return card('dbs-h-mscoll', t('dbOps.mssql.title'), t('dbOps.mssql.desc'),
    fieldBox('dbs-mscoll', t('dbOps.info.collation'), sel, t('dbOps.mssql.recoveryNote', { model: S.recovery_model || '—' })),
    save);
}
