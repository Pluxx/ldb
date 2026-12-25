/**
 * Server administration, tab Processes: auto-refresh, hide sleeping, long query highlight, kill.
 * @module views/_admin-processes
 */
import { h, cls, setChildren, uid } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { viewerDialog } from '../ui/modal.js';
import { toastError } from '../ui/toast.js';
import { emptyState, refreshButton } from '../ui/feedback.js';
import { t, fmtNumber } from '../i18n/index.js';
import { api } from '../api.js';
import { searchInput } from './_admin-lists.js';
import { killProcess } from './_kill-process.js';

const LONG_QUERY_SEC = 10;
const REFRESH_MS = 3000;

/** "1 day 02:03:04" / "00:00:05" / "12" → seconds */
function toSeconds(v) {
  if (v === null || v === undefined || v === '') return 0;
  if (typeof v === 'number') return v;
  const s = String(v);
  if (/^\d+(\.\d+)?$/.test(s)) return Number(s);
  let total = 0;
  const days = /(\d+)\s+days?/.exec(s);
  if (days) total += Number(days[1]) * 86400;
  const hms = /(-?\d+):(\d+):(\d+)/.exec(s);
  if (hms) total += Number(hms[1]) * 3600 + Number(hms[2]) * 60 + Number(hms[3]);
  return total;
}

/** Column names and what the differently named columns of each engine mean. */
function describeColumns(columns, driver) {
  const names = columns.map((c) => (typeof c === 'string' ? c : c.name));
  const lower = names.map((n) => String(n).toLowerCase());
  const find = (...wanted) => {
    for (const n of wanted) { const i = lower.indexOf(n); if (i >= 0) return i; }
    return -1;
  };
  const command = find('command');
  const state = find('state');
  const status = find('status');
  return {
    names,
    id: find('id', 'pid'),
    time: find('time', 'duration', 'elapsed_ms'),
    perSecond: lower.includes('elapsed_ms') ? 1000 : 1,
    query: find('info', 'query'),
    sleeping: (r) => {
      if (driver === 'pgsql') return r[state] === 'idle' || r[state] === null;
      if (driver === 'sqlsrv') return /^(sleeping|dormant)$/i.test(String(r[status] ?? ''));
      return command >= 0 && /^(sleep|daemon)$/i.test(String(r[command] ?? ''));
    },
  };
}

/** @param {((id: unknown) => void)|null} onKill  null: no kill buttons */
function processRow(r, col, onKill) {
  const long = col.time >= 0 && !col.sleeping(r) && toSeconds(r[col.time]) / col.perSecond >= LONG_QUERY_SEC && r[col.query];
  return h('tr', { class: cls(long && '[&>td]:bg-warning/10'), title: long ? t('admin.proc.long') : null },
    r.map((v, i) => {
      if (i === col.query && v) {
        return h('td', { class: 'max-w-[24rem]' }, h('button', {
          type: 'button', class: 'link block max-w-full truncate text-start font-mono text-xs', dir: 'ltr', title: String(v),
          onClick: () => viewerDialog({ title: t('admin.proc.query', { id: r[col.id] }), text: String(v), language: 'sql' }),
        }, String(v)));
      }
      return h('td', { class: cls('whitespace-nowrap', i === col.time && 'num', i === col.time && long && 'font-semibold text-warning'), dir: 'auto' },
        v === null || v === undefined ? h('span', { class: 'text-subtle' }, '—') : String(v));
    }),
    onKill ? h('td', { class: 'w-10 text-end' }, h('button', {
      type: 'button', class: 'btn btn-ghost btn-sm btn-icon', 'aria-label': t('admin.proc.killNamed', { id: r[col.id] }), title: t('admin.proc.kill'),
      onClick: () => onKill(r[col.id]),
    }, icon('circle-x'))) : null);
}

/** @param {{conn: string, caps: object, driver: string, onCleanup: (fn: () => void) => void}} admin */
export async function processesTab(body, { conn, caps, driver, onCleanup }) {
  let data = await api('server.processes', { conn });
  let hideSleeping = true;
  let auto = false;
  let timer = null;
  let filter = '';
  const box = h('div', { class: 'card overflow-x-auto' });
  const count = h('span', { class: 'text-[12.5px] text-muted tabular-nums', 'aria-live': 'polite' });

  const draw = () => {
    const col = describeColumns(data.columns, driver);
    const rows = data.rows.filter((r) => (!hideSleeping || !col.sleeping(r)) && (!filter || r.some((v) => String(v ?? '').toLowerCase().includes(filter))));
    count.textContent = t('admin.proc.count', { n: fmtNumber(rows.length), total: fmtNumber(data.rows.length) });
    if (!rows.length) { setChildren(box, emptyState({ icon: 'activity', title: t('admin.proc.none') })); return; }
    setChildren(box, h('table', { class: 'table-grid' },
      h('thead', {}, h('tr', {},
        col.names.map((c, i) => h('th', { class: cls(i === col.time && 'num', 'whitespace-nowrap') }, c)),
        caps.kill ? h('th', {}, h('span', { class: 'sr-only' }, t('common.actions'))) : null)),
      h('tbody', {}, rows.map((r) => processRow(r, col, caps.kill ? kill : null)))));
  };

  const reload = async () => {
    try { data = await api('server.processes', { conn }); draw(); } catch (e) { toastError(e); setAuto(false); }
  };
  async function kill(id) {
    if (await killProcess(conn, driver, id)) reload();
  }
  const autoBtn = h('button', { type: 'button', class: 'btn btn-sm', 'aria-pressed': 'false', onClick: () => setAuto(!auto) }, icon('timer'), t('admin.proc.auto'));
  function setAuto(v) {
    auto = v;
    autoBtn.setAttribute('aria-pressed', String(v));
    autoBtn.classList.toggle('btn-primary', v);
    clearInterval(timer);
    timer = v ? setInterval(() => { if (document.visibilityState === 'visible') reload(); }, REFRESH_MS) : null;
  }
  onCleanup(() => clearInterval(timer));
  const sleepId = uid('psl');
  setChildren(body,
    h('div', { class: 'flex flex-wrap items-center gap-2' },
      searchInput(t('admin.search'), (v) => { filter = v; draw(); }),
      h('label', { for: sleepId, class: 'flex min-h-9 items-center gap-2 text-[13px]' },
        h('input', { id: sleepId, type: 'checkbox', class: 'checkbox', checked: hideSleeping, onChange: (e) => { hideSleeping = e.target.checked; draw(); } }), t('admin.proc.hideSleeping')),
      count, h('div', { class: 'flex-1' }),
      autoBtn,
      refreshButton(reload)),
    box);
  draw();
}
