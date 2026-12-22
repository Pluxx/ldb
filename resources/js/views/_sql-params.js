/**
 * Asks for the values of the variables in a query (`:customer_id`) before it runs.
 * @module views/_sql-params
 */
import { h, uid } from '../ui/dom.js';
import { openModal } from '../ui/modal.js';
import { t } from '../i18n/index.js';
import { PLAIN_NUMBER, sqlLiteral } from '../ui/sqlliteral.js';
import { findParams, fillParams } from '../sql/params.js';

/** Label, value and type (text / number / NULL) of one variable. */
function createField({ name, numeric }, last) {
  const id = uid('var');
  const error = h('p', { id: `${id}-e`, class: 'help text-danger', role: 'alert', hidden: true });
  const input = h('input', { id, class: 'input min-w-0 flex-1 font-mono', dir: 'auto', autocomplete: 'off', spellcheck: 'false', value: last?.value ?? '' });
  const type = numeric ? 'number' : (last?.type ?? 'text');
  const select = h('select', { class: 'select w-auto', 'aria-label': `${t('structure.col.type')}: ${name}`, onChange: () => sync() },
    [['text', t('sql.params.text')], ['number', t('sql.params.number')], ['null', 'NULL']]
      .filter(([value]) => !numeric || value === 'number')
      .map(([value, label]) => h('option', { value, selected: value === type }, label)));
  const sync = () => { input.disabled = select.value === 'null'; };
  sync();
  return {
    name,
    input,
    el: h('div', {}, h('label', { class: 'label font-mono', for: id, dir: 'ltr' }, `:${name}`), h('div', { class: 'flex gap-2' }, input, select), error),
    entered: () => ({ value: input.value, type: select.value }),
    /** Show or clear the error. @returns {boolean} */
    isValid() {
      const ok = select.value !== 'number' || PLAIN_NUMBER.test(input.value.trim());
      error.hidden = ok;
      error.textContent = ok ? '' : t('sql.params.invalid');
      input.setAttribute('aria-invalid', String(!ok));
      if (ok) input.removeAttribute('aria-describedby'); else input.setAttribute('aria-describedby', error.id);
      return ok;
    },
    literal: (dialect) => (select.value === 'null' ? 'NULL' : sqlLiteral(input.value, dialect, { numeric: select.value === 'number' })),
  };
}

/**
 * @param {string} sql
 * @param {string} dialect
 * @param {Map<string, {value: string, type: string}>} last  values entered before; updated here, never stored
 * @returns {Promise<string|null>}  the SQL to run (unchanged without variables); null: cancelled
 */
export async function askParams(sql, dialect, last) {
  const params = findParams(sql, dialect);
  if (!params.length) return sql;
  const fields = params.map((p) => createField(p, last.get(p.name)));
  const submit = () => {
    const invalid = fields.filter((f) => !f.isValid());
    if (invalid.length) { invalid[0].input.focus(); return; }
    fields.forEach((f) => last.set(f.name, f.entered()));
    m.close(fillParams(sql, dialect, new Map(fields.map((f) => [f.name, f.literal(dialect)]))));
  };
  const m = openModal({
    title: t('sql.params.title'),
    size: 'sm',
    body: h('form', { class: 'space-y-4', novalidate: true, onSubmit: (e) => { e.preventDefault(); submit(); } },
      fields.map((f) => f.el), h('button', { type: 'submit', hidden: true, tabindex: '-1' })),
    actions: [
      h('button', { type: 'button', class: 'btn btn-ghost', onClick: () => m.close(null) }, t('common.cancel')),
      h('button', { type: 'button', class: 'btn btn-primary', onClick: submit }, t('sql.run')),
    ],
    initialFocus: fields[0].input,
  });
  return (await m.closed) ?? null;
}
