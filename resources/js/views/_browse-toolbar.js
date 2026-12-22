/**
 * Toolbar of the browse tab and the two bars below it: the filter panel (toggled from the
 * toolbar) and the executed SQL.
 * @module views/_browse-toolbar
 */
import { h, cls, debounce } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { createFilterBuilder } from '../ui/filterbuilder.js';
import { bindMenu } from '../ui/menu.js';
import { refreshButton } from '../ui/feedback.js';
import { t, plural, fmtNumber, fmtDuration } from '../i18n/index.js';
import { highlightSql } from '../sql/highlight.js';

const SEARCH_MIN = 176; // px

// labels: `tb-label` (+ `tb-label-low`, dropped first) collapse to icon-only when the toolbar is too narrow (fitToOneRow)
const toolButton = (ic, label, onClick, extra = '', low = false) => h('button', { type: 'button', class: `btn btn-sm ${extra}`, onClick, 'aria-label': label, title: label },
  icon(ic), h('span', { class: cls('tb-label hidden md:inline', low && 'tb-label-low') }, label));

/**
 * Long labels (e.g. German) first drop the low-priority labels, then all secondary ones
 * (icon-only, names stay in aria-label/title), so the toolbar stays one row and the search box
 * keeps a usable width.
 */
function fitToOneRow(toolbar, searchBox) {
  if (!toolbar.isConnected) return;
  const fits = () => {
    const items = [...toolbar.children].filter((c) => c.getClientRects().length);
    const rowBottom = items[0] ? items[0].getBoundingClientRect().bottom : 0;
    return !items.some((c) => c.getBoundingClientRect().top >= rowBottom) && searchBox.getBoundingClientRect().width >= SEARCH_MIN;
  };
  toolbar.classList.remove('toolbar-compact-1', 'toolbar-compact-2');
  if (fits()) return;
  toolbar.classList.add('toolbar-compact-1');
  if (fits()) return;
  toolbar.classList.add('toolbar-compact-2');
}

/**
 * Filter panel with its toolbar button (shows the number of active filters).
 * @param {object} state  createBrowseState()
 * @param {(filters: object[]) => Promise<void>} onApply
 */
export function createFilterPanel(state, onApply) {
  const count = h('span', { class: 'badge badge-accent h-4 px-1 text-[10px]', hidden: true });
  const button = h('button', { type: 'button', class: 'btn btn-sm', 'aria-pressed': 'false', 'aria-controls': 'browse-filters', 'aria-label': t('filter.title'), title: t('filter.title'), onClick: () => show(panel.hidden) },
    icon('list-filter'), h('span', { class: 'tb-label hidden md:inline' }, t('filter.title')), ' ', count);
  const panel = h('div', { id: 'browse-filters', class: 'reveal', hidden: true });
  let builder = null;

  function show(on) {
    panel.hidden = !on;
    button.setAttribute('aria-pressed', String(on));
    if (on && builder) builder.focus();
  }
  return {
    button,
    panel,
    /** The columns are known after the first load: build the form (open when filters are active). */
    ensureBuilder(columns) {
      if (builder) return;
      builder = createFilterBuilder({ columns, value: state.filters, onApply });
      panel.replaceChildren(builder.el);
      if (state.filters.length) show(true);
    },
    updateCount() {
      const n = state.filters.length;
      count.hidden = !n;
      count.textContent = String(n);
      // the label may be collapsed to the icon (fitToOneRow): the name carries the count
      button.setAttribute('aria-label', n ? `${t('filter.title')} ${fmtNumber(n)}` : t('filter.title'));
    },
  };
}

/** Executed SQL and its time, with "open in SQL editor". */
export function createSqlBar(onOpenInEditor) {
  const code = h('code', { class: 'min-w-0 flex-1 truncate font-mono text-[12px]', dir: 'ltr' });
  const time = h('span', { class: 'shrink-0 text-xs text-muted tabular-nums' });
  const el = h('div', { class: 'flex items-center gap-2 border-b border-border bg-surface-2/40 px-3 py-1.5', hidden: true },
    icon('terminal', 'size-3.5 text-muted'), code, time,
    h('button', { type: 'button', class: 'btn btn-ghost btn-sm shrink-0', 'aria-label': t('browse.openInEditor'), title: t('browse.openInEditor'), onClick: onOpenInEditor }, icon('external-link'), h('span', { class: 'hidden sm:inline' }, t('browse.openInEditor'))));
  return {
    el,
    show(res) {
      code.replaceChildren(highlightSql(res.sql || ''));
      code.title = res.sql || '';
      time.textContent = fmtDuration(res.time_ms);
      el.hidden = !res.sql;
    },
  };
}

/**
 * @param {object} o
 * @param {object} o.state  createBrowseState()
 * @param {boolean} o.readOnly  no insert / edit / duplicate / delete
 * @param {object} o.actions  what the buttons do: search(readTerm, onCancel), insert, edit, duplicate, remove, copyLink,
 *   openColumns, openRecord, refresh; exportItems() → menu items
 * @param {HTMLElement} o.filterButton
 * @param {HTMLElement[]} o.columnButtons
 * @param {ReturnType<typeof import('./_browse-refresh.js').createAutoRefresh>} o.autoRefresh
 * @param {() => object[]} o.modeItems  menu of the edit settings button
 */
