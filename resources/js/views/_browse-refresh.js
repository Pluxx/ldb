/**
 * Auto-refresh of the browse tab (Off / 5 / 15 / 30 / 60 s, per visit, not saved): the toolbar
 * menu button and the timer. Paused while the tab is hidden, a request is running, a dialog is
 * open or the view says so (pending changes, open cell editor).
 * @module views/_browse-refresh
 */
import { h, cls } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { bindMenu } from '../ui/menu.js';
import { announce } from '../ui/toast.js';
import { t } from '../i18n/index.js';

const INTERVALS = [0, 5, 15, 30, 60]; // seconds; 0 = off

/**
 * @param {object} o
 * @param {HTMLElement} o.view  the timer rests while it is not in the document
 * @param {() => boolean} o.isBusy  the view can't be reloaded quietly right now
 * @param {() => void} o.onTick  reload
 */
export function createAutoRefresh({ view, isBusy, onTick }) {
  let interval = 0;
  let loading = false;
  let lastLoadAt = 0;

  // compact menu button (a radio list Off / 5 / 15 / 30 / 60 s); shows the interval and a dot while on
  const dot = h('span', { class: 'size-2 shrink-0 rounded-full', 'aria-hidden': 'true', hidden: true });
  const text = h('span', { class: 'text-[12px] tabular-nums', hidden: true });
  const button = h('button', { type: 'button', class: 'btn btn-sm max-sm:hidden', 'aria-label': t('browse.autoRefresh'), title: t('browse.autoRefresh') }, icon('timer'), text, dot);
  // phones (auto-refresh button hidden there): a dot on Refresh while auto-refresh is on
  const mobileDot = h('span', { class: 'pointer-events-none absolute end-0.5 top-0.5 size-1.5 rounded-full bg-accent sm:hidden', 'aria-hidden': 'true', hidden: true });

  const menuItems = () => [
    { header: t('browse.autoRefresh') },
    ...INTERVALS.map((sec) => ({ label: sec ? t('browse.autoEvery', { n: sec }) : t('browse.autoOff'), checked: interval === sec, onSelect: () => set(sec) })),
  ];
  bindMenu(button, menuItems, { align: 'end', label: t('browse.autoRefresh') });

  const isPaused = () => document.hidden || isBusy() || !!document.querySelector('dialog[open]');

  function update() {
    dot.hidden = !interval;
    text.hidden = !interval;
    button.classList.toggle('text-accent', !!interval);
    mobileDot.hidden = !interval;
    if (!interval) {
      button.title = t('browse.autoRefresh');
      button.setAttribute('aria-label', t('browse.autoRefresh'));
      return;
    }
    const paused = !loading && isPaused();
    const label = paused ? t('browse.autoPaused') : t('browse.autoActive', { n: interval });
    text.textContent = t('browse.autoShort', { n: interval });
    dot.className = cls('size-2 shrink-0 rounded-full', paused ? 'bg-subtle' : 'bg-accent motion-safe:animate-pulse');
    button.title = label;
    button.setAttribute('aria-label', label);
  }

  function set(sec) {
    interval = INTERVALS.includes(sec) ? sec : 0;
    lastLoadAt = Date.now();
    update();
    if (interval) announce(t('browse.autoActive', { n: interval }));
  }

  const timer = setInterval(() => {
    if (!interval || !view.isConnected) return;
    update();
    if (loading || isPaused() || Date.now() - lastLoadAt < interval * 1000) return;
    onTick();
  }, 1000);
  document.addEventListener('visibilitychange', update);

  return {
    button,
    mobileDot,
    menuItems,
    isOn: () => interval > 0,
    turnOff: () => set(0),
    loadStarted() { loading = true; },
    loadEnded() {
      loading = false;
      lastLoadAt = Date.now();
      update();
    },
    dispose() {
      document.removeEventListener('visibilitychange', update);
      clearInterval(timer);
    },
  };
}
