/**
 * Database overview: the list of tables and views — filter, sorting, selection with bulk actions
 * (export, optimize, empty, drop) and the per-table menu.
 * @module views/_database-tables
 */
import { h, cls, debounce, setChildren } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { confirmDialog, openModal } from '../ui/modal.js';
import { toast, toastError } from '../ui/toast.js';
import { emptyState } from '../ui/feedback.js';
import { bindMenu, bindContextMenu } from '../ui/menu.js';
import { createDataGrid } from '../ui/datagrid.js';
import { t, plural, fmtNumber, fmtBytes } from '../i18n/index.js';
import { api } from '../api.js';
import { href, navigate } from '../router.js';
import { invalidate } from '../data.js';

/** Tables and views of a db.objects result (engines may list views in both). */
function tablesAndViews(objects) {
  const seen = new Set();
  return [...(objects.tables || []), ...(objects.views || []).map((v) => ({ type: 'view', ...v }))].filter((x) => (seen.has(x.name) ? false : seen.add(x.name)));
}

/** Sort by a column (`size` = data + index); empty values last in both directions. */
function sortItems(items, sortKey, sortDir) {
  const coll = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });
  const val = (x) => (sortKey === 'size' ? (x.data_size || 0) + (x.index_size || 0) : x[sortKey]);
  return [...items].sort((a, b) => {
    const va = val(a);
    const vb = val(b);
    if (va === vb) return 0;
    if (va === null || va === undefined) return 1;
    if (vb === null || vb === undefined) return -1;
    return (typeof va === 'number' ? va - vb : coll.compare(String(va), String(vb))) * sortDir;
  });
}

/**
 * @param {object} ctx  route context
 * @param {() => Promise<void>} reload  load db.objects again
 * @returns {{filterInput: HTMLElement, bulkBar: HTMLElement, box: HTMLElement, show: (objects: object) => void}}
 */
