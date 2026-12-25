/**
 * Theme handling: 'light' | 'dark' | 'system' preference → data-theme on <html>.
 * (theme.js, loaded before paint, applies the stored preference initially.)
 * @module ui/theme
 */
import { appStore, storage } from '../store.js';
import { t } from '../i18n/index.js';
import { reducedMotion } from './dom.js';
import { motionRefused, toggleMotion } from './motion.js';

const media = window.matchMedia('(prefers-color-scheme: dark)');

/** Resolve a preference to the concrete theme. */
const resolveTheme = (pref) => (pref === 'light' || pref === 'dark' ? pref : media.matches ? 'dark' : 'light');

/** Last theme asked for: <html> shows it only once the browser has started the fade. */
let requested = null;

/**
 * Show the theme of a preference. The old page fades into the new one as a whole; meanwhile `data-switching` keeps its parts
 * from fading at their own pace. A fade moves nothing, so "reduce motion" of the system doesn't switch it off.
 */
function apply(pref) {
  const root = document.documentElement;
  const theme = resolveTheme(pref);
  if (requested === theme) return;
  requested = theme;
  const update = () => { root.dataset.theme = theme; };
  if (!document.startViewTransition || motionRefused()) { update(); return; }
  root.dataset.switching = '';
  const { ready, finished } = document.startViewTransition(update);
  ready.catch(() => {}); // skipped (e.g. hidden tab): the theme has changed all the same
  finished.catch(() => {}).then(() => { if (requested === theme) delete root.dataset.switching; }); // else the next fade is running
}

/**
 * Set and persist the theme preference.
 * @param {'light'|'dark'|'system'} pref
 */
export function setTheme(pref) {
  storage.set('theme', pref);
  appStore.set({ theme: pref });
  apply(pref);
}

/** Cycle light → dark → system. */
export function cycleTheme() {
  const order = ['light', 'dark', 'system'];
  const cur = appStore.get().theme;
  setTheme(order[(order.indexOf(cur) + 1) % order.length]);
}

/** Apply the current preference and follow OS changes while on 'system'. */
export function initTheme() {
  requested = resolveTheme(appStore.get().theme);
  document.documentElement.dataset.theme = requested;
  media.addEventListener?.('change', () => { if (appStore.get().theme === 'system') apply('system'); });
}

/** Icon name for a theme preference. */
export const themeIcon = (pref) => (pref === 'light' ? 'sun' : pref === 'dark' ? 'moon' : 'monitor');

/** Entries of the theme menu: the themes and the switch for animations. */
export const themeItems = () => [
  ...['light', 'dark', 'system'].map((p) => ({ label: t(`theme.${p}`), icon: themeIcon(p), checked: appStore.get().theme === p, onSelect: () => setTheme(p) })),
  { separator: true },
  { label: t('theme.motion'), icon: 'zap', checked: !reducedMotion(), toggle: true, onSelect: toggleMotion },
];
