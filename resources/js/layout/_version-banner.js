/**
 * Dismissible warning for servers older than the supported minimum (ServerVersion.php).
 * @module layout/_version-banner
 */
import { h } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { t } from '../i18n/index.js';
import { storage } from '../store.js';
import { getOverview } from '../data.js';

const PRODUCTS = { mysql: 'MySQL', mariadb: 'MariaDB', pgsql: 'PostgreSQL', sqlsrv: 'SQL Server', sqlite: 'SQLite' };

/**
 * Version support of a connection: from the login metadata, else (sessions from before the field
 * existed) from server.overview. Resolves to null when the server version is supported.
 * @returns {Promise<{product: string, version: string, min: string, key: string}|null>}
 */
async function unsupportedVersion(c) {
  if (!c) return null;
  let info = c;
  if (c.version_supported === undefined) {
    const ov = await getOverview(c.id).catch(() => null);
    if (!ov?.info) return null;
    info = ov.info;
  }
  if (info.version_supported !== false) return null;
  const flavor = info.version_flavor || c.driver;
  return {
    product: PRODUCTS[flavor] || flavor || '',
    version: String(info.version_number || info.version || c.version || ''),
    min: String(info.min_version ?? ''),
    // dismissal is remembered per server and version (connection ids change per session)
    key: `versionWarn.${[c.driver, c.server || c.host || c.database || '', c.version || info.version || ''].join('|')}`,
  };
}

/** @returns {{el: HTMLElement, update: (connection: object|undefined) => Promise<void>}} */
export function createVersionBanner() {
  const el = h('div', { class: 'safe-x border-b border-warning/30 bg-warning/10 px-3 py-2 text-[13px] text-fg', role: 'status', hidden: true });
  let seq = 0;
  const hide = () => { el.hidden = true; el.replaceChildren(); };
  return {
    el,
    /** Show or hide the warning for a connection. */
    async update(c) {
      const mine = ++seq;
      const u = await unsupportedVersion(c).catch(() => null);
      if (mine !== seq) return;
      if (!u || storage.get(u.key)) { hide(); return; }
      const dismiss = h('button', {
        type: 'button', class: 'btn btn-ghost btn-sm btn-icon -my-1 shrink-0', 'aria-label': t('version.dismiss'), title: t('version.dismiss'),
        onClick: () => { storage.set(u.key, 1); hide(); },
      }, icon('x'));
      el.replaceChildren(h('div', { class: 'flex items-start gap-2' },
        icon('warning', 'mt-0.5 shrink-0 text-warning'),
        h('div', { class: 'min-w-0 flex-1', dir: 'auto' },
          h('span', { class: 'font-medium' }, t('version.unsupported')), ' ',
          h('span', { class: 'text-muted' }, t('version.unsupportedDetail', { product: u.product, version: u.version, min: u.min }))),
        dismiss));
      el.hidden = false;
    },
  };
}