export function createToolbar({ state, readOnly, actions, filterButton, columnButtons, autoRefresh, modeItems }) {
  const searchIn = h('input', {
    type: 'search', class: 'input input-sm w-full', placeholder: t('browse.search'), 'aria-label': t('browse.search'), dir: 'auto', value: state.search,
    onInput: debounce(() => actions.search(() => searchIn.value, () => { searchIn.value = state.search; }), 350),
  });
  const searchBox = h('div', { class: 'relative min-w-[8rem] flex-1 sm:max-w-xs' }, searchIn);

  const insertBtn = h('button', { type: 'button', class: 'btn btn-sm btn-primary', onClick: actions.insert, 'aria-label': t('browse.insert'), title: t('browse.insert') },
    icon('plus'), h('span', { class: 'hidden md:inline' }, t('browse.insert'))); // primary action: keeps its label
  const editBtn = toolButton('pencil', t('browse.edit'), actions.edit);
  const dupBtn = toolButton('copy-plus', t('browse.duplicate'), actions.duplicate, 'max-sm:hidden', true);
  const delBtn = toolButton('trash', t('browse.delete'), actions.remove, 'max-sm:hidden');
  if (readOnly) [insertBtn, editBtn, dupBtn, delBtn].forEach((b) => { b.hidden = true; });

  const exportBtn = toolButton('download', t('browse.export'), null, 'max-sm:hidden');
  bindMenu(exportBtn, actions.exportItems, { align: 'end' });
  const linkBtn = toolButton('link', t('share.copyLink'), actions.copyLink, 'max-sm:hidden', true);
  const recordBtn = h('button', { type: 'button', class: 'btn btn-sm btn-icon max-sm:hidden', 'aria-haspopup': 'dialog', 'aria-label': t('browse.recordView'), title: t('browse.recordView'), onClick: actions.openRecord }, icon('file-text'));
  const modeBtn = h('button', { type: 'button', class: 'btn btn-sm btn-icon', 'aria-label': t('browse.pending.settings'), title: t('browse.pending.settings'), hidden: readOnly }, icon('settings'));
  bindMenu(modeBtn, modeItems, { align: 'end' });

  // phones: the secondary toolbar items live here
  const moreBtn = h('button', { type: 'button', class: 'btn btn-sm btn-icon sm:hidden', 'aria-label': t('common.more') }, icon('ellipsis'));
  bindMenu(moreBtn, () => [
    ...(readOnly ? [] : [
      { label: t('browse.duplicate'), icon: 'copy-plus', disabled: dupBtn.disabled, onSelect: actions.duplicate },
      { label: t('browse.delete'), icon: 'trash', danger: true, disabled: delBtn.disabled, onSelect: actions.remove },
      { separator: true },
    ]),
    ...actions.exportItems(),
    { separator: true },
    { label: t('share.copyLink'), icon: 'link', onSelect: actions.copyLink },
    { separator: true },
    { label: t('browse.columns'), icon: 'columns', onSelect: actions.openColumns },
    { label: t('browse.recordView'), icon: 'file-text', disabled: !state.result?.rows?.length, onSelect: actions.openRecord },
    { separator: true },
    ...autoRefresh.menuItems(),
  ], { align: 'end' });

  const refreshBtn = refreshButton(actions.refresh, { class: 'relative' });
  refreshBtn.appendChild(autoRefresh.mobileDot);

  const el = h('div', { class: 'flex flex-wrap items-center gap-1.5 border-b border-border bg-surface px-3 py-2', role: 'toolbar', 'aria-label': t('browse.toolbar') },
    filterButton,
    searchBox,
    columnButtons,
    h('div', { class: 'flex-1 max-sm:hidden' }),
    insertBtn, editBtn, dupBtn, delBtn, exportBtn, linkBtn, recordBtn, modeBtn, moreBtn, autoRefresh.button, refreshBtn);

  const observer = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(() => fitToOneRow(el, searchBox)) : null;
  observer?.observe(el);

  return {
    el,
    /** Row buttons follow the selection. */
    update() {
      const n = state.selection.length;
      const write = state.canWrite();
      editBtn.disabled = !write || n !== 1;
      dupBtn.disabled = n !== 1;
      delBtn.disabled = !write || n === 0;
      const noPk = state.result && !write;
      editBtn.title = noPk ? t('browse.noPrimaryKey') : t('browse.edit');
      delBtn.title = noPk ? t('browse.noPrimaryKey') : t('browse.delete');
      const delLabel = n > 1 ? plural('browse.deleteRows', n) : t('browse.delete');
      delBtn.querySelector('span').textContent = delLabel;
      delBtn.setAttribute('aria-label', delLabel);
      fitToOneRow(el, searchBox);
    },
    dispose: () => observer?.disconnect(),
  };
}
