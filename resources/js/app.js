/**
 * LDB frontend entry: bootstraps locale, theme, auth status, palette and the router.
 * Dev build only (`npm run dev`): `?mock=1` in the page URL swaps the API transport for an in-browser mock
 * (resources/js/dev/mock-api.js, left out of the production build).
 * @module app
 */
import { api, setTransport, onAuthRequired, currentConn } from './api.js';
import { appStore, bus } from './store.js';
import { sanitizeNext, serverHint, swapConn } from './share.js';
import { setLocale, detectLocale, t } from './i18n/index.js';
import { h } from './ui/dom.js';
import { initMotion } from './ui/motion.js';
import { initTheme } from './ui/theme.js';
import { initScrollFocus } from './ui/scrollfocus.js';
import { errorState } from './ui/feedback.js';
import { toast, toastError } from './ui/toast.js';
import { startRouter, navigate, refresh, href, currentRoute, hasUnsavedChanges } from './router.js';
import { mountShell } from './layout/shell.js';
import { getCaps, clearCache } from './data.js';
import { noteTableOpened } from './nav/live.js';
import { setAuth, isReadOnly, envOf } from './session.js';
import { initPalette } from './palette.js';

let shell = null;
let root = null;
let loginAgain = null; // promise while its dialog is open
let lastConnection = null; // the one that expired

const authed = () => {
  const a = appStore.get().auth;
  return !!(a && a.authenticated && (a.connections || []).length);
};
const firstConn = () => appStore.get().auth?.connections?.[0]?.id;

/**
 * Deep link (or reload) into a connection that isn't open in this session → login screen with the
 * link as `next` (and the non-secret server hint `srv`); after login the same path is opened with
 * the new connection id (login.js).
 */
function reconnectTarget(route, srv = route.params.srv) {
  const next = sanitizeNext(location.hash);
  if (!next) return null;
  return href.login({ next, srv: srv || undefined, add: authed() ? 1 : undefined });
}

/** Connection that must enroll in 2FA first (`twofa_required` policy), if any. */
const enrollConn = () => (appStore.get().auth?.connections || []).find((c) => c.twofa_enroll);

/** The login page was opened, but another tab has logged in meanwhile: go on to the page that was asked for. */
function afterLogin({ next: wanted, srv }) {
  const next = sanitizeNext(wanted);
  if (!next) return href.server(firstConn());
  const isOpen = appStore.get().auth.connections.some((c) => next.split(/[/?]/)[2] === encodeURIComponent(String(c.id)));
  return isOpen ? `#${next}` : href.login({ next, srv, add: 1 }); // which connection to use is the user's choice
}

function guard(route) {
  if (route.name === 'login') {
    return authed() && !route.params.add ? afterLogin(route.params) : null;
  }
  if (!authed()) return (route.conn && reconnectTarget(route)) || href.login();
  const enroll = enrollConn();
  // The server refuses everything else (twofa_enroll_required) until 2FA is set up.
  if (enroll && !(route.name === 'security' && String(route.conn) === String(enroll.id))) return href.security(enroll.id);
  const conns = appStore.get().auth.connections;
  if (currentConn(route.conn) !== route.conn) return swapConn(location.hash, currentConn(route.conn));
  const known = conns.find((c) => String(c.id) === String(route.conn));
  // A shared link carries `srv` (preset id / driver): ids are per session, so a mismatch means another server.
  if (!known || (route.params.srv && serverHint(known) !== route.params.srv)) return reconnectTarget(route) || href.server(firstConn());
  return null;
}

async function mount(route) {
  appStore.set({ route });
  if (route.conn && route.db && route.table && authed()) noteTableOpened(route.conn, { db: route.db, schema: route.schema, name: route.table });
  if (!route.layout || enrollConn()) {
    // No shell (sidebar, overview requests) while 2FA enrollment is enforced.
    if (shell) { shell.destroy(); shell = null; }
    return root;
  }
  if (!shell) shell = mountShell(root);
  await shell.update(route);
  return shell.main;
}

async function context(route) {
  return { caps: route.conn && !enrollConn() ? await getCaps(route.conn) : {}, readOnly: route.conn ? isReadOnly(route.conn) : false };
}

/** The server dropped the session: log in again, in a dialog when the page holds input, else on the login page. */
async function sessionExpired() {
  if (loginAgain || location.hash.startsWith(href.login())) return; // several requests failed
  const route = currentRoute();
  if (!route) return;
  const auth = appStore.get().auth || {};
  const connection = (auth.connections || []).find((c) => String(c.id) === String(currentConn(route.conn)));
  setAuth({ ...auth, authenticated: false, connections: [] });
  clearCache();
  if (connection) lastConnection = connection;
  if (lastConnection && (hasUnsavedChanges() || document.querySelector('dialog[open]'))) {
    loginAgain = import('./views/_login-again.js').then((m) => m.loginAgain(route.conn, lastConnection)).catch(toastError);
    await loginAgain;
    loginAgain = null;
    return;
  }
  toast.warning(t('auth.sessionExpired'));
  navigate(reconnectTarget(route, serverHint(connection)) || href.login(), { force: true });
}

async function boot() {
  root = document.getElementById('app');
  if (!root) {
    root = h('div', { id: 'app' });
    document.body.appendChild(root);
  }
  if (__DEV__ && location.search.includes('mock=1')) {
    const mock = await import('./dev/mock-api.js');
    setTransport(mock.transport);
  }
  const statusRequest = api('auth.status', {}, { silentAuth: true });
  statusRequest.catch(() => {}); // handled below, after the language has loaded
  try {
    await setLocale(detectLocale(), { persist: false });
  } catch { // no texts, so no translated message either
    root.replaceChildren(h('main', { class: 'space-y-3 p-6', role: 'alert' },
      h('p', {}, 'LDB could not be loaded completely.'),
      h('button', { type: 'button', class: 'btn', onClick: () => location.reload() }, 'Reload')));
    return;
  }
  initMotion();
  initTheme();
  initScrollFocus();
  initPalette();

  let status;
  try {
    status = await statusRequest;
  } catch (e) {
    root.replaceChildren(h('div', { class: 'flex h-dvh items-center justify-center' }, errorState(e, { onRetry: () => location.reload() })));
    return;
  }
  setAuth(status);

  onAuthRequired(sessionExpired);

  bus.on('locale:changed', () => {
    if (shell) { shell.destroy(); shell = null; }
    refresh();
  });

  startRouter({
    guard,
    mount,
    context,
    // Tab title prefix for connections tagged production/staging/…, e.g. "[Production] users · LDB".
    titlePrefix: (route) => {
      const env = route.conn ? envOf(route.conn) : null;
      return env ? `[${t(`env.${env}`)}] ` : '';
    },
    fallback: () => (authed() ? href.server(firstConn()) : href.login()),
  });
}

boot();
