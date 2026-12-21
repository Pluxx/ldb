/**
 * Server administration: tabs that list what the server reports — Variables (grouped by prefix,
 * copy), Status (KPIs + list), Charsets, Collations, Engines. All of them searchable.
 * @module views/_admin-lists
 */
import { h, cls, debounce, setChildren, copyText } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { toast, toastError } from '../ui/toast.js';
import { emptyState, statCard, refreshButton } from '../ui/feedback.js';
import { t, plural, fmtNumber, fmtBytes, fmtUptime } from '../i18n/index.js';
import { api } from '../api.js';

export const searchInput = (placeholder, onInput) => {
  const el = h('input', { type: 'search', class: 'input input-sm w-full sm:w-64', placeholder, 'aria-label': placeholder });
  el.addEventListener('input', debounce(() => onInput(el.value.trim().toLowerCase()), 120));
  return el;
};

const copyBtn = (text, label) => h('button', {
  type: 'button', class: 'btn btn-ghost btn-sm btn-icon', 'aria-label': label, title: label,
  onClick: () => copyText(text).then((ok) => (ok ? toast.success(t('common.copied')) : toast.error(t('grid.copyFailed')))),
}, icon('copy'));

function prefixOf(name) {
  const m = /^([A-Za-z0-9]+)[_.]/.exec(name);
  return m ? m[1].toLowerCase() : name.toLowerCase();
}

function nameValueTable(rows, emptyTitle) {
  if (!rows.length) return emptyState({ icon: 'search', title: emptyTitle });
  return h('table', { class: 'table-grid table-fixed' },
    h('colgroup', {}, h('col', { class: 'w-[42%]' }), h('col'), h('col', { class: 'w-12' })),
    h('tbody', {}, rows.map((r) => {
      const v = r.value === null || r.value === undefined ? null : String(r.value);
      return h('tr', {},
        h('td', { class: 'break-all font-mono text-[12.5px]', dir: 'ltr' }, r.name),
        h('td', { class: 'break-all font-mono text-[12.5px] text-muted', dir: 'ltr' }, v === null ? h('span', { class: 'badge-null' }, 'NULL') : v === '' ? h('span', { class: 'text-subtle' }, t('admin.empty')) : v),
        h('td', { class: 'text-end' }, copyBtn(`${r.name} = ${v ?? 'NULL'}`, t('admin.copyNamed', { name: r.name }))));
    })));
}

/** Items by name prefix as [title, items]; prefixes with fewer than 3 items end up in "other". */
function groupByPrefix(list) {
  const groups = new Map();
  for (const r of list) {
    const p = prefixOf(r.name);
    if (!groups.has(p)) groups.set(p, []);
    groups.get(p).push(r);
  }
  const other = [];
  const sections = [];
  for (const [p, items] of groups) {
    if (items.length < 3) other.push(...items);
    else sections.push([p, items]);
  }
  if (other.length) sections.push([t('admin.otherGroup'), other]);
  return sections;
}

/** Searchable name/value list grouped by name prefix (variables, status). */
function groupedList(rows, { grouped = true } = {}) {
  let filter = '';
  const box = h('div', { class: 'space-y-4' });
  const count = h('span', { class: 'text-[12.5px] text-muted tabular-nums', 'aria-live': 'polite' });
  const draw = () => {
    const list = rows.filter((r) => !filter || r.name.toLowerCase().includes(filter) || String(r.value ?? '').toLowerCase().includes(filter));
    count.textContent = plural('admin.items', list.length);
    if (!grouped || filter) { setChildren(box, h('div', { class: 'card overflow-hidden' }, nameValueTable(list, t('sidebar.noMatches')))); return; }
    const sections = groupByPrefix(list);
    setChildren(box, sections.map(([p, items]) => h('details', { class: 'group card overflow-hidden', open: sections.length <= 12 },
      h('summary', { class: 'flex min-h-10 cursor-pointer list-none items-center [&::-webkit-details-marker]:hidden gap-2 bg-surface-2/40 px-3 py-2 text-[13px] font-medium' },
        icon('chevron-right', 'size-3.5 text-muted transition-transform group-open:rotate-90 rtl:group-open:-rotate-90'),
        h('span', { class: 'font-mono', dir: 'ltr' }, p), h('span', { class: 'badge' }, fmtNumber(items.length))),
      nameValueTable(items, ''))));
  };
  const search = searchInput(t('admin.search'), (v) => { filter = v; draw(); });
  draw();
  return { search, count, box };
}

export async function variablesTab(body, ctx) {
  const rows = await api('server.variables', { conn: ctx.conn });
  const g = groupedList(rows);
  setChildren(body,
    h('div', { class: 'flex flex-wrap items-center gap-2' }, g.search, g.count, h('div', { class: 'flex-1' }),
      refreshButton(async () => { try { await variablesTab(body, ctx); } catch (e) { toastError(e); } })),
    g.box);
}

/** Status values by name (case-insensitive); `num` is null when missing or not a number. */
function statusValues(rows) {
  const m = new Map(rows.map((r) => [r.name.toLowerCase(), r.value]));
  const num = (k) => (m.has(k) && m.get(k) !== null && m.get(k) !== '' && !Number.isNaN(Number(m.get(k))) ? Number(m.get(k)) : null);
  return { num, has: (name) => m.has(name), get: (name) => m.get(name) };
}

