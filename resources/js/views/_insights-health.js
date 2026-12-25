/**
 * Database insights, card "index health" (db.indexHealth): duplicate, redundant and unused
 * indexes, tables without primary key, foreign keys without index. Suggested DROP statements are
 * only copied, never executed.
 * @module views/_insights-health
 */
import { h, cls, copyText } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { toast } from '../ui/toast.js';
import { t, fmtNumber, fmtDate } from '../i18n/index.js';
import { href } from '../router.js';

function copyBtn(name, sql) {
  if (!sql) return null;
  return h('button', {
    type: 'button', class: 'btn btn-ghost btn-sm shrink-0', title: sql, 'aria-label': t('insights.copyDropFor', { name }),
    onClick: async () => { if (await copyText(sql)) toast.success(t('common.copied')); },
  }, icon('copy'), h('span', { class: 'max-sm:sr-only' }, t('insights.copyDrop')));
}

const mono = (text) => h('code', { class: 'font-mono text-[12.5px]', dir: 'ltr' }, text);
const colsText = (cols) => (cols || []).join(', ');

/** One group of findings; without findings a short "none" section. */
function group(id, titleText, list, notes = []) {
  const count = h('span', { class: cls('badge ms-2', list.length ? 'badge-warning' : '') }, fmtNumber(list.length));
  const head = h('span', { class: 'text-[13px] font-semibold' }, titleText);
  if (!list.length) {
    return h('section', { class: 'space-y-1 px-4 py-3', 'aria-labelledby': id },
      h('h3', { id, class: 'flex items-center' }, head, count),
      ...notes.map((n) => h('p', { class: 'text-xs text-muted' }, n)),
      h('p', { class: 'flex items-center gap-1.5 text-[12.5px] text-muted' }, icon('circle-check', 'size-3.5 text-success'), t('insights.none')));
  }
  return h('details', { class: 'group', open: list.length <= 25 },
    h('summary', { class: 'flex cursor-pointer list-none items-center gap-2 px-4 py-3 hover:bg-surface-2 [&::-webkit-details-marker]:hidden' },
      icon('chevron-right', 'size-3.5 text-muted transition-transform group-open:rotate-90 rtl:-scale-x-100 rtl:group-open:-rotate-90'),
      h('h3', { id, class: 'flex items-center' }, head, count)),
    notes.length ? h('div', { class: 'space-y-1 px-4 pb-2' }, notes.map((n) => h('p', { class: 'text-xs text-muted' }, n))) : null,
    h('ul', { class: 'divide-y divide-border border-t border-border' }, list));
}

/** How far the usage statistics can be trusted. */
function unusedNotes(u) {
  const notes = [];
  if (u.since) notes.push(t('insights.unused.since', { date: fmtDate(u.since) }));
  else if (u.source === 'pg_stat_user_indexes') notes.push(t('insights.unused.neverReset'));
  if (u.resets_on_restart) notes.push(t('insights.unused.restart'));
  if (u.source === 'performance_schema') notes.push(t('insights.unused.openedOnly'));
  notes.push(t('insights.unused.caution'));
  return notes;
}

/**
 * @param {object} ctx  route context
 * @param {object} r  db.indexHealth result
 */
export function healthCard({ conn, db, schema, caps = {} }, r) {
  const structureLink = (table) => h('a', {
    href: href.table(conn, db, schema, table, 'structure'), class: 'btn btn-ghost btn-sm shrink-0',
    'aria-label': t('insights.structureOf', { table }),
  }, icon('columns'), h('span', { class: 'max-sm:sr-only' }, t('table.tab.structure')));

  function item(table, title, explain, actions) {
    return h('li', { class: 'flex flex-wrap items-start gap-x-3 gap-y-1.5 px-4 py-2.5 text-[13px]' },
      h('div', { class: 'min-w-0 flex-1 basis-64' },
        h('div', { class: 'break-words font-medium' }, title),
        h('p', { class: 'mt-0.5 text-[12.5px] text-muted' }, explain)),
      h('div', { class: 'flex shrink-0 flex-wrap gap-1' }, structureLink(table), ...(actions || [])));
  }

  const indexItem = (x, explain) => item(x.table, t('insights.item.indexOn', { index: x.index, table: x.table }), explain, [copyBtn(x.index, x.drop_sql)]);

  function unusedGroup(u) {
    if (u.available) {
      return group('ins-unused', t('insights.unused.title'), (u.items || []).map((x) => indexItem(x, [t('insights.unused.explain'), ' ', mono(colsText(x.columns))])), unusedNotes(u));
    }
    const key = { disabled: 'insights.unused.disabled', no_privilege: 'insights.unused.noPrivilege' }[u.reason] || 'insights.unused.error';
    return h('section', { class: 'space-y-1 px-4 py-3', 'aria-labelledby': 'ins-unused' },
      h('h3', { id: 'ins-unused', class: 'text-[13px] font-semibold' }, t('insights.unused.title')),
      h('p', { class: 'flex items-start gap-1.5 text-[12.5px] text-muted' }, icon('info', 'mt-0.5 size-3.5 shrink-0'), t(key, { source: u.source || '' })));
  }

  const u = r.unused || {};
  const sections = [
    group('ins-dup', t('insights.dup.title'), (r.duplicates || []).map((x) => indexItem(x,
      [t('insights.dup.explain', { other: x.duplicate_of }), ' ', mono(colsText(x.columns))]))),
    group('ins-red', t('insights.redundant.title'), (r.redundant || []).map((x) => indexItem(x,
      t('insights.redundant.explain', { columns: colsText(x.columns), other: x.covered_by, otherColumns: colsText(x.covered_by_columns) })))),
    caps.index_usage !== false && u.reason !== 'unsupported' ? unusedGroup(u) : null,
    group('ins-nopk', t('insights.nopk.title'), (r.no_primary_key || []).map((x) => item(x.table,
      h('span', { dir: 'auto' }, x.table),
      [t('insights.nopk.explain'), x.unique_index ? ` ${t('insights.nopk.unique', { index: x.unique_index })}` : '']))),
    group('ins-fk', t('insights.fk.title'), (r.unindexed_foreign_keys || []).map((x) => item(x.table,
      t('insights.item.fkOn', { name: x.name, table: x.table }),
      t('insights.fk.explain', { columns: colsText(x.columns), ref: x.ref_table, table: x.table })))),
  ];
  return h('section', { class: 'card overflow-hidden', 'aria-labelledby': 'ins-health' },
    h('div', { class: 'space-y-1 p-4 pb-3' },
      h('div', { class: 'flex flex-wrap items-baseline gap-x-3' },
        h('h2', { id: 'ins-health', class: 'me-auto text-[15px] font-semibold' }, t('insights.health.title')),
        h('span', { class: 'text-xs text-muted tabular-nums' }, t('insights.health.checked', { tables: fmtNumber(r.tables), indexes: fmtNumber(r.indexes) }))),
      h('p', { class: 'text-[13px] text-muted' }, t('insights.health.desc'))),
    h('div', { class: 'divide-y divide-border border-t border-border' }, sections));
}
