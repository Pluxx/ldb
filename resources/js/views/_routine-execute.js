/**
 * Routine editor: run the saved routine (parameter dialog) and show result sets and OUT values.
 * @module views/_routine-execute
 */
import { h, uid, setChildren } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { openModal } from '../ui/modal.js';
import { copyWithToast, toast, announce } from '../ui/toast.js';
import { callout, spinner } from '../ui/feedback.js';
import { createResultView } from '../ui/resultview.js';
import { t, plural, fmtDuration } from '../i18n/index.js';
import { api } from '../api.js';
import { DRIVERS } from './_routine-defs.js';

const INT_RX = /^(tiny|small|medium|big)?int(eger)?\b|^int[248]\b|^(small|big)?serial/i;
/** Types without an empty value: '' would only give a conversion error of the server. */
const NO_EMPTY_RX = /^(date|time|year|interval|uuid|uniqueidentifier|json)/i;
const NUM_RX = /^(decimal|numeric|float|double|real|money)/i;

/**
 * Controls for one argument: value, NULL and (where the engine has them) "use default".
 * @param {object} p      parameter
 * @param {number} i
 * @param {object} [last]  argument of the previous run
 * @param {boolean} defaults  the engine supports parameter defaults
 */
function argControl(p, i, last, defaults) {
  const prev = last || { value: '', null: false, default: p.default !== undefined && p.default !== null };
  const ty = String(p.type || '');
  const isBool = /^bool/i.test(ty) || /^bit$/i.test(ty);
  const valIn = isBool
    ? h('select', { class: 'select font-mono', 'aria-label': p.name || `#${i + 1}` }, ['', 'true', 'false'].map((v) => h('option', { value: v, selected: prev.value === v }, v || '—')))
    : h('input', { class: 'input font-mono', dir: 'ltr', value: prev.value, spellcheck: 'false', autocomplete: 'off', inputmode: INT_RX.test(ty) ? 'numeric' : NUM_RX.test(ty) ? 'decimal' : null, placeholder: ty, 'aria-label': p.name || `#${i + 1}` });
  const nullCb = h('input', { type: 'checkbox', class: 'checkbox', checked: prev.null });
  const hasDefault = p.default !== undefined && p.default !== null && defaults;
  const defCb = hasDefault ? h('input', { type: 'checkbox', class: 'checkbox', checked: prev.default }) : null;
  const sync = () => { valIn.disabled = nullCb.checked || !!defCb?.checked; nullCb.disabled = !!defCb?.checked; };
  nullCb.addEventListener('change', sync);
  defCb?.addEventListener('change', sync);
  sync();
  const id = uid('arg');
  valIn.id = id;
  const error = h('p', { id: `${id}-err`, class: 'text-xs text-danger', hidden: true }, t('routines.exec.needValue'));
  valIn.setAttribute('aria-describedby', error.id);
  const el = h('div', { class: 'space-y-1' },
    h('label', { class: 'label flex flex-wrap items-baseline gap-2', for: id },
      h('span', { class: 'font-mono', dir: 'ltr' }, p.name || `$${i + 1}`),
      h('span', { class: 'font-mono text-xs font-normal text-muted', dir: 'ltr' }, `${p.mode && p.mode !== 'IN' ? `${p.mode} ` : ''}${ty}`)),
    valIn, error,
    h('div', { class: 'flex flex-wrap gap-4' },
      h('label', { class: 'flex min-h-8 items-center gap-2 text-[13px]' }, nullCb, 'NULL'),
      defCb ? h('label', { class: 'flex min-h-8 items-center gap-2 text-[13px]' }, defCb, t('routines.exec.useDefault'), h('code', { class: 'text-xs text-muted', dir: 'ltr' }, p.default)) : null));
  const isText = !isBool && !INT_RX.test(ty) && !NUM_RX.test(ty) && !NO_EMPTY_RX.test(ty);
  /** @returns {boolean} false: a value is missing (marked) */
  const check = () => {
    const missing = !isText && !valIn.disabled && !valIn.value.trim();
    error.hidden = !missing;
    valIn.setAttribute('aria-invalid', String(missing));
    return !missing;
  };
  return { el, check, focus: () => valIn.focus(), read: () => ({ value: nullCb.checked ? null : valIn.value, null: nullCb.checked, default: !!defCb?.checked }) };
}

function outValues(out) {
  return h('div', { class: 'border-b border-border px-3 py-2' },
    h('h3', { class: 'mb-1 text-xs font-semibold text-muted' }, t('routines.exec.outValues')),
    h('dl', { class: 'grid grid-cols-[auto_1fr] gap-x-4 gap-y-0.5 text-[13px]' }, out.flatMap((o) => [
      h('dt', { class: 'font-mono text-muted', dir: 'ltr' }, o.name),
      h('dd', { class: 'min-w-0 truncate font-mono', dir: 'auto', 'data-out': o.name }, o.value === null ? h('span', { class: 'text-subtle' }, 'NULL') : typeof o.value === 'object' ? JSON.stringify(o.value) : String(o.value)),
    ])));
}

