/**
 * Schema diff: the comparison result (summary, tree of changes with checkboxes, DDL detail).
 * @module views/_diff-result
 */
import { h, cls, uid, setChildren } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { emptyState, callout, spinner } from '../ui/feedback.js';
import { t, fmtNumber } from '../i18n/index.js';
import { api } from '../api.js';
import { storage } from '../store.js';
import { groupChanges, actionOf } from '../diff/plan.js';
import { ddlDiff } from './_diff-ddl.js';

const GROUP_ICON = { table: 'table', view: 'eye', routine: 'function', trigger: 'zap', event: 'calendar' };
const ACTION_BADGE = { added: 'badge-success', removed: 'badge-danger', changed: 'badge-warning', renamed: 'badge-accent' };
const ACTION_MARK = { added: '+', removed: '−', changed: '~', renamed: '→' };

/**
 * One comparison.
 * @typedef {object} DiffRun
 * @property {{source: object, target: object, options: object}} request  of diff.compare
 * @property {object} result                                             of diff.compare
 * @property {Set<string>} selected                                      ids of the included changes
 */

/** Database (with schema) of one side of a result. */
export const sideName = (s) => `${s.db}${s.schema ? `.${s.schema}` : ''}`;

const kindLabel = (c) => t(`diff.kind.${c.kind}`);

/** What a change does, as one line of SQL-like text. */
const describe = (c) => {
  const a = c.after || {};
  const b = c.before || {};
  const cols = (x) => (x.columns || []).join(', ');
  switch (c.kind) {
    case 'column_added': return a.definition;
    case 'column_removed': return b.definition;
    case 'column_renamed': return `${b.name} → ${a.name}`;
    case 'column_changed': return `${b.definition} → ${a.definition}`;
    case 'index_added': return a.definition;
    case 'index_removed': return b.definition;
    // the raw DDL tells apart what the columns do not (expressions, partial indexes)
    case 'index_changed': return `${b.definition === a.definition && b.ddl && a.ddl ? `${b.ddl} → ${a.ddl}` : `${b.definition} → ${a.definition}`}${c.fields?.includes('name') ? ` · ${b.name} → ${a.name}` : ''}`;
    case 'fk_added': case 'fk_removed': case 'fk_changed': {
      const fk = (x) => `(${cols(x)}) → ${x.ref_table} (${(x.ref_columns || []).join(', ')})${x.on_delete ? ` ON DELETE ${x.on_delete}` : ''}${x.deferrable ? ` ${x.deferrable}` : ''}`;
      return c.kind === 'fk_changed' ? `${fk(b)}  ⇒  ${fk(a)}` : fk(c.kind === 'fk_added' ? a : b);
    }
    case 'check_added': return a.definition;
    case 'check_removed': return b.definition;
    case 'check_changed': return `${b.definition} → ${a.definition}`;
    case 'option_changed': return (c.fields || []).map((f) => `${t(`diff.field.${f}`)}: ${b[f] ?? '—'} → ${a[f] ?? '—'}`).join(' · ');
    case 'table_added': return t('diff.tableColumns', { n: a.columns ?? 0 });
    default: return '';
  }
};

function summaryChips(summary) {
  const chips = [];
  for (const type of ['table', 'view', 'routine', 'trigger', 'event']) {
    const s = summary[`${type}s`];
    if (!s || !(s.added + s.removed + s.changed)) continue;
    const parts = [];
    if (s.added) parts.push(h('span', { class: 'text-success', dir: 'ltr' }, `+${fmtNumber(s.added)}`, h('span', { class: 'sr-only' }, ` ${t('diff.action.added')}`)));
    if (s.removed) parts.push(h('span', { class: 'text-danger', dir: 'ltr' }, `−${fmtNumber(s.removed)}`, h('span', { class: 'sr-only' }, ` ${t('diff.action.removed')}`)));
    if (s.changed) parts.push(h('span', { class: 'text-warning', dir: 'ltr' }, `~${fmtNumber(s.changed)}`, h('span', { class: 'sr-only' }, ` ${t('diff.action.changed')}`)));
    chips.push(h('li', { class: 'inline-flex items-center gap-2 rounded-md border border-border bg-surface px-3 py-1 text-[12.5px]' },
      icon(GROUP_ICON[type], 'size-3.5 text-muted'), h('span', { class: 'font-medium' }, t(`diff.group.${type}`)), ...parts));
  }
  if (summary.destructive) {
    chips.push(h('li', { class: 'inline-flex items-center gap-1.5 rounded-md bg-danger-soft px-3 py-1 text-[12.5px] text-danger' },
      icon('warning', 'size-3.5'), t('diff.destructiveCount', { n: fmtNumber(summary.destructive) })));
  }
  return h('ul', { class: 'flex flex-wrap gap-2', 'aria-label': t('diff.summary') }, chips);
}

