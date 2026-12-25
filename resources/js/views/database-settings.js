/**
 * Database settings / operations (#/c/{conn}/db/{db}/settings): overview of the database-level
 * settings (db.info) and, per driver capability, changes through db.alter / db.copy with SQL
 * review: MySQL default charset + collation (optionally converting tables), PostgreSQL owner /
 * comment / connection limit, SQLite PRAGMAs, SQL Server collation, rename / copy / move and
 * the danger zone (drop database). Read-only connections only see the overview.
 */
import { h, cls } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { skeleton, errorState, callout, refreshButton } from '../ui/feedback.js';
import { t, fmtNumber, fmtBytes } from '../i18n/index.js';
import { api } from '../api.js';
import { href } from '../router.js';
import { isSystemDatabase } from '../session.js';
import { card, settingsForm } from './_database-forms.js';
import { renameCopyCard, dangerZone } from './_database-ops.js';

const yesNo = (b) => (b ? t('dbOps.yes') : t('dbOps.no'));

/** Overview facts per engine: [label, value, {mono, wide, wrap, warn}]; undefined values are left out. */
function overviewFacts(info) {
  const S = info.settings;
  switch (info.driver) {
    case 'mysql': return [
      [t('dbOps.info.charset'), S.charset, { mono: true }],
      [t('dbOps.info.collation'), S.collation, { mono: true }],
      [t('dbOps.info.tables'), fmtNumber(info.table_count)],
      [t('dbOps.info.views'), fmtNumber(info.view_count)],
      [t('dbOps.info.size'), fmtBytes(info.size || 0)],
      [t('dbOps.info.objects'), t('dbOps.info.objectsValue', { routines: fmtNumber(info.objects?.routines || 0), triggers: fmtNumber(info.objects?.triggers || 0), events: fmtNumber(info.objects?.events || 0) })],
      [t('dbOps.info.differing'), info.differing_tables ? `${t('dbOps.info.tables')}: ${fmtNumber(info.differing_tables)} · ${t('structure.columns')}: ${fmtNumber(info.differing_columns)}` : t('dbOps.info.differingNone'), { warn: !!info.differing_tables, wide: true }],
    ];
    case 'pgsql': return [
      [t('dbOps.info.owner'), S.owner, { mono: true }],
      [t('dbOps.info.encoding'), S.encoding, { mono: true }],
      [t('dbOps.info.lcCollate'), S.lc_collate, { mono: true }],
      [t('dbOps.info.lcCtype'), S.lc_ctype, { mono: true }],
      [t('dbOps.info.connLimit'), S.connection_limit < 0 ? t('dbOps.info.unlimited') : fmtNumber(S.connection_limit)],
      [t('dbOps.info.tablespace'), S.tablespace, { mono: true }],
      [t('dbOps.info.size'), info.size === null ? '—' : fmtBytes(info.size)],
      info.table_count !== null ? [t('dbOps.info.tables'), fmtNumber(info.table_count)] : null,
      info.other_connections !== null ? [t('dbOps.info.otherConnections'), fmtNumber(info.other_connections)] : null,
      [t('dbOps.info.comment'), S.comment || '—', { wide: true }],
    ];
    case 'sqlite': return [
      [t('dbOps.info.file'), info.file, { mono: true, wrap: true }],
      [t('dbOps.info.size'), info.size === null ? '—' : fmtBytes(info.size)],
      [t('dbOps.info.tables'), fmtNumber(info.table_count)],
      [t('dbOps.info.views'), fmtNumber(info.view_count)],
      [t('dbOps.info.pageSize'), `${fmtNumber(S.page_size)} B × ${fmtNumber(S.page_count)}`],
      [t('dbOps.info.freelist'), fmtNumber(S.freelist_count)],
      [t('dbOps.info.journalMode'), S.journal_mode, { mono: true }],
      [t('dbOps.info.autoVacuum'), S.auto_vacuum, { mono: true }],
      [t('dbOps.info.foreignKeys'), yesNo(S.foreign_keys)],
      [t('dbOps.info.userVersion'), String(S.user_version)],
      [t('dbOps.info.encoding'), S.encoding, { mono: true }],
      [t('dbOps.info.sqliteVersion'), info.sqlite_version, { mono: true }],
    ];
    case 'sqlsrv': return [
      [t('dbOps.info.collation'), S.collation, { mono: true }],
      [t('dbOps.info.recovery'), S.recovery_model, { mono: true }],
      [t('dbOps.info.compat'), S.compatibility_level === null ? '—' : String(S.compatibility_level)],
      [t('dbOps.info.state'), S.state, { mono: true }],
      [t('dbOps.info.userAccess'), S.user_access, { mono: true }],
      [t('dbOps.info.readOnly'), yesNo(S.read_only)],
      [t('dbOps.info.created'), S.created || '—', { mono: true }],
      [t('dbOps.info.size'), info.size === null ? '—' : fmtBytes(info.size)],
      info.other_connections !== null ? [t('dbOps.info.otherConnections'), fmtNumber(info.other_connections)] : null,
    ];
    default: return [];
  }
}

