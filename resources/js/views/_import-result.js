/**
 * Upload progress and result of an import: counts, errors with their statement, resume after an
 * aborted SQL import and links to what was imported.
 * @module views/_import-result
 */
import { h } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { callout } from '../ui/feedback.js';
import { t, fmtNumber, fmtBytes, fmtDuration } from '../i18n/index.js';
import { href } from '../router.js';
import { highlightSql } from '../sql/highlight.js';

export function createUploadProgress() {
  const bar = h('div', { class: 'h-full rounded-full bg-accent transition-[width]', style: { width: '0%' } });
  const text = h('span', { class: 'text-xs text-muted tabular-nums' });
  const track = h('div', { class: 'h-2 overflow-hidden rounded-full bg-surface-3', role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-label': t('import.uploading') }, bar);
  return {
    el: h('div', { class: 'space-y-1.5', hidden: true }, track, text),
    /** @param {number} loaded  bytes @param {number} total */
    set(loaded, total) {
      const pct = total ? Math.round((loaded / total) * 100) : 0;
      bar.style.width = `${pct}%`;
      track.setAttribute('aria-valuenow', String(pct));
      text.textContent = pct >= 100 ? t('import.processing') : t('import.uploadProgress', { pct, loaded: fmtBytes(loaded), total: fmtBytes(total) });
    },
  };
}

const stat = (label, value) => h('div', { class: 'card min-w-0 p-3' }, h('div', { class: 'text-xs text-muted' }, label), h('div', { class: 'truncate text-[15px] font-semibold tabular-nums' }, value));

function errorItem(e) {
  return h('li', { class: 'space-y-1.5 p-3 text-[13px]' },
    h('div', { class: 'flex items-start gap-2 text-danger' }, icon('circle-alert', 'mt-0.5'),
      h('span', { class: 'min-w-0 break-words', dir: 'auto' }, e.line ? t('import.errorLine', { line: fmtNumber(e.line), message: e.message }) : e.message)),
    e.statement ? h('pre', { class: 'max-h-32 overflow-auto rounded-lg bg-surface-2 p-3 font-mono text-xs whitespace-pre-wrap break-all', dir: 'ltr' }, highlightSql(e.statement)) : null);
}

/**
 * @param {object} r  import.upload answer
 * @param {object} o
 * @param {boolean} o.csv  CSV import (rows), else SQL (statements)
 * @param {{conn: any, db: string, schema: string, table: string}} o.target
 * @param {(skip: number) => void} o.onResume  run again, skipping this many statements
 */
export function importResult(r, { csv, target, onResume }) {
  const errs = r.errors || [];
  const schema = target.schema || undefined;
  return h('section', { class: 'space-y-3', 'aria-live': 'polite' },
    h('h2', { class: 'flex items-center gap-2 text-[15px] font-semibold' },
      icon(errs.length ? 'warning' : 'circle-check', errs.length ? 'text-warning' : 'text-success'), t('import.result')),
    h('div', { class: 'grid grid-cols-2 gap-2 sm:grid-cols-4' },
      csv ? stat(t('import.stat.rows'), fmtNumber(r.rows)) : stat(t('import.stat.statements'), fmtNumber(r.statements)),
      !csv && r.skipped ? stat(t('import.stat.skipped'), fmtNumber(r.skipped)) : null,
      stat(t('import.stat.errors'), fmtNumber(errs.length)),
      stat(t('import.stat.time'), fmtDuration(r.time_ms ?? (r.time || 0) * 1000))),
    r.aborted ? callout('warning', csv ? t('import.abortedCsv') : t('import.aborted', { n: fmtNumber(r.position || 0) })) : null,
    !csv && r.aborted && r.position ? h('div', { class: 'flex flex-wrap items-center gap-2' },
      h('button', { type: 'button', class: 'btn btn-sm', onClick: () => onResume(r.position) }, icon('play'), t('import.resumeAfter', { n: fmtNumber(r.position) })),
      h('button', { type: 'button', class: 'btn btn-ghost btn-sm', onClick: () => onResume(r.position - 1) }, icon('refresh'), t('import.retryFailed'))) : null,
    errs.length ? h('ol', { class: 'card divide-y divide-border' }, errs.map(errorItem)) : null,
    target.db ? h('div', { class: 'flex flex-wrap gap-2' },
      h('a', { class: 'btn btn-sm', href: href.db(target.conn, target.db, schema) }, icon('database'), t('import.openDb')),
      csv && target.table ? h('a', { class: 'btn btn-sm', href: href.table(target.conn, target.db, schema, target.table, 'browse') }, icon('table-2'), t('import.openTable')) : null) : null);
}