/**
 * What the detail pane shows: a table (with all its changes) or one other object.
 * @typedef {{type: 'table', key: string, group: object}|{type: 'object', id: string, change: object}} DiffFocus
 */
const focusOf = (g) => (g.type === 'table' ? { type: 'table', key: g.key, group: g } : { type: 'object', id: g.changes[0].id, change: g.changes[0] });

/** DDL of the focused object before (target) and after (source); '' when it does not exist or can't be read. */
async function loadDdl(focus, request) {
  if (focus.type === 'object') return [focus.change.before?.ddl || '', focus.change.after?.ddl || ''];
  const g = focus.group;
  const ddl = (side) => api('table.ddl', { conn: side.conn, db: side.db, schema: side.schema || undefined, table: g.name }).then((r) => r.sql, () => '');
  return Promise.all([
    g.action === 'added' ? '' : ddl(request.target),
    g.action === 'removed' ? '' : ddl(request.source),
  ]);
}

/**
 * @param {HTMLElement} box  container
 * @param {(btn: HTMLButtonElement) => void} onGenerate
 * @param {() => void} onSelect  other changes are included now: a script made before is out of date
 * @returns {{show: (run: DiffRun) => void}}
 */
export function createResultView(box, onGenerate, onSelect) {
  /** @type {DiffRun} */
  let run;
  /** @type {DiffFocus|null} */
  let focus = null;
  let collapsed = new Set(); // group keys
  let mode = storage.get('diff.mode', 'split') === 'unified' ? 'unified' : 'split';
  let detailSeq = 0;

  const tree = h('div', { class: 'card min-w-0 overflow-hidden' });
  const detail = h('section', { class: 'card min-w-0 overflow-hidden', 'aria-labelledby': 'diff-detail-h' });
  const selCount = h('span', { class: 'text-[13px] text-muted', 'aria-live': 'polite' });

  function show(next) {
    run = next;
    collapsed = new Set();
    const groups = groupChanges(run.result.changes);
    focus = groups[0] ? focusOf(groups[0]) : null;
    const { source, target, summary, changes, warnings = [] } = run.result;
    const notes = warnings.map((w) => callout('warning', t(`diff.warn.${w.code}`, w.params)));
    if (!changes.length) {
      setChildren(box, ...notes, h('div', { class: 'card' }, emptyState({
        icon: 'circle-check', title: t(notes.length ? 'diff.noComparedDifferences' : 'diff.noDifferences'),
        message: notes.length ? null : t('diff.noDifferencesHelp', { source: sideName(source), target: sideName(target) }),
      })));
      return;
    }
    setChildren(box,
      ...notes,
      summaryChips(summary),
      selectionToolbar(),
      h('div', { class: 'grid gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]' }, tree, detail));
    drawTree();
    drawDetail();
  }

  function selectionToolbar() {
    const { result: { changes }, selected } = run;
    const destructive = changes.filter((c) => c.destructive);
    return h('div', { class: 'flex flex-wrap items-center gap-2' },
      h('button', { type: 'button', class: 'btn btn-sm', onClick: () => { changes.forEach((c) => selected.add(c.id)); selectionChanged(); } }, t('diff.selectAll')),
      h('button', { type: 'button', class: 'btn btn-sm', onClick: () => { selected.clear(); selectionChanged(); } }, t('diff.selectNone')),
      destructive.length ? h('button', { type: 'button', class: 'btn btn-sm', onClick: () => { destructive.forEach((c) => selected.delete(c.id)); selectionChanged(); } }, icon('warning'), t('diff.skipDestructive')) : null,
      selCount,
      destructive.length ? h('span', { class: 'text-[13px] text-muted' }, t('diff.destructiveUnticked')) : null,
      h('div', { class: 'flex-1' }),
      h('button', { type: 'button', class: 'btn btn-primary', onClick: (e) => onGenerate(e.currentTarget) }, icon('file-code'), t('diff.generate')));
  }

  function selectionChanged() {
    onSelect();
    drawTree();
  }

  function drawTree() {
    selCount.textContent = t('diff.selectedCount', { n: fmtNumber(run.selected.size), total: fmtNumber(run.result.changes.length) });
    const controls = () => [...tree.querySelectorAll('button, input')];
    const focused = controls().indexOf(document.activeElement); // drawn anew, always the same number
    setChildren(tree,
      h('div', { class: 'flex items-center justify-between border-b border-border px-3 py-2' },
        h('h2', { class: 'text-[13px] font-semibold' }, t('diff.changes'))),
      h('ul', { class: 'divide-y divide-border', 'aria-label': t('diff.changes') }, groupChanges(run.result.changes).map(groupItem)));
    controls()[focused]?.focus({ preventScroll: true });
  }

  /** One table, or all changed objects of another type. */
  function groupItem(g) {
    const ids = g.changes.map((c) => c.id);
    const n = ids.filter((id) => run.selected.has(id)).length;
    const gcb = h('input', {
      type: 'checkbox', class: 'checkbox', checked: n === ids.length,
      'aria-label': t('diff.includeGroup', { name: g.type === 'table' ? g.name : t(`diff.group.${g.type}`) }),
      onChange: () => { ids.forEach((id) => (gcb.checked ? run.selected.add(id) : run.selected.delete(id))); selectionChanged(); },
    });
    gcb.indeterminate = n > 0 && n < ids.length;
    const listId = uid('dg');
    const open = !collapsed.has(g.key);
    const isTable = g.type === 'table';
    const focused = isTable && focus?.type === 'table' && focus.key === g.key;
    const hasDestructive = g.changes.some((c) => c.destructive);
    const header = h('div', { class: cls('flex min-h-10 items-center gap-2 px-3 py-1.5', focused && 'bg-accent-soft') },
      h('button', {
        type: 'button', class: 'btn btn-ghost btn-sm btn-icon -ms-1', 'aria-expanded': String(open), 'aria-controls': listId,
        'aria-label': open ? t('diff.collapse') : t('diff.expand'),
        onClick: () => { if (open) collapsed.add(g.key); else collapsed.delete(g.key); drawTree(); },
      }, icon(open ? 'chevron-down' : 'chevron-right')),
      gcb,
      isTable
        ? h('button', {
          type: 'button', class: 'flex min-w-0 flex-1 items-center gap-2 text-start text-[13px] font-medium hover:underline', 'aria-current': focused ? 'true' : null,
          onClick: () => { focus = focusOf(g); drawTree(); drawDetail(); },
        }, icon('table', 'text-muted'), h('span', { class: 'truncate', dir: 'auto' }, g.name))
        : h('span', { class: 'flex min-w-0 flex-1 items-center gap-2 text-[13px] font-semibold' }, icon(GROUP_ICON[g.type], 'text-muted'), t(`diff.group.${g.type}`)),
      hasDestructive ? h('span', { class: 'text-danger', title: t('diff.destructive') }, icon('warning', 'size-3.5'), h('span', { class: 'sr-only' }, t('diff.destructive'))) : null,
      isTable && g.own ? h('span', { class: cls('badge', ACTION_BADGE[g.action]) }, g.action === 'added' ? icon('plus') : null, t(`diff.action.${g.action}`)) : h('span', { class: 'badge' }, fmtNumber(g.changes.length)));
    // an added / removed table has nothing to list below its own row
    const children = g.changes.filter((c) => !(isTable && c === g.own && g.changes.length === 1));
    return h('li', {}, header, h('ul', { id: listId, class: 'pb-1', hidden: !open }, children.map((c) => changeItem(c, isTable))));
  }

  function changeItem(c, isTable) {
    const id = uid('dch');
    const action = actionOf(c.kind);
    const objFocused = focus?.type === 'object' && focus.id === c.id;
    const cb = h('input', {
      id, type: 'checkbox', class: 'checkbox mt-0.5', checked: run.selected.has(c.id),
      onChange: () => { if (cb.checked) run.selected.add(c.id); else run.selected.delete(c.id); selectionChanged(); },
    });
    const text = describe(c);
    return h('li', { class: cls('flex items-start gap-2 py-1.5 pe-3 ps-12', objFocused && 'bg-accent-soft', !run.selected.has(c.id) && 'text-muted') },
      cb,
      h('div', { class: 'min-w-0 flex-1' },
        h('label', { for: id, class: 'flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[13px]' },
          h('span', { class: cls('font-mono text-xs', action === 'added' ? 'text-success' : action === 'removed' ? 'text-danger' : 'text-warning'), 'aria-hidden': 'true' }, ACTION_MARK[action] || '~'),
          h('span', {}, kindLabel(c)),
          h('span', { class: 'font-mono text-[12.5px] font-medium', dir: 'ltr' }, c.object),
          c.destructive ? h('span', { class: 'badge badge-danger' }, icon('warning'), t('diff.destructive')) : null,
          c.null_rows ? h('span', { class: 'badge badge-danger' }, t('diff.nullRows', { n: fmtNumber(c.null_rows) })) : null),
        text ? h('div', { class: 'mt-0.5 font-mono text-xs text-muted [overflow-wrap:anywhere]', dir: 'ltr' }, text) : null,
        c.fields?.length && c.kind === 'column_changed' ? h('div', { class: 'mt-0.5 text-xs text-muted' }, c.fields.map((f) => t(`diff.field.${f}`)).join(', ')) : null,
        !isTable ? h('button', {
          type: 'button', class: 'mt-1 inline-flex items-center gap-1 text-xs link', 'aria-current': objFocused ? 'true' : null,
          onClick: () => { focus = { type: 'object', id: c.id, change: c }; drawTree(); drawDetail(); },
        }, icon('file-code', 'size-3.5'), t('diff.showDdl')) : null));
  }

  async function drawDetail() {
    if (!focus) { setChildren(detail, h('p', { class: 'p-4 text-[13px] text-muted' }, t('diff.pickObject'))); return; }
    const token = ++detailSeq;
    const modeBtns = h('div', { class: 'flex gap-1', role: 'group', 'aria-label': t('diff.viewMode') },
      ['split', 'unified'].map((m) => h('button', {
        type: 'button', class: 'btn btn-ghost btn-sm', 'aria-pressed': String(mode === m),
        onClick: () => { mode = m; storage.set('diff.mode', m); drawDetail(); },
      }, icon(m === 'split' ? 'columns' : 'rows'), t(`diff.mode.${m}`))));
    let title;
    let sub;
    let destructive = false;
    if (focus.type === 'table') {
      const g = focus.group;
      title = g.name;
      sub = g.own ? t(`diff.kind.${g.own.kind}`) : t('diff.tableChanges', { n: g.changes.length });
      destructive = g.changes.some((c) => c.destructive);
    } else {
      const c = focus.change;
      title = c.object;
      sub = `${t(`diff.type.${c.object_type}`)} · ${kindLabel(c)}`;
    }
    const body = h('div', { class: 'space-y-3 p-3' }, spinner({ label: t('common.loading') }));
    setChildren(detail,
      h('div', { class: 'flex flex-wrap items-center gap-2 border-b border-border px-3 py-2' },
        h('div', { class: 'min-w-0 flex-1' },
          h('h2', { id: 'diff-detail-h', class: 'truncate font-mono text-[13px] font-semibold', dir: 'ltr' }, title),
          h('p', { class: 'text-xs text-muted' }, sub)),
        modeBtns),
      body);
    const [before, after] = await loadDdl(focus, run.request);
    if (token !== detailSeq) return;
    setChildren(body, destructive ? callout('danger', t('diff.destructiveHelp')) : null, ddlDiff(before, after, mode));
  }

  return { show };
}
