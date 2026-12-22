/**
 * Pieces of the top bar: connection switcher, breadcrumbs, palette trigger, theme, width and language.
 * @module layout/_topbar
 */
import { h, cls, isMac } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { bindMenu } from '../ui/menu.js';
import { togglePalette, preloadPalette } from '../palette.js';
import { t, LOCALES, locale } from '../i18n/index.js';
import { appStore, storage } from '../store.js';
import { href, navigate } from '../router.js';
import { setTheme, themeIcon } from '../ui/theme.js';
import { changeLocale, logout, isReadOnly, envOf, envBadgeClass } from '../session.js';

/** Display label of a connection. */
function connectionLabel(c) {
  if (!c) return '';
  if (c.label) return c.label;
  if (c.driver === 'sqlite') return c.database || 'SQLite';
  return `${c.user || ''}@${c.host || ''}`;
}

/** Menu of the connection switcher: open connections, account security, add, disconnect. */
function connectionItems() {
  const { auth, route } = appStore.get();
  const items = [{ header: t('topbar.connections') }];
  for (const c of auth?.connections || []) {
    items.push({
      label: connectionLabel(c), icon: isReadOnly(c) ? 'lock' : (c.driver === 'sqlite' ? 'hard-drive' : 'server'), dir: 'auto',
      hint: [c.server || c.version || c.driver, envOf(c) ? t(`env.${envOf(c)}`) : null, isReadOnly(c) ? t('readonly.badge') : null].filter(Boolean).join(' · '), checked: String(c.id) === String(route?.conn),
      onSelect: () => navigate(href.server(c.id)),
    });
  }
  items.push({ separator: true },
    ...(route?.conn ? [{ label: t('twofa.menu'), icon: 'shield-check', onSelect: () => navigate(href.security(route.conn)) }] : []),
    { label: t('topbar.addConnection'), icon: 'plug', onSelect: () => navigate(href.login({ add: 1 })) },
    { label: t('topbar.disconnect'), icon: 'unplug', danger: true, onSelect: () => logout(route?.conn) });
  return items;
}

/**
 * Button showing the current connection (with environment and read-only badges); opens the switcher.
 * @returns {{el: HTMLElement, update: (connection: object|undefined) => void}}
 */
export function createConnectionButton() {
  const connLabel = h('span', { class: 'max-w-[9rem] truncate sm:max-w-[14rem]', dir: 'auto' });
  // Lock badge for read-only connections (shown/hidden in update()).
  const roBadge = h('span', { class: 'badge badge-warning', title: t('readonly.badgeTitle'), hidden: true },
    icon('lock'), h('span', { class: 'hidden sm:inline' }, t('readonly.badge')));
  // Environment tag of the preset (config 'env'): coloured badge + stripe on <html data-env>.
  const envBadge = h('span', { class: 'badge', hidden: true });
  // Accessible name = purpose + the visible label (WCAG 2.5.3 label in name), so no aria-label.
  const connBtn = h('button', { type: 'button', class: 'btn btn-ghost btn-sm min-w-0 gap-1.5 text-fg' },
    h('span', { class: 'sr-only' }, t('topbar.connection')), icon('server', 'text-muted'), connLabel, envBadge, roBadge, icon('chevron-down', 'size-3.5 text-muted'));
  bindMenu(connBtn, connectionItems, { minWidth: 260, label: t('topbar.connections') });
  return {
    el: connBtn,
    update(c) {
      connLabel.textContent = connectionLabel(c);
      roBadge.hidden = !isReadOnly(c || {});
      connBtn.title = roBadge.hidden ? '' : t('readonly.badgeTitle');
      const env = envOf(c || {});
      envBadge.hidden = !env;
      envBadge.className = `badge ${envBadgeClass(env)}`;
      envBadge.textContent = env ? t(`env.${env}`) : '';
      envBadge.title = env ? t('env.badgeTitle', { env: t(`env.${env}`) }) : '';
    },
  };
}

const OBJECT_ICONS = { routine: 'function', trigger: 'zap', event: 'calendar' };

/** Breadcrumb of the editor while the routine / trigger / event has no name yet. */
function newObjectLabel(route) {
  if (route.kind === 'trigger') return t('routines.newTrigger');
  if (route.kind === 'event') return t('routines.newEvent');
  return t(route.params?.new === 'function' ? 'routines.newFunction' : 'routines.newProcedure');
}

const sep = () => h('li', { 'aria-hidden': 'true', class: 'text-subtle' }, icon('chevron-right', 'size-3.5'));
const crumb = (label, link, ic, current) => h('li', { class: 'min-w-0' },
    h('a', {
      href: link, class: cls('flex min-w-0 items-center gap-1.5 px-1.5 py-1 hover:bg-surface-3', current ? 'font-medium text-fg' : 'text-muted'),
      'aria-current': current ? 'page' : null,
    }, icon(ic, 'size-3.5'), h('span', { class: 'truncate max-w-[12rem]', dir: 'auto' }, label)));

