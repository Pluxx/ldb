/**
 * Application shell: top bar (drawer toggle, logo, connection switcher, breadcrumbs, palette
 * trigger, theme and language pickers, logout) + sidebar + main outlet.
 * @module layout/shell
 */
import { h } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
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

  const logo = h('a', { href: '#/', class: 'flex shrink-0 items-center gap-2 rounded-md px-1 font-semibold tracking-tight', 'aria-label': 'LDB' },
    h('span', { class: 'flex size-7 items-center justify-center rounded-lg bg-accent text-accent-fg' }, icon('logo', 'size-4')),
    h('span', { class: 'hidden text-[15px] sm:inline' }, 'LDB'));

  const connection = createConnectionButton();
  const crumbs = h('ol', { class: 'flex min-w-0 items-center gap-1 text-[13px]' });
  const crumbNav = h('nav', { class: 'hidden min-w-0 md:flex', 'aria-label': t('topbar.breadcrumbs') }, crumbs);

  const theme = createThemeButton();
  offs.push(theme.destroy);
  const logoutBtn = h('button', { type: 'button', class: 'btn btn-ghost btn-icon', 'aria-label': t('topbar.logout'), title: t('topbar.logout'), onClick: () => logout().catch(toastError) }, icon('log-out'));

  const header = h('header', { class: 'app-header safe-x flex h-12 shrink-0 items-center gap-1.5 border-b border-border bg-surface px-2 pt-[env(safe-area-inset-top)] sm:gap-2 sm:px-3' },
    menuBtn, logo,
    h('span', { class: 'mx-1 hidden h-5 w-px bg-border sm:block', 'aria-hidden': 'true' }),
    connection.el, crumbNav,
    h('div', { class: 'flex-1' }),
    createPaletteButton(), theme.el, createWidthButton(), createLanguageButton(), logoutBtn);

  const versionBanner = createVersionBanner();
  const main = h('main', { id: 'main', tabindex: '-1', class: 'flex min-h-0 min-w-0 flex-1 flex-col overflow-hidden outline-none' });
  const skip = h('a', { href: '#main', class: 'sr-only focus:not-sr-only focus:fixed focus:start-2 focus:top-2 focus:z-[200] focus:rounded-md focus:bg-accent focus:px-3 focus:py-2 focus:text-accent-fg', onClick: (e) => { e.preventDefault(); main.focus(); } }, t('a11y.skipToContent'));

  const shell = h('div', { class: 'flex h-dvh flex-col bg-bg' },
    skip, header, versionBanner.el,
    h('div', { class: 'safe-x flex min-h-0 flex-1' }, sidebar.el, main));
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
