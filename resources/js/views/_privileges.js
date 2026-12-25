/**
 * Privileges editor of one account (Users tab detail panel / sheet): Overview (account options,
 * limits, lock, PostgreSQL role attributes), Global privileges, Databases, Tables & columns,
 * Roles and Raw grants. Every change is staged in a pending bar; "Review & apply" asks the server
 * for the plan (server.privilegesPlan), shows the SQL in the review dialog and applies it
 * (server.privilegesApply re-plans on the server — the client never sends SQL).
 * Lazily loaded by views/server-admin.js.
 * @module views/_privileges
 */
import { h, cls, uid, setChildren } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { createTabs } from '../ui/tabs.js';
import { openModal, confirmDialog, formDialog } from '../ui/modal.js';
import { copyWithToast, toast, toastError } from '../ui/toast.js';
import { skeleton, errorState, callout } from '../ui/feedback.js';
import { t, plural } from '../i18n/index.js';
import { api } from '../api.js';
import { highlightSql } from '../sql/highlight.js';
import { reviewSqlDialog } from './_table-editor.js';
import { PrivilegeModel } from './_privileges-model.js';
import { groupedChecks, databasePicker } from './_privileges-widgets.js';
import { overviewTab } from './_privileges-overview.js';
import { databasesTab, createTablesTab, rolesTab } from './_privileges-objects.js';

const acctLabel = (u) => (u.host === null || u.host === undefined || u.host === '' ? (u.user === '' ? t('admin.user.anonymous') : u.user) : `${u.user}@${u.host}`);

/** Statement as shown for review; one that runs in another database says so. */
const shownSql = (s) => (s.db ? `-- ${t('privs.review.inDb', { db: s.db })}\n${s.sql}` : s.sql);

/** Per-statement results after an apply in which something failed. */
function showResults(res) {
  const m = openModal({
    title: t('privs.results.title'), description: t('privs.results.summary', { ok: res.executed, failed: res.failed }), size: 'xl',
    body: h('ul', { class: 'space-y-2' }, res.results.map((r) => h('li', { class: cls('rounded-lg border p-2', r.ok ? 'border-border' : 'border-danger/40 bg-danger/5') },
      h('div', { class: 'flex items-start gap-2' }, icon(r.ok ? 'circle-check' : 'circle-x', r.ok ? 'mt-0.5 text-success' : 'mt-0.5 text-danger'),
        h('pre', { class: 'min-w-0 flex-1 overflow-auto font-mono text-xs whitespace-pre-wrap break-words', dir: 'ltr' }, highlightSql(shownSql(r)))),
      r.error ? h('div', { class: 'mt-1 ps-6 text-[12.5px] text-danger', dir: 'auto' }, r.error) : null))),
    actions: [h('button', { type: 'button', class: 'btn btn-primary', onClick: () => m.close() }, t('common.close'))],
  });
}

const joined = (list) => list.join(', ');

/** A plan warning as a callout: a code, or {code, …parameters}. */
function planNote(warning) {
  const w = typeof warning === 'string' ? { code: warning } : warning;
  if (w.code === 'not_copied') {
    return callout('warning', h('div', {}, t('privs.warn.not_copied'),
      h('ul', { class: 'mt-1 max-h-40 list-disc overflow-auto ps-5 font-mono text-xs break-words', dir: 'ltr', tabindex: '0', 'aria-label': t('privs.warn.not_copied') }, w.items.map((x) => h('li', {}, x)))));
  }
  if (w.code === 'cascade') return callout('danger', t('privs.warn.cascade', { privs: joined(w.privs), object: w.object, accounts: joined(w.accounts) }));
  return callout(w.code === 'revoke_direct' ? 'info' : 'warning', t(`privs.warn.${w.code}`));
}

/** Nothing can be applied, but the user must know why (e.g. nothing of what the source has can be copied). */
function showNotes(title, notes) {
  const m = openModal({
    title, size: 'lg', body: h('div', { class: 'space-y-3' }, notes),
    actions: [h('button', { type: 'button', class: 'btn btn-primary', onClick: () => m.close() }, t('common.close'))],
  });
}