export function createTableList({ conn, db, schema, caps, readOnly: ro }, reload) {
  const selected = new Set(); // names
  let items = []; // all tables and views
  let filter = '';
  let sortKey = 'name';
  let sortDir = 1;
  let anchor = null; // name of the last clicked row, for shift-click ranges

  const filterInput = h('input', {
    type: 'search', class: 'input input-sm w-full sm:w-64', placeholder: t('db.filter'), 'aria-label': t('db.filter'),
    onInput: debounce(() => { filter = filterInput.value.trim().toLowerCase(); draw(); }, 100),
  });
  const box = h('div', { class: 'card overflow-hidden' });
  const bulkBar = h('div', { class: 'flex flex-wrap items-center gap-2 rounded-lg bg-accent-soft px-3 py-2 text-[13px]', hidden: true, role: 'region', 'aria-label': t('db.bulk.label') });

  function drawBulk() {
    const n = selected.size;
    bulkBar.hidden = n === 0;
    if (!n) return;
    const names = [...selected];
    const tables = names.filter((name) => items.some((x) => x.name === name && x.type !== 'view')); // emptying a view could delete the rows of its table
    setChildren(bulkBar, // skips the null entries (read-only, no maintenance, only views)
      h('span', { class: 'me-auto font-medium' }, plural('db.bulk.selected', n)),
      h('button', { type: 'button', class: 'btn btn-sm', onClick: () => navigate(href.export(conn, { db, schema, tables: names.join(',') })) }, icon('download'), t('db.bulk.export')),
      caps.maintenance !== false && !ro && tables.length ? h('button', { type: 'button', class: 'btn btn-sm', onClick: () => maintenance(tables, 'optimize') }, icon('sparkles'), t('db.bulk.optimize')) : null,
      ro || !tables.length ? null : h('button', { type: 'button', class: 'btn btn-sm', onClick: () => bulk('table.empty', tables) }, icon('eraser'), t('db.bulk.empty')),
      ro ? null : h('button', { type: 'button', class: 'btn btn-danger btn-sm', onClick: () => bulk('table.drop', names) }, icon('trash'), t('common.drop')),
      h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon', 'aria-label': t('db.bulk.clear'), onClick: () => { selected.clear(); draw(); } }, icon('x')));
  }

  function draw() {
    const shown = sortItems(items.filter((x) => !filter || x.name.toLowerCase().includes(filter) || (x.comment || '').toLowerCase().includes(filter)), sortKey, sortDir);
    for (const n of [...selected]) if (!shown.some((x) => x.name === n)) selected.delete(n);
    drawBulk();
    if (!shown.length) {
      box.replaceChildren(emptyState({
        icon: 'table', title: filter ? t('sidebar.noMatches') : t('db.noTables'),
        actions: filter || ro ? [] : [h('a', { href: href.createTable(conn, db, schema), class: 'btn btn-primary btn-sm' }, icon('plus'), t('db.createTable'))],
      }));
      return;
    }
    const toggle = (i, checked, range) => {
      const from = range ? shown.findIndex((x) => x.name === anchor) : -1;
      if (from >= 0) {
        const [a, b] = from < i ? [from, i] : [i, from];
        for (let k = a; k <= b; k++) selected.add(shown[k].name);
      } else if (checked) selected.add(shown[i].name); else selected.delete(shown[i].name);
      anchor = shown[i].name;
      draw();
    };
    const tbody = h('tbody', {}, shown.map((x, i) => tableRow(x, (checked, range) => toggle(i, checked, range))));
    bindContextMenu(tbody, (e) => {
      const tr = e.target?.closest?.('tr[data-name]');
      return tr ? itemMenu({ name: tr.dataset.name, type: tr.dataset.type }) : null;
    });
    box.replaceChildren(h('div', { class: 'overflow-x-auto' }, h('table', { class: 'table-grid' },
      h('thead', {}, h('tr', {},
        h('th', { class: 'w-10' }, selectAll(shown)),
        sortHeader('name', t('db.col.name')),
        sortHeader('rows', t('db.col.rows'), 'num'),
        sortHeader('size', t('db.col.size'), 'num hidden sm:table-cell'),
        sortHeader('engine', t('db.col.engine'), 'hidden md:table-cell'),
        sortHeader('collation', t('db.col.collation'), 'hidden lg:table-cell'),
        h('th', { class: 'hidden xl:table-cell' }, t('db.col.comment')),
        h('th', {}, h('span', { class: 'sr-only' }, t('common.actions'))))),
      tbody)));
  }

  function sortHeader(key, label, extra) {
    const active = sortKey === key;
    return h('th', { class: extra, 'aria-sort': active ? (sortDir > 0 ? 'ascending' : 'descending') : 'none' },
      h('button', { type: 'button', class: cls('inline-flex items-center gap-1 hover:text-fg', active && 'text-fg'), onClick: () => { if (sortKey === key) sortDir = -sortDir; else { sortKey = key; sortDir = key === 'name' ? 1 : -1; } draw(); } },
        label, active ? icon(sortDir > 0 ? 'arrow-up' : 'arrow-down', 'size-3') : null));
  }

  function selectAll(shown) {
    const allChecked = shown.every((x) => selected.has(x.name));
    const headCb = h('input', {
      type: 'checkbox', class: 'checkbox', checked: allChecked, 'aria-label': t('grid.selectAll'),
      onChange: () => { if (headCb.checked) shown.forEach((x) => selected.add(x.name)); else selected.clear(); draw(); },
    });
    headCb.indeterminate = !allChecked && shown.some((x) => selected.has(x.name));
    return headCb;
  }

  /** @param {(checked: boolean, range: boolean) => void} onSelect */
  function tableRow(x, onSelect) {
    const cb = h('input', {
      type: 'checkbox', class: 'checkbox', checked: selected.has(x.name), 'aria-label': t('db.selectTable', { name: x.name }),
      onClick: (e) => onSelect(cb.checked, e.shiftKey),
    });
    const isView = x.type === 'view';
    return h('tr', { 'aria-selected': String(selected.has(x.name)), 'data-name': x.name, 'data-type': x.type },
      h('td', { class: 'w-10' }, cb),
      h('td', { class: 'max-w-[16rem]' },
        h('a', { href: href.table(conn, db, schema, x.name, 'browse'), class: 'link inline-flex max-w-full items-center gap-2 font-medium' },
          icon(isView ? 'eye' : 'table', 'text-muted'), h('span', { class: 'truncate', dir: 'auto' }, x.name)),
        isView ? h('span', { class: 'badge ms-2' }, t('db.view')) : null),
      h('td', { class: 'num' }, x.rows === null || x.rows === undefined ? '—' : fmtNumber(x.rows)),
      h('td', { class: 'num hidden sm:table-cell' }, isView ? '—' : fmtBytes((x.data_size || 0) + (x.index_size || 0))),
      h('td', { class: 'hidden text-muted md:table-cell' }, x.engine || '—'),
      h('td', { class: 'hidden lg:table-cell' }, h('span', { class: 'font-mono text-xs text-muted' }, x.collation || '—')),
      h('td', { class: 'hidden max-w-[18rem] truncate text-muted xl:table-cell', dir: 'auto', title: x.comment || '' }, x.comment || ''),
      h('td', { class: 'w-10 text-end' }, rowMenuBtn(x)));
  }

  function itemMenu(x) {
    const isView = x.type === 'view';
    const go = (tab) => () => navigate(href.table(conn, db, schema, x.name, tab));
    return [
      { label: t('table.tab.browse'), icon: 'table-2', onSelect: go('browse') },
      { label: t('table.tab.structure'), icon: 'columns', onSelect: go('structure') },
      { label: t('table.tab.sql'), icon: 'terminal', onSelect: go('sql') },
      { label: t('table.tab.ddl'), icon: 'file-code', onSelect: go('ddl') },
      ...(isView ? [] : [{ label: t('table.tab.ops'), icon: 'wrench', onSelect: go('ops') }]),
      { separator: true },
      { label: t('export.thisTable'), icon: 'download', onSelect: () => navigate(href.export(conn, { db, schema, tables: x.name })) },
      ...(isView || ro ? [] : [{ label: t('import.intoTable'), icon: 'upload', onSelect: () => navigate(href.import(conn, { db, schema, table: x.name })) }]),
      ...(ro ? [] : [
        { separator: true },
        ...(isView ? [] : [{ label: t('db.bulk.empty'), icon: 'eraser', danger: true, onSelect: () => bulk('table.empty', [x.name]) }]),
        { label: t('common.drop'), icon: 'trash', danger: true, onSelect: () => bulk('table.drop', [x.name]) },
      ]),
    ];
  }

  function rowMenuBtn(x) {
    const b = h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon', 'aria-label': t('common.moreActionsFor', { name: x.name }) }, icon('ellipsis'));
    bindMenu(b, () => itemMenu(x), { align: 'end' });
    return b;
  }

  async function bulk(action, names) {
    const drop = action === 'table.drop';
    const n = names.length;
    const list = names.length > 8 ? `${names.slice(0, 8).join(', ')}, …` : names.join(', ');
    const ok = await confirmDialog({
      title: drop ? t('db.confirm.dropTitle', { n }) : t('db.confirm.emptyTitle', { n }),
      message: drop ? t('db.confirm.dropMessage', { names: list }) : t('db.confirm.emptyMessage', { names: list }),
      danger: true,
      confirmLabel: drop ? t('common.drop') : t('db.bulk.empty'),
    });
    if (!ok) return;
    try {
      await api(action, { conn, db, schema, tables: names });
      toast.success(drop ? t('db.dropped', { n }) : t('db.emptied', { n }));
      names.forEach((x) => selected.delete(x));
      invalidate(conn, db);
      await reload();
    } catch (e) { toastError(e); }
  }

  async function maintenance(names, op) {
    try {
      const res = await api('table.maintenance', { conn, db, schema, tables: names, op });
      const grid = createDataGrid({ columns: (res.columns || []).map((c) => (typeof c === 'string' ? { name: c } : c)), rows: res.rows || [], selectable: false, className: 'h-80 overflow-hidden rounded-lg border border-border' });
      openModal({ title: t('db.maintenanceResult', { op }), body: grid.el, size: 'xl' }).closed.then(() => grid.destroy());
      invalidate(conn, db);
    } catch (e) { toastError(e); }
  }

  return { filterInput, bulkBar, box, show(objects) { items = tablesAndViews(objects); draw(); } };
}
