/**
 * Short note in the title of a browser tab in the background, e.g. "✓ 12 rows · SQL · LDB".
 * @module ui/titlenote
 */
let original = null;

/** Show the note until the user comes back to the tab; does nothing while the tab is visible. */
export function noteInTitle(text) {
  if (!document.hidden) return;
  if (original === null) {
    original = document.title;
    document.addEventListener('visibilitychange', clearTitleNote, { once: true });
  }
  document.title = `${text} · ${original}`;
}

export function clearTitleNote() {
  if (original !== null) document.title = original;
  original = null;
}
