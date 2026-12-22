/**
 * Row insert/edit form generated from TableInfo columns: type-appropriate inputs, NULL toggle,
 * DEFAULT handling, enum/set selects and a searchable foreign-key value picker.
 * Opens as a dialog (full-screen sheet on phones).
 * @module ui/rowform
 */
import { h, cls, uid, debounce } from './dom.js';
import { icon } from './icons.js';
import { openModal } from './modal.js';
import { t } from '../i18n/index.js';
import { prettyJson } from '../sql/highlight.js';

const INT = /^(tiny|small|medium|big)?int|^integer|^serial|^bigserial|^year/i;
const DEC = /^dec|^numeric|^float|^double|^real|^money/i;
const TEXT = /text|clob|^json|^xml|blob|^long/i;

function enumValues(fullType) {
  const m = /^(?:enum|set)\s*\((.*)\)\s*$/is.exec(fullType || '');
  if (!m) return null;
  const out = [];
  const re = /'((?:[^']|'')*)'/g;
  let x;
  while ((x = re.exec(m[1]))) out.push(x[1].replace(/''/g, "'"));
  return out;
}

/** Map a column to an input descriptor. */
function inputKind(col) {
  const type = String(col.type || '').toLowerCase();
  const full = String(col.full_type || col.type || '');
  if (/^enum/i.test(full)) return { kind: 'enum', options: enumValues(full) || [] };
  if (/^set/i.test(full)) return { kind: 'set', options: enumValues(full) || [] };
  if (/^(bool|boolean)$/.test(type) || /^tinyint\(1\)/i.test(full) || type === 'bit') return { kind: 'bool' };
  if (INT.test(type)) return { kind: 'number', step: '1' };
  if (DEC.test(type)) return { kind: 'decimal' };
  if (type === 'date') return { kind: 'date' };
  if (/^(datetime|timestamp)/.test(type)) return { kind: 'datetime' };
  if (/^time/.test(type)) return { kind: 'time' };
  if (/json/.test(type)) return { kind: 'json' };
  if (TEXT.test(type)) return { kind: 'textarea' };
  return { kind: 'text' };
}

/** Text a value starts with in its input (NULL, DEFAULT and binary values: empty). */
function startText(v, isBinary) {
  if (v === null || v === undefined || isBinary) return '';
  return typeof v === 'object' ? JSON.stringify(v) : String(v);
}

/** Input element for a kind (see inputKind) showing `text`. */
function createInput({ kind, options }, text, attrs) {
  switch (kind) {
    case 'enum':
      return h('select', { ...attrs, class: 'select' },
        h('option', { value: '' }, '—'),
        options.map((v) => h('option', { value: v, selected: v === text }, v)));
    case 'set': {
      const cur = new Set(text ? text.split(',') : []);
      return h('select', { ...attrs, class: 'select h-auto py-1', multiple: true, size: String(Math.min(5, options.length)) },
        options.map((v) => h('option', { value: v, selected: cur.has(v) }, v)));
    }
    case 'bool':
      return h('select', { ...attrs, class: 'select' },
        h('option', { value: '' }, '—'),
        h('option', { value: '1', selected: text === '1' || text === 'true' }, t('rowform.true')),
        h('option', { value: '0', selected: text === '0' || text === 'false' }, t('rowform.false')));
    case 'json':
    case 'textarea': {
      const json = kind === 'json';
      const input = h('textarea', { ...attrs, class: cls('textarea', json && 'font-mono text-[12.5px]'), rows: json ? 6 : 3, dir: json ? 'ltr' : 'auto', spellcheck: 'false' });
      input.value = json && text ? prettyJson(text) : text;
      return input;
    }
    case 'date':
      return h('input', { ...attrs, class: 'input', type: 'date', value: text.slice(0, 10) });
    case 'datetime':
      return h('input', { ...attrs, class: 'input', type: 'datetime-local', step: '1', value: text.replace(' ', 'T').slice(0, 19) });
    case 'time':
      return h('input', { ...attrs, class: 'input', type: 'time', step: '1', value: text });
    case 'number':
      return h('input', { ...attrs, class: 'input font-mono', type: 'text', inputmode: 'numeric', value: text, dir: 'ltr' });
    case 'decimal':
      return h('input', { ...attrs, class: 'input font-mono', type: 'text', inputmode: 'decimal', value: text, dir: 'ltr' });
    default:
      return h('input', { ...attrs, class: 'input', type: 'text', value: text, dir: 'auto', spellcheck: 'false' });
  }
}

const hasDefault = (col) => !!col.default_kind && col.default_kind !== 'none';

function defaultPlaceholder(col) {
  if (col.auto_increment) return t('rowform.auto');
  return `${t('rowform.default')}${col.default !== null && col.default !== undefined ? `: ${col.default}` : ''}`;
}

