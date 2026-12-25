/**
 * Server administration, tab Users: account list with menus (grants, password, drop), new users and
 * roles, and the privileges editor beside the list.
 * @module views/_admin-users
 */
import { h, cls, setChildren, isCompact } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { openModal, confirmDialog } from '../ui/modal.js';
import { bindMenu } from '../ui/menu.js';
import { toast, toastError } from '../ui/toast.js';
import { emptyState, refreshButton } from '../ui/feedback.js';
import { t } from '../i18n/index.js';
import { api } from '../api.js';
import { getOverview } from '../data.js';
import { setLeaveGuard } from '../router.js';
import { searchInput } from './_admin-lists.js';
import { accountName, showGrants, changePassword, createUser, createRole } from './_admin-user-dialogs.js';

const sameAccount = (a, b) => a && b && a.user === b.user && (a.host ?? null) === (b.host ?? null);

/**
 * Privileges editor of one account: a panel beside the list (lg+) or a full-screen sheet (smaller
 * screens). Asks before pending changes are thrown away.
 * @param {() => void} onSelect  another account, or none, is shown
 */
function privilegesPane(onSelect) {
  const el = h('div', { class: 'card hidden min-h-[28rem] overflow-hidden lg:sticky lg:top-0 lg:flex lg:h-[calc(100dvh-12rem)] lg:flex-col' });
  let current = null; // {u, panel, modal?}
  const showEmpty = () => setChildren(el, emptyState({ icon: 'key', title: t('privs.selectTitle'), message: t('privs.selectMessage') }));
  showEmpty();
  const dirty = () => !!current?.panel.dirty();
  const confirmLeave = async () => !dirty() || confirmDialog({ title: t('privs.pending.discardTitle'), message: t('privs.leaveMessage'), confirmLabel: t('privs.pending.discard'), danger: true });
  const close = () => {
    if (!current) return;
    current.panel.destroy();
    current.modal?.close();
    current = null;
    showEmpty();
  };

  /** @param {object} opts  for mountPrivileges */
  async function open(u, opts) {
    if (current && !(await confirmLeave())) return;
    close();
    const { mountPrivileges } = await import('./_privileges.js');
    if (isCompact()) {
      const host = h('div', { class: '-mx-5 -my-4 flex h-[calc(100dvh-3.25rem)] flex-col sm:h-[75dvh]' });
      const m = openModal({ title: t('privs.title'), size: 'full', body: host, dismissible: false });
      const panel = mountPrivileges(host, { ...opts, onClose: async () => { if (await confirmLeave()) close(); } });
      current = { u, panel, modal: m };
      m.closed.then(() => { if (current?.panel === panel) { panel.destroy(); current = null; } });
    } else {
      const panel = mountPrivileges(el, { ...opts, onClose: async () => { if (await confirmLeave()) { close(); onSelect(); } } });
      current = { u, panel };
    }
    onSelect();
  }

  return {
    el, open, close, dirty, confirmLeave,
    shows: (u) => sameAccount(current?.u, u),
    dispose() { current?.panel.destroy(); current?.modal?.close(); current = null; },
  };
}

/** Role, attributes and state of an account. */
function accountBadges(u, isPg) {
  const b = [];
  if (u.is_role) b.push(h('span', { class: 'badge badge-accent' }, t('privs.badge.role')));
  if (isPg) {
    if (u.superuser) b.push(h('span', { class: 'badge badge-warning' }, t('admin.user.superuser')));
    if (!u.login && !u.is_role) b.push(h('span', { class: 'badge' }, t('admin.user.noLogin')));
    if (u.create_db) b.push(h('span', { class: 'badge' }, 'CREATEDB'));
    if (u.create_role) b.push(h('span', { class: 'badge' }, 'CREATEROLE'));
    if (u.member_of?.length) b.push(h('span', { class: 'badge', dir: 'auto' }, t('admin.user.memberOf', { roles: u.member_of.join(', ') })));
  } else {
    if (u.global_privileges) b.push(h('span', { class: cls('badge', u.global_privileges === 'ALL' && 'badge-warning') }, u.global_privileges));
    if (u.plugin && !u.is_role) b.push(h('span', { class: 'badge font-mono' }, u.plugin));
    if (u.account_locked && !u.is_role) b.push(h('span', { class: 'badge badge-danger' }, icon('lock'), t('admin.user.locked')));
    if (u.password_expired && !u.is_role) b.push(h('span', { class: 'badge badge-warning' }, t('admin.user.expired')));
    if (u.disabled) b.push(h('span', { class: 'badge badge-danger' }, icon('lock'), t('admin.user.locked')));
    if (u.type) b.push(h('span', { class: 'badge' }, u.type));
  }
  return b;
}

