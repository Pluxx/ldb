/**
 * Toolbars whose labels make way before the buttons wrap onto a second row.
 * @module ui/toolbar
 */

/**
 * Long labels (e.g. German) first drop the low-priority ones (`tb-label-low`), then all `tb-label`s:
 * icon-only, the names stay in aria-label / title.
 * @param {HTMLElement} toolbar
 * @param {() => boolean} [hasRoom]  further condition, e.g. a usable search field
 * @returns {{update: () => void, dispose: () => void}}
 */
export function keepOnOneRow(toolbar, hasRoom = () => true) {
  const fits = () => {
    const items = [...toolbar.children].filter((c) => c.getClientRects().length);
    const rowBottom = items[0] ? items[0].getBoundingClientRect().bottom : 0;
    return !items.some((c) => c.getBoundingClientRect().top >= rowBottom) && hasRoom();
  };
  function update() {
    if (!toolbar.isConnected) return;
    toolbar.classList.remove('toolbar-compact-1', 'toolbar-compact-2');
    if (fits()) return;
    toolbar.classList.add('toolbar-compact-1');
    if (!fits()) toolbar.classList.add('toolbar-compact-2');
  }
  // next frame: update() changes the toolbar's own height, which an observer must not do in its callback
  const observer = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(() => requestAnimationFrame(update)) : null;
  observer?.observe(toolbar);
  return { update, dispose: () => observer?.disconnect() };
}
