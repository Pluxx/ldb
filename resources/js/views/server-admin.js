/**
 * Server administration (route #/c/{conn}/server/{tab}): tabs Variables (searchable, grouped by
 * prefix, copy), Status (KPIs + searchable list), Processes (auto-refresh, hide sleeping, long
 * query highlight, kill), Users (list, grants, create / change password / drop), Charsets,
 * Collations, Engines. Tabs the driver does not support (capabilities) are hidden.
 */
import { h, setChildren } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { createTabs } from '../ui/tabs.js';
import { skeleton, errorState, emptyState } from '../ui/feedback.js';
import { t } from '../i18n/index.js';
import { href, navigate } from '../router.js';
import { getOverview } from '../data.js';
import { variablesTab, statusTab, simpleListTab } from './_admin-lists.js';
import { processesTab } from './_admin-processes.js';
import { usersTab } from './_admin-users.js';

const TABS = [
  { id: 'variables', icon: 'sliders', cap: 'variables' },
  { id: 'status', icon: 'gauge', cap: 'status' },
  { id: 'monitor', icon: 'chart-line', cap: 'monitor' }, // own route/view: views/server-monitor.js
  { id: 'processes', icon: 'activity', cap: 'processes' },
  { id: 'users', icon: 'users', cap: 'users' },
  { id: 'charsets', icon: 'languages', cap: 'charsets' },
  { id: 'collations', icon: 'arrow-up-down', cap: 'collations' },
  { id: 'engines', icon: 'layers', cap: 'engines' },
];

let cleanup = [];
let gen = 0; // render generation: a render that awaited past its destroy() stops there

export default {
  title: (ctx) => (TABS.some((x) => x.id === ctx.tab) ? t(`nav.${ctx.tab}`) : t('nav.serverAdmin')),

  async render(el, ctx) {
    this.destroy();
    const myGen = gen;
    const { conn, caps } = ctx;
    const available = TABS.filter((x) => caps[x.cap]);
    if (!available.length) {
      el.replaceChildren(emptyState({ icon: 'server', title: t('admin.unsupported') }));
      return;
    }
    if (!available.some((x) => x.id === ctx.tab)) { navigate(href.serverTab(conn, available[0].id), { replace: true }); return; }
    const overview = await getOverview(conn).catch(() => null);
    if (myGen !== gen) return;
    const driver = overview?.info?.driver || '';

    const tabs = createTabs({
      items: available.map((x) => ({ id: x.id, label: t(`nav.${x.id}`), icon: x.icon, href: href.serverTab(conn, x.id) })),
      active: ctx.tab,
      ariaLabel: t('nav.serverAdmin'),
      className: 'px-2 sm:px-4',
    });
    const body = h('div', { class: 'w-full space-y-4 p-4 sm:p-6' }, skeleton({ rows: 8 }));
    el.replaceChildren(
      h('div', { class: 'border-b border-border bg-surface' },
        h('div', { class: 'flex items-center gap-2 px-4 pt-3' },
          icon('server', 'text-muted'),
          h('h1', { class: 'truncate text-[15px] font-semibold' }, t('nav.serverAdmin')),
          h('a', { href: href.server(conn), class: 'btn btn-ghost btn-sm ms-auto' }, icon('arrow-left'), h('span', { class: 'max-sm:sr-only' }, t('nav.server')))),
        tabs.el),
      tabs.panel(h('div', { class: 'min-h-0 flex-1 overflow-auto' }, body)));
    tabs.el.classList.remove('border-b');

    // Read-only connection: no kill / user changes (the server refuses them with 403 read_only).
    const c = { conn, caps: ctx.readOnly ? { ...caps, kill: false } : caps, driver, readOnly: !!ctx.readOnly, onCleanup: (f) => { if (myGen === gen) cleanup.push(f); else f(); } };
    try {
      if (ctx.tab === 'variables') await variablesTab(body, c);
      else if (ctx.tab === 'status') await statusTab(body, c);
      else if (ctx.tab === 'processes') await processesTab(body, c);
      else if (ctx.tab === 'users') await usersTab(body, c);
      else await simpleListTab(body, c, ctx.tab);
    } catch (e) {
      if (myGen !== gen) return;
      setChildren(body, errorState(e, { onRetry: () => this.render(el, ctx) }));
    }
  },

  destroy() {
    gen++;
    cleanup.forEach((f) => f());
    cleanup = [];
  },
};
