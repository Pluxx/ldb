/**
 * Accessible tab strip (role=tablist, roving tabindex, arrow keys, optional close/add buttons,
 * links instead of buttons when `href` is given). Scrolls horizontally on small screens.
 * @module ui/tabs
 */
import { h, cls, uid, reducedMotion } from './dom.js';
import { EASE } from './motion.js';
import { icon } from './icons.js';
import { t } from '../i18n/index.js';

/**
 * @typedef {object} TabItem
 * @property {string} id
 * @property {string} label
 * @property {string} [icon]
 * @property {string} [href]      navigate instead of calling onSelect
 * @property {boolean} [closable]
 * @property {string|number} [badge]
 * @property {string} [title]     tooltip
 * @property {string} [dir]       label direction (e.g. 'auto' for user-named tabs)
 */

/**
 * Create a tab strip.
 * @param {object} o
 * @param {TabItem[]} o.items
 * @param {string} [o.active]
 * @param {string} [o.from]      previously active tab (link tabs are rebuilt per route): the marker glides from it
 * @param {(id: string) => void} [o.onSelect]
 * @param {(id: string) => void} [o.onClose]
 * @param {() => void} [o.onAdd]       shows a "+" button
 * @param {(id: string) => void} [o.onDblClick]  e.g. rename
 * @param {string} [o.ariaLabel]
 * @param {'line'|'segments'} [o.variant='line']
 * @param {string} [o.className]
 * @returns {{el: HTMLElement, setItems: (items: TabItem[], active?: string) => void,
 *   setActive: (id: string) => void, getActive: () => string|undefined,
 *   panel: (el: HTMLElement) => HTMLElement}}  panel() marks el as the tabpanel of the active tab
 */
