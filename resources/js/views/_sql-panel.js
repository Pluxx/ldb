/**
 * Side panel of the SQL editor: query history or saved queries, with search. An aside on wide
 * screens, a dialog on compact ones.
 * @module views/_sql-panel
 */
import { h, copyText, isCompact, isMac, setChildren } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { openModal } from '../ui/modal.js';
import { bindMenu } from '../ui/menu.js';
import { toast } from '../ui/toast.js';
import { emptyState } from '../ui/feedback.js';
import { t, plural, fmtNumber, fmtDuration, fmtDate } from '../i18n/index.js';
import { storage } from '../store.js';
import { loadSaved, filterEntries } from '../sql/saved-queries.js';
import { groupHistory } from '../sql/history.js';
import { highlightSql } from '../sql/highlight.js';

const HISTORY_KEY = 'sql.history';
const HISTORY_MAX = 200;

const readHistory = () => storage.get(HISTORY_KEY, []) || [];
const sqlExcerpt = (sql) => h('pre', { class: 'line-clamp-3 whitespace-pre-wrap break-all font-mono text-[11.5px]', dir: 'ltr' }, highlightSql(sql.slice(0, 400)));

/** "db · date · duration · rows · statistics of repeated runs" */
function historyMeta({ entry: x, stats }) {
  return [
    x.db, fmtDate(x.at, { dateStyle: 'short', timeStyle: 'short' }), Number.isFinite(x.ms) ? fmtDuration(x.ms) : null,
    Number.isFinite(x.rows) ? plural(x.kind === 'affected' ? 'sql.affected' : 'sql.rows', x.rows) : null,
    stats.runs > 1 ? t('sql.historyStats', { n: fmtNumber(stats.runs), avg: stats.avg === null ? '—' : fmtDuration(stats.avg), p95: stats.p95 === null ? '—' : fmtDuration(stats.p95) }) : null,
  ].filter(Boolean).join(' · ');
}

/**
 * @param {object} o
 * @param {ReturnType<typeof import('./_sql-saved.js').createSavedQueries>} o.saved
 * @param {(sql: string, db?: string) => void} o.onOpenSql  history entry clicked
 * @param {(entry: object) => void} o.onOpenSaved
 * @param {(entry: object) => void} o.onCopyLink
 */