/**
 * @param {object} o
 * @param {{conn: string, db: string, schema?: string}} o.base
 * @param {object} o.info     routine.info of the saved routine
 * @param {string} o.driver
 * @param {string} o.quote    identifier quote character
 * @param {() => boolean} o.isDirty  there are unsaved changes (the saved version is run)
 * @returns {{box: HTMLElement, open: () => Promise<void>}}
 */
export function createExecutor({ base, info, driver, quote, isDirty }) {
  const box = h('section', { class: 'flex min-h-0 flex-col border-t border-border bg-surface max-h-[60%]', hidden: true, 'aria-label': t('routines.exec.results') });
  const lastArgs = new Map();
  let resultViews = [];

  function clearResults() {
    resultViews.forEach((v) => v.destroy());
    resultViews = [];
  }

  async function open() {
    if (isDirty()) toast.info(t('routines.exec.savedVersion'));
    const params = info.parameters || [];
    const controls = new Map();
    params.forEach((p, i) => { if (p.mode !== 'OUT') controls.set(i, argControl(p, i, lastArgs.get(i), DRIVERS[driver].defaults)); });
    const go = () => {
      const missing = [...controls.values()].filter((c) => !c.check());
      if (missing.length) { missing[0].focus(); return; }
      const args = params.map((p, i) => (controls.has(i) ? controls.get(i).read() : { value: null, null: true }));
      args.forEach((a, i) => lastArgs.set(i, a));
      m.close(args);
    };
    const runBtn = h('button', { type: 'button', class: 'btn btn-primary', onClick: go }, icon('play'), t('routines.exec.run'));
    const m = openModal({
      title: t('routines.exec.title', { name: info.name }),
      description: controls.size ? t('routines.exec.description') : t('routines.exec.noParams'),
      size: 'md',
      body: h('form', { class: 'space-y-4', onSubmit: (e) => { e.preventDefault(); go(); } }, [...controls.values()].map((c) => c.el), h('button', { type: 'submit', hidden: true, tabindex: '-1' })),
      actions: [h('button', { type: 'button', class: 'btn', onClick: () => m.close(null) }, t('common.cancel')), runBtn],
      initialFocus: controls.size ? undefined : runBtn,
    });
    const args = await m.closed;
    if (!args) return;
    await execute(args);
  }

  async function execute(args) {
    box.hidden = false;
    clearResults();
    setChildren(box, h('div', { class: 'flex flex-1 items-center justify-center p-6' }, spinner({ label: t('routines.exec.running') })));
    const started = performance.now();
    try {
      const res = await api('routine.execute', { ...base, name: info.name, type: info.type, ...(info.signature !== undefined ? { signature: info.signature } : {}), args });
      draw(res, performance.now() - started);
    } catch (e) {
      setChildren(box, header(null), h('div', { class: 'overflow-auto p-4' }, callout('danger', h('div', {},
        h('div', { class: 'font-medium', dir: 'auto' }, e.message),
        e.sql ? h('pre', { class: 'mt-2 overflow-auto font-mono text-xs', dir: 'ltr' }, e.sql) : null))));
      announce(e.message);
    }
  }

  function header(res, ms) {
    return h('div', { class: 'flex flex-wrap items-center gap-2 border-b border-border px-3 py-1.5 text-xs' },
      h('h2', { class: 'font-semibold' }, t('routines.exec.results')),
      ms !== undefined ? h('span', { class: 'flex items-center gap-1 text-muted tabular-nums' }, icon('timer', 'size-3.5'), fmtDuration(ms)) : null,
      res ? h('code', { class: 'min-w-0 flex-1 truncate font-mono text-xs text-muted', dir: 'ltr', title: res.sql }, res.sql) : h('span', { class: 'flex-1' }),
      res ? h('button', { type: 'button', class: 'btn btn-ghost btn-sm', onClick: () => copyWithToast(res.sql) }, icon('copy'), h('span', { class: 'max-sm:sr-only' }, t('routines.exec.copyCall'))) : null,
      h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon', 'aria-label': t('routines.exec.closeResults'), onClick: () => { box.hidden = true; clearResults(); } }, icon('x')));
  }

  function draw(res, ms) {
    const results = res.results || [];
    const body = h('div', { class: 'flex min-h-0 flex-1 flex-col overflow-auto' });
    results.forEach((q) => {
      const v = createResultView(q, { quote, dialect: driver, ariaLabel: t('routines.exec.results'), setHeight: 'h-56' });
      resultViews.push(v);
      body.appendChild(q.is_result_set && !q.more_results?.length ? h('div', { class: 'flex h-56 shrink-0 flex-col' }, v.el) : v.el);
    });
    if (!results.length && !res.out?.length) body.appendChild(h('p', { class: 'p-4 text-[13px] text-muted' }, t('routines.exec.done')));
    setChildren(box, header(res, ms), res.out?.length ? outValues(res.out) : null, body);
    const sets = results.reduce((n, q) => n + (q.is_result_set ? 1 + (q.more_results?.length || 0) : 0), 0);
    announce(t('routines.exec.announce', { sets: plural('routines.exec.sets', sets), out: res.out?.length || 0 }));
  }

  return { box, open };
}