/**
 * One column of the form: label, input, NULL checkbox, foreign-key picker and help line.
 * @param {object} col  Column shape
 * @param {object} o  options of openRowForm
 * @param {object} [fk]  single-column foreign key of the column
 * @returns {{name: string, el: HTMLElement, value: () => (string|null|undefined)}}  value() = what to write;
 *   undefined leaves the column out
 */
function createField(col, o, fk) {
  const id = uid('rf');
  const descriptor = inputKind(col);
  const { kind } = descriptor;
  const current = o.values ? o.values[col.name] : undefined;
  const isBinary = !!current && typeof current === 'object' && current.$binary !== undefined;
  const orig = o.mode === 'duplicate' && col.auto_increment ? undefined : current;
  const origText = startText(orig, isBinary);
  const omitEmpty = !['edit', 'bulk'].includes(o.mode) && (col.auto_increment || (o.mode === 'insert' && hasDefault(col)));

  const input = createInput(descriptor, origText, { id, name: col.name, 'aria-describedby': `${id}-h`, disabled: isBinary });
  if (omitEmpty && !origText) input.placeholder = defaultPlaceholder(col);

  const nullBox = col.nullable ? h('input', { type: 'checkbox', class: 'checkbox', checked: orig === null && o.mode !== 'insert', 'aria-label': t('rowform.nullFor', { column: col.name }) }) : null;
  const syncNull = () => { if (nullBox) input.disabled = nullBox.checked || isBinary; };
  nullBox?.addEventListener('change', () => { syncNull(); if (!nullBox.checked) input.focus(); });
  syncNull();

  const picker = fk && o.fkSearch && ['text', 'number', 'decimal'].includes(kind) ? fkPicker(input, col.name, fk, o.fkSearch) : null;

  let dirty = false;
  const markDirty = () => { dirty = true; };
  input.addEventListener('input', markDirty);
  input.addEventListener('change', markDirty);
  nullBox?.addEventListener('change', markDirty);

  function read() {
    if (nullBox?.checked) return null;
    if (kind === 'set') return [...input.selectedOptions].map((x) => x.value).join(',');
    return kind === 'datetime' ? input.value.replace('T', ' ') : input.value;
  }

  /** Edit: only what the user changed. */
  function changedValue() {
    const v = read();
    const changed = v === null ? orig !== null : (orig === null || v !== origText);
    return changed && dirty ? v : undefined;
  }

  function newValue() {
    const v = read();
    // empty + (auto_increment | has a DEFAULT) → omit so the database fills it in
    if (v === '' && (omitEmpty || hasDefault(col))) return undefined;
    // empty non-text field without default: NULL when allowed, otherwise let the DB complain
    if (v === '' && !['text', 'textarea'].includes(kind) && col.nullable) return null;
    return v;
  }

  /** Bulk: the start value as it is (inputs drop fractions of a second), else what was entered; empty changes nothing where text isn't allowed. */
  function bulkValue() {
    if (!dirty) return orig;
    const v = read();
    return v === '' && !['text', 'textarea', 'set'].includes(kind) ? undefined : v;
  }
  const valueOf = { edit: changedValue, bulk: bulkValue }[o.mode] || newValue;

  const el = h('div', { class: 'grid gap-1' },
    h('div', { class: 'flex items-center gap-2' },
      h('label', { for: id, class: 'label mb-0 min-w-0 flex-1 truncate', dir: 'auto' },
        col.primary ? icon('key-round', 'me-1 inline size-3 text-warning') : null, col.name),
      nullBox ? h('label', { class: 'flex items-center gap-1.5 text-xs text-muted' }, nullBox, 'NULL') : null),
    h('div', { class: 'relative' }, input, picker),
    h('p', { id: `${id}-h`, class: 'help font-mono', dir: 'ltr' },
      (col.full_type || col.type || '').toLowerCase(),
      col.auto_increment ? ' · auto_increment' : '',
      fk ? ` → ${fk.ref_table}.${fk.ref_columns[0]}` : '',
      isBinary ? ` · ${t('rowform.binaryReadonly')}` : '',
      col.comment ? ` · ${col.comment}` : ''));

  return {
    name: col.name,
    el,
    value: () => (isBinary ? undefined : valueOf()),
  };
}

/**
 * Open the row form.
 * @param {object} o
 * @param {'insert'|'edit'|'duplicate'|'bulk'} o.mode  bulk: the same values for several rows
 * @param {string} [o.title]
 * @param {string} o.table
 * @param {object[]} o.columns  TableInfo.columns (Column shape)
 * @param {object[]} [o.foreignKeys]  TableInfo.foreign_keys
 * @param {Record<string, any>} [o.values]  current values (edit/duplicate)
 * @param {(column: string, term: string) => Promise<{value: any, label: string}[]>} [o.fkSearch]
 * @param {string} [o.submitLabel]  primary button label (default: Save / Insert)
 * @param {(values: Record<string, any>) => Promise<any>} o.onSubmit  receives only the columns to
 *   write (insert: non-default fields; edit: changed fields). Throw to keep the form open.
 * @returns {Promise<any>} result of onSubmit, or null when cancelled
 */