export function createTabs(o) {
  let items = o.items;
  let active = o.active ?? items[0]?.id;
  const segments = o.variant === 'segments';
  const pid = uid('tab');
  const tabId = (id) => `${pid}-${id}`;
  let panelEl = null;
  const list = h('div', { role: 'tablist', 'aria-label': o.ariaLabel, class: cls('min-w-0 overflow-x-auto [scrollbar-width:none]', segments ? 'segmented flex-nowrap' : 'tabs flex') });
  const el = h('div', { class: cls('flex min-w-0 items-center gap-1', !segments && 'border-b border-border', o.className) }, list);
  // A button inside a tab cannot be reached by every assistive technology: the x in a tab is for the
  // mouse, this one (visible on focus) and the Delete key close the active tab.
  const closeBtn = o.onClose ? h('button', { type: 'button', class: 'btn btn-sm shrink-0 not-focus:sr-only', onClick: () => o.onClose(active) }) : null;
  if (closeBtn) el.appendChild(closeBtn);
  if (o.onAdd) {
    el.appendChild(h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon shrink-0', 'aria-label': t('tabs.add'), title: t('tabs.add'), onClick: () => o.onAdd() }, icon('plus')));
  }

  const tabOf = (id) => list.querySelector(`[data-id="${CSS.escape(id)}"]`);

  /** On narrow screens the active tab may lie outside of the strip. */
  const reveal = () => tabOf(active)?.scrollIntoView({ block: 'nearest', inline: 'nearest' });

  /** A new strip: its marker starts at the old tab and glides on. */
  function glideFrom(id) {
    const tabs = [tabOf(id), tabOf(active)];
    if (tabs.includes(null) || reducedMotion()) return;
    const inset = 0.7 * parseFloat(getComputedStyle(document.documentElement).fontSize); // as in app.css
    // Both ends in px: Firefox cannot animate to a position that comes from an anchor.
    const frames = tabs.map((tab) => ({
      left: `${tab.offsetLeft + inset}px`,
      right: `${list.clientWidth - tab.offsetLeft - tab.offsetWidth + inset}px`,
    }));
    list.animate(frames, { pseudoElement: '::before', duration: 500, easing: EASE });
  }

  function render() {
    const hadFocus = list.contains(document.activeElement);
    list.replaceChildren();
    for (const it of items) {
      const selected = it.id === active;
      const attrs = {
        role: 'tab',
        id: tabId(it.id),
        'aria-keyshortcuts': it.closable && o.onClose ? 'Delete' : null,
        'aria-controls': panelEl?.id,
        'aria-selected': String(selected),
        tabindex: selected ? '0' : '-1',
        class: segments ? null : 'tab',
        title: it.title,
        'data-id': it.id,
        onKeydown: (e) => keynav(e, it.id),
        onDblclick: o.onDblClick ? () => o.onDblClick(it.id) : null,
        onAuxclick: it.closable && o.onClose ? (e) => { if (e.button === 1) { e.preventDefault(); o.onClose(it.id); } } : null,
      };
      const children = [
        it.icon ? icon(it.icon, 'size-3.5') : null,
        h('span', { class: 'max-w-[14rem] truncate', dir: it.dir }, it.label),
        it.badge !== undefined && it.badge !== null && it.badge !== '' ? h('span', { class: 'text-xs font-normal text-subtle' }, String(it.badge)) : null,
      ];
      const tab = it.href
        ? h('a', { ...attrs, href: it.href }, children)
        : h('button', { ...attrs, type: 'button', onClick: () => select(it.id) }, children);
      if (it.closable && o.onClose) {
        tab.appendChild(h('span', {
          'aria-hidden': 'true', class: 'ms-1 -me-1.5 inline-flex size-6 items-center justify-center rounded-sm text-muted transition-colors hover:bg-surface-3 hover:text-fg',
          title: t('tabs.close', { name: it.label }),
          onClick: (e) => { e.stopPropagation(); e.preventDefault(); o.onClose(it.id); },
        }, icon('x', 'size-3')));
      }
      list.appendChild(tab);
    }
    reveal();
    if (hadFocus) list.querySelector('[aria-selected="true"]')?.focus({ preventScroll: true });
    const current = items.find((it) => it.id === active);
    if (closeBtn) { closeBtn.hidden = !current?.closable; closeBtn.textContent = current ? t('tabs.close', { name: current.label }) : ''; }
    if (panelEl) panelEl.setAttribute('aria-labelledby', tabId(active));
  }

  function select(id) {
    if (id === active) return;
    active = id;
    render();
    o.onSelect?.(id);
  }

  function keynav(e, id) {
    const idx = items.findIndex((x) => x.id === id);
    const rtl = document.documentElement.dir === 'rtl';
    let next = null;
    if (e.key === (rtl ? 'ArrowLeft' : 'ArrowRight')) next = items[(idx + 1) % items.length];
    else if (e.key === (rtl ? 'ArrowRight' : 'ArrowLeft')) next = items[(idx - 1 + items.length) % items.length];
    else if (e.key === 'Home') next = items[0];
    else if (e.key === 'End') next = items[items.length - 1];
    else if (e.key === 'Delete' && o.onClose && items[idx].closable) { o.onClose(id); return; }
    if (!next) return;
    e.preventDefault();
    if (next.href) { tabOf(next.id)?.focus(); return; }
    select(next.id);
    tabOf(next.id)?.focus();
  }

  render();
  requestAnimationFrame(() => { // now it is in the page
    reveal();
    if (o.from !== undefined && o.from !== active) glideFrom(o.from);
  });
  return {
    el,
    setItems(newItems, newActive) {
      items = newItems;
      if (newActive !== undefined) active = newActive;
      if (!items.some((x) => x.id === active)) active = items[0]?.id;
      render();
    },
    setActive(id) { active = id; render(); },
    getActive: () => active,
    panel(p) {
      panelEl = p;
      if (!p.id) p.id = `${pid}-panel`;
      p.setAttribute('role', 'tabpanel');
      render();
      return p;
    },
  };
}
