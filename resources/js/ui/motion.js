/**
 * Animations on or off, and the ones that styles alone cannot do. Curves and times are in app.css.
 * They follow "reduce motion" of the system until someone chooses in the theme menu: a desktop switches them off for every
 * program in a remote session, for example. (theme.js applies the choice before the first paint.)
 * @module ui/motion
 */
import { storage } from '../store.js';
import { reducedMotion } from './dom.js';

/** --o-ease, for animations started here. */
export const EASE = 'cubic-bezier(.2, 0, 0, 1)';

const reduce = window.matchMedia('(prefers-reduced-motion: reduce)');
const choice = () => { const v = storage.get('motion'); return v === 'on' || v === 'off' ? v : null; };
let own = choice(); // kept here too: storage may be blocked

function show() {
  document.documentElement.dataset.motion = own || (reduce.matches ? 'off' : 'on');
}

/** Follow the system as long as nothing is chosen. Call once. */
export function initMotion() {
  show();
  reduce.addEventListener('change', show);
}

/** Switch animations on or off; the choice of the system is not stored. */
export function toggleMotion() {
  const on = reducedMotion();
  own = on === !reduce.matches ? null : on ? 'on' : 'off';
  if (own) storage.set('motion', own); else storage.remove('motion');
  show();
}

/** Switched off here, not only by the system: then not even the theme fades. */
export const motionRefused = () => own === 'off';

/**
 * Change a list and let the elements that stay glide to their new place.
 * @param {HTMLElement} list
 * @param {() => void} change
 */
export function glide(list, change) {
  if (reducedMotion()) { change(); return; }
  const before = new Map([...list.children].map((el) => [el, el.getBoundingClientRect().top]));
  change();
  for (const [el, top] of before) {
    const dy = el.isConnected && !el.inert ? top - el.getBoundingClientRect().top : 0;
    if (dy) el.animate({ translate: [`0 ${dy}px`, '0 0'] }, { duration: 500, easing: 'cubic-bezier(.33, 1, .68, 1)' });
  }
}
