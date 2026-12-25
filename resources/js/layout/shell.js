/**
 * Application shell: full-height sidebar beside the top bar (drawer toggle, connection switcher, breadcrumbs,
 * palette trigger, theme and language pickers, logout) and the main outlet.
 * @module layout/shell
 */
import { h } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { logo } from '../ui/logo.js';
import { toastError } from '../ui/toast.js';
import { t } from '../i18n/index.js';
import { appStore } from '../store.js';
import { createSidebar } from './sidebar.js';
import { logout, envOf } from '../session.js';
import { createConnectionButton, createLanguageButton, createPaletteButton, createThemeButton, createWidthButton, crumbsFor } from './_topbar.js';
import { createVersionBanner } from './_version-banner.js';

/** Mirror the current connection's environment tag on <html data-env> (drives the top stripe). */
function setEnvAttr(env) {
  if (env) document.documentElement.dataset.env = env;
  else delete document.documentElement.dataset.env;
}

/**
 * Mount the shell into a root element.
 * @param {HTMLElement} root
 * @returns {{main: HTMLElement, update: (route: object) => Promise<void>, destroy: () => void}}
 */
export function mountShell(root) {
  const offs = [];
  const sidebar = createSidebar();

  // ----- top bar pieces
  const menuBtn = h('button', {
    type: 'button', class: 'btn btn-ghost btn-icon lg:hidden', 'aria-label': t('topbar.toggleSidebar'),
    'aria-controls': 'sidebar', 'aria-expanded': 'false',
    onClick: () => appStore.set({ sidebarOpen: !appStore.get().sidebarOpen }),
  }, icon('menu'));
  offs.push(appStore.select('sidebarOpen', (open) => menuBtn.setAttribute('aria-expanded', String(open))));

  // on wide screens the logo is at the top of the sidebar
  const home = h('a', { href: '#/', class: 'flex shrink-0 items-center rounded-md px-1 lg:hidden', 'aria-label': 'LDB' }, logo('size-[28px]'));

  const connection = createConnectionButton();
  const crumbs = h('ol', { class: 'flex min-w-0 items-center gap-1 text-[13px]' });
  const crumbNav = h('nav', { class: 'hidden min-w-0 md:flex', 'aria-label': t('topbar.breadcrumbs') }, crumbs);

  const theme = createThemeButton();
  offs.push(theme.destroy);
  const logoutBtn = h('button', { type: 'button', class: 'btn btn-ghost btn-icon', 'aria-label': t('topbar.logout'), title: t('topbar.logout'), onClick: () => logout().catch(toastError) }, icon('log-out'));

  const header = h('header', { class: 'safe-x flex h-14 shrink-0 items-center gap-1 border-b border-border bg-surface px-2 pt-[env(safe-area-inset-top)] sm:gap-1.5 sm:px-4' },
    menuBtn, home,
    connection.el, crumbNav,
    h('div', { class: 'flex-1' }),
    createPaletteButton(), theme.el, createWidthButton(), createLanguageButton(), logoutBtn);

  const versionBanner = createVersionBanner();
  const main = h('main', { id: 'main', tabindex: '-1', class: 'flex min-h-0 min-w-0 flex-1 flex-col overflow-hidden outline-none' });
  const skip = h('a', { href: '#main', class: 'sr-only focus:not-sr-only focus:fixed focus:start-2 focus:top-2 focus:z-[200] focus:rounded-md focus:bg-accent-fill focus:px-3 focus:py-2 focus:text-accent-fg', onClick: (e) => { e.preventDefault(); main.focus(); } }, t('a11y.skipToContent'));

  // relative + clip: screen-reader texts (absolute) far down in a scrolled list must not make the page itself scroll
  const shell = h('div', { class: 'app-shell relative flex h-dvh overflow-clip bg-bg' },
    skip, sidebar.el,
    h('div', { class: 'flex min-w-0 flex-1 flex-col' }, header, versionBanner.el, h('div', { class: 'safe-x flex min-h-0 flex-1' }, main)));
  root.replaceChildren(shell);

  return {
    main,
    async update(route) {
      const { auth } = appStore.get();
      const c = (auth?.connections || []).find((x) => String(x.id) === String(route.conn));
      connection.update(c);
      setEnvAttr(envOf(c || {}));
      crumbs.replaceChildren(...crumbsFor(route));
      versionBanner.update(c);
      sidebar.update(route).catch((e) => console.error(e));
    },
    destroy() {
      setEnvAttr(null);
      offs.forEach((f) => f());
      sidebar.destroy();
    },
  };
}
