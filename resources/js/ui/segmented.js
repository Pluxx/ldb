/**
 * Choice of one among a few (role=radiogroup). The buttons stay when the choice changes, so the marker can glide
 * (`.segmented` in app.css) and the focus stays where it is.
 * @module ui/segmented
 */
import { h } from './dom.js';
import { icon } from './icons.js';

/**
 * @param {object} o
 * @param {string} o.label  accessible name of the group
 * @param {{id: string, label: string|Node, icon?: string, title?: string, name?: string}[]} o.items  name: accessible name when the label is cut
 * @param {string} o.value
 * @param {(id: string) => void} o.onPick
 * @returns {HTMLElement}
 */
export function createSegmented(o) {
  const buttons = o.items.map((it) => h('button', {
    type: 'button', role: 'radio', 'aria-checked': String(it.id === o.value), 'aria-label': it.name, title: it.title, class: 'group',
    onClick: (e) => {
      for (const b of buttons) b.setAttribute('aria-checked', String(b === e.currentTarget));
      o.onPick(it.id);
    },
  }, it.icon ? icon(it.icon) : null, it.label));
  return h('div', { class: 'segmented', role: 'radiogroup', 'aria-label': o.label }, buttons);
}