/** Raw grants tab: SHOW GRANTS or its equivalent, which some servers have per database. */
async function rawTab(editor) {
  const { model } = editor;
  const { state } = model;
  const picker = model.features.object_db ? await databasePicker(editor) : null;
  await model.ensureDb(model.db);
  const text = (model.dbState.grants || []).map((g) => (/;\s*$/.test(g) ? g : `${g};`)).join('\n');
  return h('div', { class: 'space-y-3' }, picker,
    h('div', { class: 'flex flex-wrap items-center gap-2' },
      h('p', { class: 'flex-1 text-[13px] text-muted' }, state.driver === 'mysql' ? t('privs.raw.helpMysql') : t('privs.raw.help')),
      h('button', { type: 'button', class: 'btn btn-sm', onClick: () => copyWithToast(text) }, icon('copy'), t('common.copy'))),
    h('pre', { class: 'max-h-[60dvh] overflow-auto rounded-lg border border-border bg-surface-2 p-3 font-mono text-[12.5px] leading-relaxed whitespace-pre-wrap break-words', dir: 'ltr', tabindex: '0', 'aria-label': t('privs.tab.raw') }, highlightSql(text || '-- ')));
}

/** Head badges: kind of account, and what is special about it. */
function accountBadges({ account, self, driver }) {
  const a = account || {};
  return [
    h('span', { class: cls('badge', a.is_role && 'badge-accent') }, a.is_role ? t('privs.badge.role') : t('privs.badge.user')),
    self ? h('span', { class: 'badge badge-warning' }, t('privs.badge.you')) : null,
    a.locked && driver !== 'pgsql' ? h('span', { class: 'badge badge-danger' }, icon('lock'), t('admin.user.locked')) : null,
    a.password_expired ? h('span', { class: 'badge badge-warning' }, t('admin.user.expired')) : null,
    a.attributes?.superuser ? h('span', { class: 'badge badge-warning' }, t('admin.user.superuser')) : null,
    a.plugin ? h('span', { class: 'badge font-mono' }, a.plugin) : null,
  ];
}

/**
 * Mount the editor.
 * @param {HTMLElement} el  container (filled completely)
 * @param {object} o
 * @param {string} o.conn
 * @param {boolean} o.readOnly
 * @param {{user: string, host?: string|null, is_role?: boolean}} o.account
 * @param {Array<{user: string, host?: string|null}>} [o.accounts]  for "copy privileges from"
 * @param {(acct?: {user: string, host?: string|null}) => void} [o.onChanged]  after apply / rename (new identity)
 * @param {() => void} [o.onDrop]
 * @param {() => void} [o.onClose]  shows a close button
 * @returns {{dirty: () => boolean, destroy: () => void}}
 */