function mysqlKpis({ num }) {
  const out = [];
  const up = num('uptime');
  out.push({ label: t('admin.kpi.uptime'), value: fmtUptime(up), icon: 'clock' });
  const thr = num('threads_connected');
  if (thr !== null) out.push({ label: t('admin.kpi.connections'), value: fmtNumber(thr), hint: num('max_used_connections') !== null ? t('admin.kpi.maxUsed', { n: fmtNumber(num('max_used_connections')) }) : null, icon: 'plug' });
  const q = num('questions') ?? num('queries');
  if (q !== null && up) out.push({ label: t('admin.kpi.qps'), value: fmtNumber(q / up, { maximumFractionDigits: 2 }), hint: t('admin.kpi.total', { n: fmtNumber(q) }), icon: 'zap' });
  const rx = num('bytes_received');
  const tx = num('bytes_sent');
  if (rx !== null && tx !== null) out.push({ label: t('admin.kpi.traffic'), value: fmtBytes(rx + tx), hint: t('admin.kpi.rxtx', { rx: fmtBytes(rx), tx: fmtBytes(tx) }), icon: 'arrow-up-down' });
  return out;
}

function pgsqlKpis({ num, has, get }) {
  const out = [];
  const up = num('uptime');
  if (up !== null) out.push({ label: t('admin.kpi.uptime'), value: fmtUptime(up), icon: 'clock' });
  const c = num('connections');
  if (c !== null) out.push({ label: t('admin.kpi.connections'), value: fmtNumber(c), hint: num('max_connections') !== null ? t('admin.kpi.ofMax', { n: fmtNumber(num('max_connections')) }) : null, icon: 'plug' });
  const commits = num('total_commits');
  if (commits !== null && up) out.push({ label: t('admin.kpi.tps'), value: fmtNumber(commits / up, { maximumFractionDigits: 2 }), hint: t('admin.kpi.total', { n: fmtNumber(commits) }), icon: 'zap' });
  if (has('db.cache_hit_ratio')) out.push({ label: t('admin.kpi.cacheHit'), value: String(get('db.cache_hit_ratio')), hint: num('database_size') !== null ? t('admin.kpi.dbSize', { size: fmtBytes(num('database_size')) }) : null, icon: 'gauge' });
  return out;
}

/** KPI cards derived from status values (MySQL / MariaDB / PostgreSQL); generic fallback otherwise. */
function kpis(rows, driver) {
  if (driver === 'mysql') return mysqlKpis(statusValues(rows));
  if (driver === 'pgsql') return pgsqlKpis(statusValues(rows));
  return rows.slice(0, 4).map((r) => ({ label: r.name, value: String(r.value ?? '—'), icon: 'gauge' }));
}

export async function statusTab(body, { conn, driver }) {
  const load = () => api('server.status', { conn });
  let rows = await load();
  const kpiBox = h('section', { class: 'grid grid-cols-2 gap-2 sm:gap-3 xl:grid-cols-4', 'aria-label': t('admin.kpis') });
  const listBox = h('div');
  const head = h('div', { class: 'flex flex-wrap items-center gap-2' });
  const draw = () => {
    setChildren(kpiBox, kpis(rows, driver).map(statCard));
    const g = groupedList(rows, { grouped: driver === 'mysql' });
    setChildren(head, g.search, g.count, h('div', { class: 'flex-1' }),
      refreshButton(async () => { try { rows = await load(); draw(); } catch (e) { toastError(e); } }));
    setChildren(listBox, g.box);
  };
  draw();
  setChildren(body, kpiBox, head, listBox);
}

const LISTS = {
  charsets: ['server.charsets', [{ key: 'name', label: 'admin.col.name', mono: true }, { key: 'description', label: 'admin.col.description', muted: true }, { key: 'default_collation', label: 'admin.col.defaultCollation', mono: true }, { key: 'maxlen', label: 'admin.col.maxlen' }]],
  collations: ['server.collations', [{ key: 'name', label: 'admin.col.name', mono: true }, { key: 'charset', label: 'admin.col.charset', mono: true }, { key: 'default', label: 'admin.col.default' }]],
  engines: ['server.engines', [{ key: 'name', label: 'admin.col.engine', mono: true }, { key: 'support', label: 'admin.col.support', mono: true }, { key: 'comment', label: 'admin.col.comment', muted: true }]],
};

/** @param {'charsets'|'collations'|'engines'} name */
export async function simpleListTab(body, { conn }, name) {
  const [action, columns] = LISTS[name];
  const rows = await api(action, { conn });
  let filter = '';
  const box = h('div', { class: 'card overflow-x-auto' });
  const count = h('span', { class: 'text-[12.5px] text-muted tabular-nums' });
  const keys = columns.filter((c) => rows.some((r) => r[c.key] !== undefined && r[c.key] !== null));
  const draw = () => {
    const list = rows.filter((r) => !filter || keys.some((c) => String(r[c.key] ?? '').toLowerCase().includes(filter)));
    count.textContent = plural('admin.items', list.length);
    if (!list.length) { setChildren(box, emptyState({ icon: 'search', title: t('sidebar.noMatches') })); return; }
    setChildren(box, h('table', { class: 'table-grid' },
      h('thead', {}, h('tr', {}, keys.map((c) => h('th', {}, t(c.label))))),
      h('tbody', {}, list.map((r) => h('tr', {}, keys.map((c) => {
        const v = r[c.key];
        if (typeof v === 'boolean') return h('td', {}, v ? icon('check', 'text-success') : '');
        return h('td', { class: cls(c.mono && 'font-mono text-[12.5px]', c.muted && 'text-muted'), dir: c.mono ? 'ltr' : 'auto' }, v === null || v === undefined ? '' : String(v));
      }))))));
  };
  setChildren(body, h('div', { class: 'flex flex-wrap items-center gap-2' }, searchInput(t('admin.search'), (v) => { filter = v; draw(); }), count), box);
  draw();
}
