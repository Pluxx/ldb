/**
 * Opens the command palette and the shortcut overview. Their code is loaded on first use, not with the start page.
 * @module palette
 */
import { modKey } from './ui/dom.js';
import { toast } from './ui/toast.js';
import { t } from './i18n/index.js';

const load = () => Promise.all([import('./ui/palette.js'), import('./palette-items.js')]);

/** Fetch the code when the palette is about to be opened, so that opening it does not wait. */
export const preloadPalette = () => { load().catch(() => {}); }; // reported when it is opened

/** Open the palette, or close it when it is open. */
export async function togglePalette() {
  try {
    const [ui, { paletteItems }] = await load();
    await ui.togglePalette(paletteItems);
  } catch {
    toast.error(t('common.loadFailed'));
  }
}

/** Install the global shortcuts Ctrl/Cmd+K and F1. Call once. */
export function initPalette() {
  window.addEventListener('keydown', (e) => {
    if (e.key === 'Control' || e.key === 'Meta') preloadPalette();
    if (modKey(e) && !e.shiftKey && !e.altKey && (e.key === 'k' || e.key === 'K')) {
      e.preventDefault();
      togglePalette();
    }
    if (e.key === 'F1' && !modKey(e) && !e.shiftKey && !e.altKey) {
      e.preventDefault();
      import('./ui/shortcuts.js').then((m) => m.openShortcuts()).catch(() => toast.error(t('common.loadFailed')));
    }
  });
}
