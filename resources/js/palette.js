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

/**
 * Keep what is typed while the code loads: it is meant for the palette, not for the field behind it.
 * @returns {() => string}  stop, returns the text
 */
function catchTyping() {
  let text = '';
  const onKeydown = (e) => {
    const isShortcut = (e.ctrlKey || e.metaKey || e.altKey) && !e.getModifierState('AltGraph'); // AltGr types @, € …
    if (isShortcut || ([...e.key].length !== 1 && e.key !== 'Backspace')) return;
    e.preventDefault();
    e.stopPropagation();
    text = e.key === 'Backspace' ? [...text].slice(0, -1).join('') : text + e.key;
  };
  document.addEventListener('keydown', onKeydown, true);
  return () => {
    document.removeEventListener('keydown', onKeydown, true);
    return text;
  };
}

/** Open the palette, or close it when it is open. */
export async function togglePalette() {
  const stopCatching = catchTyping();
  try {
    const [ui, { paletteItems }] = await load();
    const opened = ui.togglePalette(paletteItems); // has the focus from here on
    const text = stopCatching();
    if (text && document.activeElement?.matches('dialog [role=combobox]')) {
      document.activeElement.value = text;
      document.activeElement.dispatchEvent(new Event('input'));
    }
    await opened;
  } catch {
    stopCatching();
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
