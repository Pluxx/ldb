/**
 * Overview of the keyboard shortcuts (F1, command palette).
 * @module ui/shortcuts
 */
import { h, isMac } from './dom.js';
import { openModal } from './modal.js';
import { t } from '../i18n/index.js';

/** [keys, what they do]; "Mod" is Cmd on macOS, else Ctrl. */
const groups = () => [
  [null, null, [
    ['F1', t('shortcuts.title')],
    ['Mod+K', t('palette.label')],
    ['Shift+F10', t('common.more')],
  ]],
  [t('editor.label'), t('a11y.editorHint'), [
    ['Mod+Enter', t('sql.runStatement')],
    ['Mod+Shift+Enter', t('sql.runAll')],
    ['Esc', t('sql.stop')],
    ['Ctrl+Space', t('a11y.suggestions')],
    ['Mod+Shift+F', t('sql.format')],
    ['Mod+/', t('shortcuts.comment')],
    ['Mod+Shift+S', t('savedQueries.saveHint')],
  ]],
  [t('table.tab.browse'), t('a11y.gridHint'), [
    ['F2', t('browse.edit')],
    ['Mod+A', t('grid.selectAll')],
    ['Mod+C', t('common.copy')],
    ['Del', t('browse.delete')],
    ['Esc', t('browse.pending.revertCell')],
    ['Mod+S', t('browse.pending.review')],
  ]],
];

const keyCaps = (keys) => h('span', { class: 'flex shrink-0 gap-1', dir: 'ltr' },
  keys.split('+').map((k) => h('kbd', { class: 'kbd' }, k === 'Mod' ? (isMac() ? '⌘' : 'Ctrl') : k)));

export function openShortcuts() {
  if (document.querySelector('dialog[open]')) return;
  openModal({
    title: t('shortcuts.title'),
    size: 'md',
    body: h('div', { class: 'grid gap-5' }, groups().map(([title, hint, rows]) => h('section', {},
      title ? h('h3', { class: 'mb-1 text-[13.5px] font-semibold' }, title) : null,
      h('dl', {}, rows.map(([keys, label]) => h('div', { class: 'flex items-center justify-between gap-4 border-b border-border py-1.5 text-[13px]' },
        h('dt', { class: 'min-w-0' }, label), h('dd', {}, keyCaps(keys))))),
      hint ? h('p', { class: 'help mt-2' }, hint) : null))),
  });
}
