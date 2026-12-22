/**
 * Pagination footer of the browse tab: row range, page size, page number and first / previous /
 * next / last.
 * @module views/_browse-pager
 */
import { h } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { t, fmtNumber } from '../i18n/index.js';
import { PAGE_SIZES, savePerPage } from './_browse-state.js';

/**
 * @param {object} state  createBrowseState()
 * @param {(mutate: () => object|void, onCancel?: () => void) => Promise<void>} change  change the state and reload
 */
export function createPager(state, change) {
  const goTo = (page) => change(() => { state.page = page(); });
  const pageBtn = (label, ic, page, extra = '') => h('button', { type: 'button', class: `btn btn-sm btn-icon${extra}`, 'aria-label': label, onClick: () => goTo(page) }, icon(ic));

  const info = h('span', { class: 'text-[12.5px] text-muted tabular-nums', 'aria-live': 'polite' });
  const pageIn = h('input', {
    class: 'input input-sm w-18 text-center tabular-nums', inputmode: 'numeric', 'aria-label': t('browse.page'),
    onChange: () => change(() => {
      const p = Math.max(1, Number(pageIn.value) || 1);
      state.page = state.result?.total_estimated ? p : Math.min(p, state.totalPages() || p);
    }, () => { pageIn.value = String(state.page); }),
  });
  const pageCount = h('span', { class: 'text-[12.5px] text-muted tabular-nums' });
  const prevBtn = pageBtn(t('browse.prev'), 'chevron-left', () => Math.max(1, state.page - 1));
  const nextBtn = pageBtn(t('browse.next'), 'chevron-right', () => state.page + 1);
  const firstBtn = pageBtn(t('browse.first'), 'chevrons-left', () => 1, ' max-sm:hidden');
  const lastBtn = h('button', { type: 'button', class: 'btn btn-sm btn-icon max-sm:hidden', 'aria-label': t('browse.last'), onClick: () => change(() => ({ lastPage: true })) }, icon('chevrons-right'));
  const syncSize = () => { sizeSel.value = String(state.perPage); };
  const sizeSel = h('select', {
    class: 'select input-sm w-auto', 'aria-label': t('browse.pageSize'),
    onChange: () => change(() => { state.perPage = Number(sizeSel.value); savePerPage(state.perPage); state.page = 1; }, syncSize),
  }, PAGE_SIZES.map((n) => h('option', { value: String(n), selected: n === state.perPage }, t('browse.perPage', { n }))));

  return {
    el: h('div', { 'data-toast-avoid': true, class: 'flex flex-wrap items-center gap-2 border-t border-border bg-surface px-3 py-2 pb-[max(0.5rem,env(safe-area-inset-bottom))]' },
      info, h('div', { class: 'flex-1' }), sizeSel,
      h('div', { class: 'flex items-center gap-1' }, firstBtn, prevBtn, pageIn, pageCount, nextBtn, lastBtn)),
    /** Show state.perPage in the page size list. */
    syncSize,
    update() {
      const r = state.result;
      const count = r?.rows?.length || 0;
      const from = count ? (state.page - 1) * state.pageSize() + 1 : 0;
      const to = from ? from + count - 1 : 0;
      const pages = state.totalPages();
      const about = state.isEstimate() ? '≈ ' : '';
      info.textContent = r?.total === null || r?.total === undefined
        ? t('browse.rangeNoTotal', { from: fmtNumber(from), to: fmtNumber(to) })
        : t('browse.range', { from: fmtNumber(from), to: fmtNumber(to), total: about + fmtNumber(r.total) });
      pageIn.value = String(state.page);
      pageCount.textContent = pages ? `/ ${about}${fmtNumber(pages)}` : '';
      prevBtn.disabled = firstBtn.disabled = state.page <= 1;
      nextBtn.disabled = !state.hasNext();
      lastBtn.disabled = !pages || nextBtn.disabled;
    },
  };
}