/** Breadcrumb items (<li>) of a route. */
export function crumbsFor(route) {
  const items = [];
  if (route.db) {
    items.push(crumb(route.schema ? `${route.db}.${route.schema}` : route.db, href.db(route.conn, route.db, route.schema), 'database', !route.table && route.name === 'db'));
    if (route.table) items.push(sep(), crumb(route.table, href.table(route.conn, route.db, route.schema, route.table, 'browse'), 'table', true));
    else if (route.name === 'dbObject') items.push(sep(), crumb(route.object || newObjectLabel(route), location.hash, OBJECT_ICONS[route.kind] || 'function', true));
    else if (route.name !== 'db') items.push(sep(), h('li', { class: 'px-1.5 text-fg' }, t(route.name === 'diff' ? 'diff.title' : route.name === 'insights' ? 'insights.title' : `nav.${route.name}`)));
  } else if (route.name !== 'server') {
    items.push(h('li', { class: 'px-1.5 font-medium text-fg' }, route.name === 'security' ? t('twofa.title') : t(`nav.${route.name}`)));
  }
  return items;
}

/** Button that opens the command palette. */
export function createPaletteButton() {
  const mod = isMac() ? '⌘' : 'Ctrl';
  return h('button', {
    type: 'button',
    class: 'flex h-9 min-w-0 items-center gap-2 border border-border-strong px-2.5 text-[13px] text-muted hover:border-fg hover:text-fg max-md:w-9 max-md:justify-center max-md:px-0 md:w-64',
    'aria-keyshortcuts': isMac() ? 'Meta+K' : 'Control+K',
    onClick: togglePalette,
    onPointerenter: preloadPalette,
    onFocus: preloadPalette,
  // name = the visible text (WCAG 2.5.3), kept for screen readers on narrow screens where only the icon shows
  }, icon('search'), h('span', { class: 'flex-1 truncate text-start max-md:sr-only' }, t('palette.open')),
  // the shortcut hint is announced through aria-keyshortcuts, not as part of the name
  h('span', { class: 'hidden items-center gap-0.5 md:flex', 'aria-hidden': 'true' }, h('kbd', { class: 'kbd' }, mod), h('kbd', { class: 'kbd' }, 'K')));
}

/** @returns {{el: HTMLElement, destroy: () => void}} */
export function createThemeButton() {
  const themeBtn = h('button', { type: 'button', class: 'btn btn-ghost btn-icon', 'aria-label': t('theme.label'), title: t('theme.label') });
  const renderThemeBtn = () => themeBtn.replaceChildren(icon(themeIcon(appStore.get().theme)));
  renderThemeBtn();
  const off = appStore.select('theme', renderThemeBtn);
  bindMenu(themeBtn, () => ['light', 'dark', 'system'].map((p) => ({
    label: t(`theme.${p}`), icon: themeIcon(p), checked: appStore.get().theme === p, onSelect: () => setTheme(p),
  })), { align: 'end', label: t('theme.label') });
  return { el: themeBtn, destroy: off };
}

/** Content width: capped at 1600px by default (see .view in app.css); "wide" uses the full window. */
export function createWidthButton() {
  const widthBtn = h('button', { type: 'button', class: 'btn btn-ghost btn-icon max-lg:hidden' });
  const renderWidthBtn = () => {
    const wide = document.documentElement.getAttribute('data-width') === 'full';
    const label = t(wide ? 'layout.widthLimited' : 'layout.widthFull');
    widthBtn.replaceChildren(icon(wide ? 'fold-horizontal' : 'unfold-horizontal'));
    widthBtn.setAttribute('aria-label', label);
    widthBtn.setAttribute('aria-pressed', String(wide));
    widthBtn.title = label;
  };
  widthBtn.addEventListener('click', () => {
    const wide = document.documentElement.getAttribute('data-width') !== 'full';
    if (wide) document.documentElement.setAttribute('data-width', 'full');
    else document.documentElement.removeAttribute('data-width');
    storage.set('layout.wide', wide);
    renderWidthBtn();
  });
  renderWidthBtn();
  return widthBtn;
}

export function createLanguageButton() {
  const langBtn = h('button', { type: 'button', class: 'btn btn-ghost btn-sm h-9 gap-1.5 max-sm:w-9 max-sm:px-0', title: t('lang.label') },
    icon('languages'), h('span', { class: 'sr-only' }, t('lang.label')), h('span', { class: 'hidden text-xs uppercase sm:inline' }, locale()));
  bindMenu(langBtn, () => LOCALES.map((l) => ({
    label: l.name, lang: l.code, checked: l.code === locale(), onSelect: () => changeLocale(l.code),
  })), { align: 'end', label: t('lang.label') });
  return langBtn;
}