export async function openRowForm(o) {
  const isEdit = o.mode === 'edit' || o.mode === 'bulk';
  const fkByCol = {};
  (o.foreignKeys || []).forEach((fk) => { if (fk.columns.length === 1) fkByCol[fk.columns[0]] = fk; });
  const fields = o.columns.map((col) => createField(col, o, fkByCol[col.name]));
  const errorBox = h('div', { class: 'border border-danger/30 bg-danger/10 px-3 py-2 text-[13px] text-danger', role: 'alert', hidden: true, dir: 'auto' });
  const form = h('form', { class: 'grid gap-4', novalidate: true, onSubmit: (e) => { e.preventDefault(); submit(); } },
    errorBox,
    fields.map((f) => f.el),
    h('button', { type: 'submit', hidden: true, tabindex: '-1' }));

  const titles = { insert: 'rowform.titleInsert', edit: 'rowform.titleEdit', duplicate: 'rowform.titleDuplicate' };
  const submitBtn = h('button', { type: 'button', class: 'btn btn-primary', onClick: () => submit() }, o.submitLabel || (isEdit ? t('common.save') : t('rowform.insert')));
  const m = openModal({
    title: o.title || t(titles[o.mode], { table: o.table }),
    body: form,
    size: 'lg',
    actions: [h('button', { type: 'button', class: 'btn btn-ghost', onClick: () => m.close(null) }, t('common.cancel')), submitBtn],
  });

  async function submit() {
    const values = {};
    for (const f of fields) {
      const v = f.value();
      if (v !== undefined) values[f.name] = v;
    }
    if (isEdit && !Object.keys(values).length) { m.close(null); return; }
    errorBox.hidden = true;
    submitBtn.disabled = true;
    try {
      const res = await o.onSubmit(values);
      m.close(res === undefined ? values : res);
    } catch (e) {
      errorBox.textContent = e?.message || String(e);
      errorBox.hidden = false;
      errorBox.scrollIntoView({ block: 'nearest' });
    } finally {
      submitBtn.disabled = false;
    }
  }

  return (await m.closed) ?? null;
}

/** Combobox-style suggestions under an input, fed by table.fkValues. */
function fkPicker(input, column, fk, search) {
  const listId = uid('fk');
  const list = h('div', { id: listId, role: 'listbox', class: 'popover absolute inset-x-0 top-full z-10 mt-1 max-h-56 overflow-auto p-1', hidden: true });
  input.setAttribute('role', 'combobox');
  input.setAttribute('aria-autocomplete', 'list');
  input.setAttribute('aria-controls', listId);
  input.setAttribute('aria-expanded', 'false');
  let items = [];
  let idx = -1;
  let seq = 0;
  const close = () => { list.hidden = true; input.setAttribute('aria-expanded', 'false'); idx = -1; };
  const choose = (it) => { input.value = String(it.value); input.dispatchEvent(new Event('input', { bubbles: true })); close(); };
  const render = () => {
    list.replaceChildren(...(items.length ? items.map((it, i) => h('div', {
      role: 'option', id: `${listId}-${i}`, 'aria-selected': String(i === idx),
      class: cls('flex cursor-pointer items-center gap-3 px-2 py-1.5 text-[13px]', i === idx && 'bg-surface-2'),
      onPointerdown: (e) => { e.preventDefault(); choose(it); },
    }, h('span', { class: 'font-mono text-xs text-muted', dir: 'ltr' }, String(it.value)), h('span', { class: 'min-w-0 flex-1 truncate', dir: 'auto' }, it.label ?? ''))) : [h('div', { class: 'px-2 py-1.5 text-[13px] text-muted' }, t('rowform.fkNone'))]));
    if (idx >= 0) input.setAttribute('aria-activedescendant', `${listId}-${idx}`); else input.removeAttribute('aria-activedescendant');
  };
  const load = debounce(async () => {
    const my = ++seq;
    try {
      const res = await search(column, input.value);
      if (my !== seq) return;
      items = res || [];
      idx = -1;
      render();
      list.hidden = false;
      input.setAttribute('aria-expanded', 'true');
    } catch { close(); }
  }, 200);
  input.addEventListener('focus', load);
  input.addEventListener('input', load);
  input.addEventListener('blur', () => setTimeout(close, 120));
  input.addEventListener('keydown', (e) => {
    if (list.hidden) return;
    if (e.key === 'ArrowDown') { e.preventDefault(); idx = Math.min(items.length - 1, idx + 1); render(); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); idx = Math.max(0, idx - 1); render(); }
    else if (e.key === 'Enter' && idx >= 0) { e.preventDefault(); choose(items[idx]); }
    else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); }
  });
  const btn = h('span', { class: 'pointer-events-none absolute end-2 top-2 text-subtle', title: t('rowform.fkHint', { table: fk.ref_table }) }, icon('link', 'size-4'));
  return h('span', {}, list, btn);
}