export function createSidePanel({ saved, onOpenSql, onOpenSaved, onCopyLink }) {
  /** @type {null|'history'|'saved'} */
  let kind = null;
  let modal = null;
  let filter = '';

  const kindButton = (id, ic, label) => h('button', { type: 'button', class: 'btn btn-ghost btn-sm', 'aria-pressed': 'false', title: label, 'aria-label': label, onClick: () => toggle(id) }, icon(ic), h('span', { class: 'tb-label hidden md:inline' }, label));
  const historyBtn = kindButton('history', 'history', t('sql.history'));
  const savedBtn = kindButton('saved', 'bookmark', t('savedQueries.title'));

  const body = h('div', { class: 'min-h-0 flex-1 overflow-auto' });
  const search = h('input', { type: 'search', class: 'input input-sm', placeholder: t('sql.searchHistory'), 'aria-label': t('sql.searchHistory'), onInput: () => { filter = search.value.toLowerCase(); render(); } });
  const title = h('h2', { class: 'me-auto min-w-0 truncate text-[13px] font-semibold' });
  const importIn = h('input', { type: 'file', accept: '.json,application/json', hidden: true, onChange: () => { const f = importIn.files[0]; importIn.value = ''; saved.importFile(f); } });
  const tool = (ic, label, fn) => h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon', title: label, 'aria-label': label, onClick: fn }, icon(ic));
  const savedTools = h('div', { class: 'flex items-center gap-0.5', hidden: true },
    tool('bookmark-plus', t('savedQueries.saveHint'), () => saved.saveActiveTab()),
    tool('upload', t('savedQueries.import'), () => importIn.click()),
    tool('download', t('savedQueries.export'), () => saved.exportAll()),
    importIn);
  const content = h('div', { class: 'flex h-full min-h-0 min-w-0 flex-col' },
    h('div', { class: 'flex min-w-0 items-center gap-2 border-b border-border px-3 py-2' }, title, savedTools,
      h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon max-lg:hidden', 'aria-label': t('common.close'), onClick: () => toggle(null) }, icon('x'))),
    h('div', { class: 'p-2' }, search),
    body);
  const aside = h('aside', { class: 'hidden w-80 shrink-0 border-s border-border bg-surface', 'aria-label': t('sql.sidePanel') });

  const kindTitle = () => (kind === 'history' ? t('sql.history') : t('savedQueries.title'));

  function syncButtons() {
    historyBtn.setAttribute('aria-pressed', String(kind === 'history'));
    savedBtn.setAttribute('aria-pressed', String(kind === 'saved'));
  }

  /** Show a kind; the one already shown (or null) closes the panel. */
  function toggle(next) {
    kind = kind === next ? null : next;
    syncButtons();
    filter = '';
    search.value = '';
    if (!kind) { aside.classList.add('hidden'); aside.classList.remove('flex'); modal?.close(); return; }
    show();
  }

  function show() {
    render();
    if (isCompact()) showInDialog();
    else {
      aside.replaceChildren(content);
      aside.classList.remove('hidden');
      aside.classList.add('flex');
    }
  }

  function showInDialog() {
    modal?.close();
    modal = openModal({
      title: kindTitle(), body: content, size: 'lg',
      onClose: () => {
        modal = null;
        if (isCompact()) { kind = null; syncButtons(); }
      },
    });
    modal.body.classList.remove('px-5', 'py-4');
    modal.body.classList.add('p-0');
  }

  function render() {
    title.textContent = kindTitle();
    savedTools.hidden = kind !== 'saved';
    search.placeholder = kind === 'history' ? t('sql.searchHistory') : t('savedQueries.search');
    search.setAttribute('aria-label', search.placeholder);
    if (kind === 'history') renderHistory(); else renderSaved();
  }

  function renderHistory() {
    const list = groupHistory(readHistory()).filter(({ entry: x }) => !filter || x.sql.toLowerCase().includes(filter) || (x.db || '').toLowerCase().includes(filter));
    setChildren(body, list.length
      ? h('ul', {}, list.map(historyItem))
      : emptyState({ icon: 'history', title: t('sql.noHistory') }),
    list.length ? h('div', { class: 'p-2' }, h('button', { type: 'button', class: 'btn btn-ghost btn-sm w-full', onClick: () => { storage.set(HISTORY_KEY, []); render(); } }, icon('trash'), t('sql.clearHistory'))) : null);
  }

  function historyItem(group) {
    const { sql, db, ok } = group.entry;
    return h('li', { class: 'group relative border-b border-border' },
      h('button', { type: 'button', class: 'block w-full px-3 py-2 text-start hover:bg-surface-2', onClick: () => onOpenSql(sql, db) },
        sqlExcerpt(sql),
        h('div', { class: 'mt-1 flex items-center gap-2 text-[11px] text-muted' },
          ok === false ? icon('circle-alert', 'size-3 text-danger') : ok === true ? icon('check', 'size-3 text-success') : null,
          historyMeta(group))),
      h('div', { class: 'absolute end-1 top-1 flex gap-0.5' },
        h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon', 'aria-label': t('common.copy'), onClick: () => copyText(sql).then(() => toast.success(t('common.copied'))) }, icon('copy', 'size-3.5'))));
  }

  function renderSaved() {
    const all = loadSaved(storage);
    const list = filterEntries(all, filter);
    setChildren(body, list.length
      ? [h('ul', {}, list.map(savedItem)), h('p', { class: 'px-3 py-2 text-xs text-muted' }, plural('savedQueries.count', all.length))]
      : emptyState({ icon: 'bookmark', title: t('savedQueries.empty'), message: all.length ? undefined : t('savedQueries.emptyHint', { keys: `${isMac() ? '⌘' : 'Ctrl'}+Shift+S` }) }));
  }

  function savedItem(e) {
    const more = h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon', 'aria-label': t('common.moreActionsFor', { name: e.name }) }, icon('ellipsis', 'size-3.5'));
    bindMenu(more, () => [
      { label: t('savedQueries.open'), icon: 'external-link', onSelect: () => onOpenSaved(e) },
      { label: t('common.copy'), icon: 'copy', onSelect: () => copyText(e.sql).then(() => toast.success(t('common.copied'))) },
      { label: t('share.queryLink'), icon: 'link', onSelect: () => onCopyLink(e) },
      { separator: true },
      { label: t('savedQueries.rename'), icon: 'pencil', onSelect: () => saved.rename(e) },
      { label: t('savedQueries.duplicate'), icon: 'copy-plus', onSelect: () => saved.duplicate(e) },
      { label: t('savedQueries.delete'), icon: 'trash', danger: true, onSelect: () => saved.remove(e) },
    ], { align: 'end' });
    const meta = [e.db ? t('savedQueries.forDb', { db: e.db }) : null, e.conn, fmtDate(e.updated, { dateStyle: 'short' })].filter(Boolean).join(' · ');
    return h('li', { class: 'group relative border-b border-border' },
      h('button', { type: 'button', class: 'block w-full px-3 py-2 pe-10 text-start hover:bg-surface-2', title: t('savedQueries.open'), onClick: () => onOpenSaved(e) },
        h('div', { class: 'mb-0.5 truncate text-[13px] font-medium', dir: 'auto' }, e.name),
        sqlExcerpt(e.sql),
        h('div', { class: 'mt-1 truncate text-[11px] text-muted', dir: 'auto' }, meta)),
      h('div', { class: 'absolute end-1 top-1' }, more));
  }

  /** Redraw when this kind is shown. */
  const refresh = (changed) => { if (kind === changed) render(); };

  return {
    aside,
    buttons: [historyBtn, savedBtn],
    refresh,
    addHistory(entry) {
      // Every run is kept (up to the cap) so run count / average / p95 stay meaningful; the panel groups equal statements.
      storage.set(HISTORY_KEY, [entry, ...readHistory()].slice(0, HISTORY_MAX));
      refresh('history');
    },
    closeDialog: () => modal?.close(),
    /** The window became wide while the panel is shown as a dialog. */
    onResize() {
      if (kind && !isCompact() && modal) { modal.close(); show(); }
    },
  };
}