function overviewCard(info) {
  const facts = overviewFacts(info).filter((f) => f && f[1] !== undefined);
  return card('dbs-h-overview', t('dbOps.overview.title'), null,
    h('dl', { class: 'grid grid-cols-2 gap-x-6 gap-y-2.5 text-[13px] lg:grid-cols-3' }, facts.map(([label, value, o = {}]) => h('div', { class: cls('min-w-0', (o.wrap || o.wide) && 'col-span-2 lg:col-span-3') },
      h('dt', { class: 'text-xs text-muted' }, label),
      h('dd', { class: cls('mt-0.5', o.mono && 'font-mono text-[12.5px]', o.wrap ? 'break-all' : 'truncate', o.warn && 'font-medium'), dir: o.mono ? 'ltr' : 'auto', title: String(value ?? '') }, value === null || value === '' ? '—' : String(value))))));
}

/** db.info, plus the choices for the settings form when it can be edited. */
async function load({ conn, db, caps, readOnly }) {
  const info = await api('db.info', { conn, db });
  info.settings = info.settings || {};
  const editable = !readOnly && caps.db_alter;
  const [charsets, collations] = await Promise.all([
    editable && info.driver === 'mysql' ? api('server.charsets', { conn }).catch(() => []) : [],
    editable && (info.driver === 'mysql' || info.driver === 'sqlsrv') ? api('server.collations', { conn }).catch(() => []) : [],
  ]);
  return { info, charsets, collations };
}

export default {
  title: (ctx) => t('dbOps.title', { db: ctx.db }),

  async render(el, ctx) {
    const { conn, db, schema, caps } = ctx;
    const scroller = h('div', { class: 'min-h-0 flex-1 overflow-auto' }, skeleton({ rows: 8 }));
    el.replaceChildren(scroller);
    const refresh = () => this.render(el, ctx);

    let page;
    try {
      page = { conn, db, schema, caps, refresh, ...await load(ctx) };
    } catch (e) {
      scroller.replaceChildren(errorState(e, { onRetry: refresh }));
      return;
    }
    const { info } = page;

    const sections = [overviewCard(info)];
    if (ctx.readOnly) {
      sections.push(callout('info', h('span', { class: 'inline-flex items-center gap-1.5' }, icon('lock', 'size-3.5'), t('readonly.badgeTitle'))));
    } else {
      const isSystem = isSystemDatabase(conn, db);
      if (caps.db_alter && !(isSystem && info.driver === 'sqlsrv')) sections.push(settingsForm(page));
      if ((caps.db_rename || caps.db_copy) && !isSystem) sections.push(renameCopyCard(page));
      if (caps.create_database && !isSystem) sections.push(dangerZone(page));
    }

    scroller.replaceChildren(h('div', { class: 'w-full max-w-5xl space-y-4 p-3 sm:p-4' },
      h('div', { class: 'flex flex-wrap items-center gap-3' },
        h('a', { href: href.db(conn, db, schema), class: 'btn btn-ghost btn-sm btn-icon', 'aria-label': t('dbOps.backToDb', { db }), title: t('dbOps.backToDb', { db }) }, icon('arrow-left', 'rtl:-scale-x-100')),
        h('h1', { class: 'page-title min-w-0 flex-1 flex items-center gap-2.5' }, icon('settings', 'size-5 text-muted'),
          h('span', { class: 'truncate' }, t('dbOps.heading')), h('span', { class: 'truncate font-mono text-[15px] font-medium text-muted', dir: 'auto' }, db)),
        refreshButton(refresh)),
      sections));
  },
};