/** @param {{conn: string, driver: string, readOnly: boolean, onCleanup: (fn: () => void) => void}} admin */
export async function usersTab(body, { conn, driver, readOnly, onCleanup }) {
  const isPg = driver === 'pgsql';
  let users;
  try {
    users = await api('server.users', { conn });
  } catch (e) {
    if (e.code !== 'forbidden') throw e;
    setChildren(body, emptyState({ icon: 'lock', title: t('admin.user.noAccess') }));
    return;
  }
  let filter = '';
  const box = h('div', { class: 'card overflow-x-auto' });
  const overview = await getOverview(conn).catch(() => null);
  const version = String(overview?.info?.version || '');
  const mariadb = /mariadb/i.test(version) || overview?.info?.name === 'MariaDB';
  const canCreateRole = !readOnly && (isPg || (driver === 'mysql' && (mariadb || parseInt(version, 10) >= 8)));
  const privsSupported = ['mysql', 'pgsql', 'sqlsrv'].includes(driver);
  const privileges = privilegesPane(() => draw());

  function openAccount(u) {
    if (!privsSupported) { showGrants(conn, u); return; }
    privileges.open(u, {
      conn, readOnly, account: u,
      get accounts() { return users; }, // as loaded when the editor opens
      onChanged: (acct) => reload().then(() => { if (acct) openAccount(users.find((x) => sameAccount(x, acct)) || acct); }),
      onDrop: () => dropUser(u),
    });
  }

  function accountMenu(u) {
    const mariaRole = u.is_role && (u.host === null || u.host === undefined) && !isPg;
    return [
      ...(privsSupported ? [{ label: readOnly ? t('privs.view') : t('privs.edit'), icon: 'key', onSelect: () => openAccount(u) }] : []),
      ...(mariaRole ? [] : [{ label: t('admin.user.grants'), icon: 'scroll', onSelect: () => showGrants(conn, u) }]),
      ...(readOnly ? [] : [
        ...(u.is_role ? [] : [{ label: t('admin.user.changePassword'), icon: 'key-round', onSelect: () => changePassword(conn, u) }]),
        { separator: true },
        { label: u.is_role ? t('privs.dropRole') : t('admin.user.drop'), icon: 'trash', danger: true, onSelect: () => dropUser(u) },
      ]),
    ];
  }

  function accountRow(u) {
    const more = h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon', 'aria-label': t('common.moreActionsFor', { name: accountName(u) }) }, icon('ellipsis'));
    bindMenu(more, () => accountMenu(u), { align: 'end' });
    const selected = privileges.shows(u);
    return h('tr', { 'aria-selected': selected ? 'true' : null },
      h('td', {}, h('button', { type: 'button', class: 'flex w-full min-w-0 flex-col items-start gap-1 text-start hover:underline', 'aria-current': selected ? 'true' : null, onClick: () => openAccount(u) },
        h('span', { class: 'flex min-w-0 max-w-full items-center gap-2 font-medium' },
          icon(u.is_role ? 'users' : 'key', 'text-muted'),
          h('span', { class: 'truncate font-mono text-[12.5px]', dir: 'ltr' }, u.user === '' ? t('admin.user.anonymous') : u.user),
          u.host !== null && u.host !== undefined ? h('span', { class: 'truncate font-mono text-xs font-normal text-muted', dir: 'ltr' }, `@${u.host}`) : null),
        h('span', { class: 'flex flex-wrap gap-1' }, accountBadges(u, isPg)))),
      h('td', { class: 'w-10 text-end' }, more));
  }

  const draw = () => {
    const list = users.filter((u) => !filter || accountName(u).toLowerCase().includes(filter));
    if (!list.length) { setChildren(box, emptyState({ icon: 'users', title: filter ? t('sidebar.noMatches') : t('admin.user.none') })); return; }
    setChildren(box, h('table', { class: 'table-grid' },
      h('thead', {}, h('tr', {},
        h('th', {}, t('admin.user.user')),
        h('th', {}, h('span', { class: 'sr-only' }, t('common.actions'))))),
      h('tbody', {}, list.map(accountRow))));
  };
  const reload = async () => { try { users = await api('server.users', { conn }); draw(); } catch (e) { toastError(e); } };

  async function dropUser(u) {
    const ok = await confirmDialog({
      title: t('admin.user.dropTitle', { name: accountName(u) }), message: t('admin.user.dropMessage'), danger: true,
      requireText: u.user || accountName(u), confirmLabel: t('admin.user.drop'),
    });
    if (!ok) return;
    try {
      if (u.is_role && !isPg && driver === 'mysql') await api('server.roleDrop', { conn, name: u.user, host: u.host ?? undefined });
      else await api('server.userDrop', { conn, user: u.user, host: u.host ?? undefined });
      toast.success(t('admin.user.dropped', { name: accountName(u) }));
      if (privileges.shows(u)) privileges.close();
      reload();
    } catch (e) { toastError(e); }
  }

  async function newRole() {
    const role = await createRole({ conn, driver, mariadb });
    if (!role) return;
    await reload();
    const created = users.find((u) => u.user === role.user && (role.host === undefined || u.host === role.host));
    if (created) openAccount(created);
  }

  setChildren(body,
    h('div', { class: 'flex flex-wrap items-center gap-2' },
      searchInput(t('admin.user.search'), (v) => { filter = v; draw(); }),
      h('div', { class: 'flex-1' }),
      canCreateRole ? h('button', { type: 'button', class: 'btn btn-sm', onClick: newRole }, icon('users'), isPg ? t('privs.role.createGroup') : t('privs.role.create')) : null,
      readOnly ? null : h('button', { type: 'button', class: 'btn btn-primary btn-sm', onClick: () => createUser({ conn, driver }, reload) }, icon('plus'), isPg ? t('admin.user.createRole') : t('admin.user.create')),
      refreshButton(reload)),
    privsSupported ? h('div', { class: 'grid items-start gap-4 lg:grid-cols-[minmax(16rem,24rem)_minmax(0,1fr)]' }, box, privileges.el) : box);
  onCleanup(privileges.dispose);
  setLeaveGuard(body, { dirty: privileges.dirty, confirm: privileges.confirmLeave });
  draw();
}
