/**
 * Handle for the sidebar width (desktop): drag, click (next size) or arrow keys, RTL aware, remembered.
 * @module layout/_sidebar-resizer
 */
import { h, dragPointer } from '../ui/dom.js';
import { t } from '../i18n/index.js';
import { storage } from '../store.js';

const MIN = 200;
const MAX = 520;
const clamp = (w) => Math.max(MIN, Math.min(MAX, w));
const STOPS = [MIN, 264, 360, MAX]; // a click without dragging steps through these

/** @returns {HTMLElement} */
export function createSidebarResizer() {
  let width = clamp(Number(storage.get('sidebarWidth', 264)) || 264);
  const apply = () => document.documentElement.style.setProperty('--o-sidebar-w', `${width}px`);
  const resize = (w) => { width = clamp(w); apply(); };
  const save = () => { storage.set('sidebarWidth', width); resizer.setAttribute('aria-valuenow', String(width)); };
  const isRtl = () => document.documentElement.dir === 'rtl';
  apply();
  const resizer = h('div', {
    role: 'separator', 'aria-orientation': 'vertical', 'aria-label': t('sidebar.resize'), title: t('a11y.resizeCycle'), tabindex: '0',
    'aria-valuemin': String(MIN), 'aria-valuemax': String(MAX), 'aria-valuenow': String(width),
    class: 'absolute inset-y-0 -end-1 z-10 sidebar-word hidden w-2 cursor-col-resize touch-none after:absolute after:inset-y-0 after:start-[3px] after:w-px hover:after:w-0.5 hover:after:bg-accent focus-visible:after:bg-accent lg:block',
    onPointerdown: (e) => {
      const start = width;
      const mul = isRtl() ? -1 : 1;
      dragPointer(e, (dx) => resize(start + dx * mul), (dragged) => {
        if (!dragged) resize(STOPS.find((w) => w > width) ?? MIN);
        save();
      });
    },
    onKeydown: (e) => {
      if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
      e.preventDefault();
      const step = e.shiftKey ? 40 : 16;
      const grow = (e.key === 'ArrowRight') !== isRtl();
      resize(width + (grow ? step : -step));
      save();
    },
  });
  return resizer;
}