export function mountPrivileges(el, o) {
  const { conn } = o;
  const acct = { user: o.account.user, host: o.account.host ?? null };
  const model = new PrivilegeModel(conn, acct);
  const ro = !!o.readOnly;
  let tab = 'overview';
  let listOpen = false;
  let destroyed = false;

  const head = h('div', { class: 'flex flex-wrap items-center gap-2 border-b border-border px-4 py-3' });
  const tabsBox = h('div', { class: 'border-b border-border px-2' });
  const content = h('div', { class: 'min-h-0 flex-1 space-y-4 overflow-auto p-4' }, skeleton({ rows: 6 }));
  const bar = h('div', { 'data-toast-avoid': true, class: 'sticky bottom-0 z-10 border-t border-border bg-surface px-3 py-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] sm:px-4', role: 'region', 'aria-label': t('privs.pending.label'), hidden: true });
  el.replaceChildren(h('div', { class: 'flex h-full min-h-0 flex-col' }, head, tabsBox, content, bar));

  const editor = { model, readOnly: ro, redraw: draw, changed: drawBar };
  const tablesTab = createTablesTab(editor, content);

  async function load() {
    try {
      const st = await model.fetchState();
      if (destroyed) return;
      model.init(st);
      drawHead();
      drawTabs();
      draw();
    } catch (e) {
      if (!destroyed) setChildren(content, errorState(e, { onRetry: load }));
    }
  }

  /* ------------------------------------------------------------------ head, tabs, bar */

  function drawHead() {
    setChildren(head,
      h('div', { class: 'min-w-0 flex-1' },
        h('h2', { class: 'truncate font-mono text-[15px] font-semibold', dir: 'ltr' }, acctLabel(acct)),
        h('div', { class: 'mt-1 flex flex-wrap gap-1' }, accountBadges(model.state))),
      ro ? h('span', { class: 'badge' }, icon('lock'), t('privs.readOnly')) : null,
      o.onClose ? h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon', 'aria-label': t('common.close'), title: t('common.close'), onClick: () => o.onClose() }, icon('x')) : null);
  }

  function tabItems() {
    const F = model.features;
    const list = [{ id: 'overview', label: t('privs.tab.overview'), icon: 'info' }];
    if (F.global) list.push({ id: 'global', label: t('privs.tab.global'), icon: 'server' });
    if (F.databases) list.push({ id: 'databases', label: t('privs.tab.databases'), icon: 'database' });
    if (F.tables) list.push({ id: 'tables', label: t('privs.tab.tables'), icon: 'table' });
    if (F.roles || F.server_roles) list.push({ id: 'roles', label: t('privs.tab.roles'), icon: 'users' });
    list.push({ id: 'raw', label: t('privs.tab.raw'), icon: 'code' });
    return list;
  }

  function drawTabs() {
    const items = tabItems();
    if (!items.some((x) => x.id === tab)) tab = 'overview';
    const tabs = createTabs({ items, active: tab, ariaLabel: t('privs.tabsLabel'), onSelect: (id) => { tab = id; draw(); } });
    tabs.el.classList.remove('border-b');
    tabsBox.replaceChildren(tabs.el);
    tabs.panel(content);
  }

  function drawBar() {
    const { items } = model.changes();
    bar.hidden = ro || !items.length;
    if (bar.hidden) { bar.replaceChildren(); return; }
    const listId = uid('pp');
    const toggle = h('button', { type: 'button', class: 'btn btn-ghost btn-sm', 'aria-expanded': String(listOpen), 'aria-controls': listId, onClick: () => { listOpen = !listOpen; drawBar(); } },
      icon(listOpen ? 'chevron-down' : 'chevron-up'), h('span', { class: 'font-medium text-fg' }, plural('privs.pending.count', items.length)));
    setChildren(bar,
      listOpen ? h('ul', { id: listId, class: 'mb-2 max-h-40 space-y-0.5 overflow-auto text-[12.5px]' }, items.map(([ic, text]) => h('li', { class: 'flex items-center gap-2', dir: 'auto' }, icon(ic, 'size-3.5 text-muted'), text))) : null,
      h('div', { class: 'flex flex-wrap items-center gap-2' },
        toggle,
        h('div', { class: 'flex-1' }),
        h('button', { type: 'button', class: 'btn btn-sm', onClick: () => discard() }, icon('x'), t('privs.pending.discard')),
        h('button', { type: 'button', class: 'btn btn-primary btn-sm', onClick: () => review() }, icon('play'), t('privs.pending.review'))));
  }

  async function discard() {
    const n = model.changes().items.length;
    const ok = await confirmDialog({ title: t('privs.pending.discardTitle'), message: plural('privs.pending.discardMessage', n), confirmLabel: t('privs.pending.discard'), danger: true });
    if (!ok) return;
    model.reset();
    draw();
  }

  /** @returns {HTMLElement|Promise<HTMLElement>} */
  function renderTab() {
    switch (tab) {
      case 'overview': return overviewTab(editor, { rename, clone, drop: o.onDrop });
      case 'global': return globalTab();
      case 'databases': return databasesTab(editor);
      case 'tables': return tablesTab();
      case 'roles': return rolesTab(editor);
      default: return rawTab(editor);
    }
  }

  function globalTab() {
    return h('div', { class: 'space-y-3' },
      h('p', { class: 'text-[13px] text-muted' }, t('privs.global.help')),
      groupedChecks(editor, model.state.catalog.global || [], model.want.global));
  }

  let drawSeq = 0;
  /** Render the active tab, keeping scroll positions (data-sk) and the focused control (data-fk). */
  async function draw() {
    if (!model.state || destroyed) return;
    const seq = ++drawSeq;
    const scroll = content.scrollTop;
    const fk = document.activeElement?.dataset?.fk;
    const sx = {};
    content.querySelectorAll('[data-sk]').forEach((n) => { sx[n.dataset.sk] = n.scrollLeft; });
    let node;
    try {
      node = renderTab();
      if (node instanceof Promise) node = await node; // tabs without requests appear at once
    } catch (e) { node = errorState(e, { onRetry: () => draw() }); }
    if (seq !== drawSeq || destroyed) return;
    setChildren(content, node);
    content.scrollTop = scroll;
    content.querySelectorAll('[data-sk]').forEach((n) => { if (sx[n.dataset.sk]) n.scrollLeft = sx[n.dataset.sk]; });
    if (fk) content.querySelector(`[data-fk="${CSS.escape(fk)}"]`)?.focus();
    drawBar();
  }

  /* ------------------------------------------------------------------ review / apply */

  async function planAndApply(changes, title, after) {
    let plan;
    try {
      plan = await api('server.privilegesPlan', { ...model.target(), changes });
    } catch (e) { toastError(e); return null; }
    const notes = (plan.warnings || []).map(planNote);
    if (!plan.statements?.length) {
      if (notes.length) showNotes(title, notes); else toast.info(t('privs.review.nothing'));
      if (after) after(null);
      return null;
    }
    let confirmSelf = null;
    if (plan.self_lockout?.length) {
      const id = uid('cs');
      confirmSelf = h('input', { id, type: 'checkbox', class: 'checkbox mt-0.5' });
      notes.push(callout('danger', h('div', {},
        h('div', { class: 'font-medium' }, t('privs.self.title')),
        h('ul', { class: 'mt-1 list-disc ps-5' }, plan.self_lockout.map((r) => h('li', {}, t(`privs.self.${r}`)))),
        h('label', { class: 'mt-2 flex items-start gap-2', for: id }, confirmSelf, t('privs.self.confirm')))));
    }
    const res = await reviewSqlDialog({
      title, sql: plan.statements.map(shownSql), notes,
      danger: !!plan.self_lockout?.length || plan.statements.some((s) => /(^|; )(REVOKE|DENY|DROP)\b/.test(s.sql)),
      confirmLabel: t('privs.review.apply'),
      execute: () => {
        if (confirmSelf && !confirmSelf.checked) { confirmSelf.focus(); return Promise.reject(new Error(t('privs.self.confirmRequired'))); }
        return api('server.privilegesApply', { ...model.target(), changes, confirm_self: !!confirmSelf?.checked, fingerprint: plan.fingerprint })
          .catch((e) => { throw e.code === 'stale' ? new Error(t('privs.review.stale')) : e; });
      },
    });
    if (!res) return null;
    if (res.failed) showResults(res);
    else toast.success(plural('privs.review.applied', res.executed));
    if (after) after(res);
    return res;
  }

  async function review() {
    const { changes } = model.changes();
    await planAndApply(changes, t('privs.review.title', { name: acctLabel(acct) }), (res) => {
      if (!res) return;
      model.objCache.clear();
      load();
      o.onChanged?.();
    });
  }

  /* ------------------------------------------------------------------ rename / clone */

  async function rename() {
    if (model.dirty()) { toast.info(t('privs.applyFirst')); return; }
    const fields = [{ name: 'user', label: t('admin.user.user'), value: acct.user, mono: true, required: true }];
    if (model.features.host && !(model.state.account?.is_role && model.state.flavor === 'mariadb')) fields.push({ name: 'host', label: t('admin.user.host'), value: acct.host || '%', mono: true, required: true });
    const v = await formDialog({ title: t('privs.rename.title', { name: acctLabel(acct) }), fields, submitLabel: t('privs.rename.submit'), size: 'sm' });
    if (!v) return;
    const target = { user: v.user, host: model.features.host ? (v.host || acct.host) : null };
    await planAndApply({ rename: { user: target.user, host: target.host ?? undefined } }, t('privs.rename.title', { name: acctLabel(acct) }), (res) => {
      if (!res || res.failed) return;
      o.onChanged?.(target);
    });
  }

  async function clone() {
    if (model.dirty()) { toast.info(t('privs.applyFirst')); return; }
    const others = (o.accounts || []).filter((u) => !(u.user === acct.user && (u.host ?? null) === (acct.host ?? null)));
    if (!others.length) { toast.info(t('privs.clone.none')); return; }
    const v = await formDialog({
      title: t('privs.clone.title', { name: acctLabel(acct) }), size: 'md',
      description: `${model.state.driver === 'pgsql' ? t('privs.clone.helpPg', { db: model.db || model.state.current_database }) : t('privs.clone.help')} ${t('privs.clone.limits')}`,
      fields: [{ name: 'src', type: 'select', label: t('privs.clone.source'), value: '0', options: others.map((u, i) => ({ value: String(i), label: acctLabel(u) })) }],
      submitLabel: t('privs.clone.submit'),
    });
    if (!v) return;
    const src = others[Number(v.src)];
    await planAndApply({ clone_from: { user: src.user, host: src.host ?? undefined, db: model.state.driver === 'pgsql' ? (model.db || model.state.current_database) : undefined } },
      t('privs.clone.title', { name: acctLabel(acct) }), (res) => { if (res) { load(); o.onChanged?.(); } });
  }

  load();
  return {
    dirty: () => model.dirty(),
    destroy() { destroyed = true; },
  };
}
