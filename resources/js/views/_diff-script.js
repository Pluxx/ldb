/**
 * Schema diff: the migration script of the selected changes (diff.plan) with copy / download / open
 * in the SQL editor, and applying it to the target (diff.apply).
 * @module views/_diff-script
 */
import { h, uid, setChildren, downloadText } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { openModal } from '../ui/modal.js';
import { copyWithToast, toast, toastError, announce } from '../ui/toast.js';
import { callout } from '../ui/feedback.js';
import { t, fmtNumber } from '../i18n/index.js';
import { api } from '../api.js';
import { href, navigate } from '../router.js';
import { appStore } from '../store.js';
import { isReadOnly } from '../session.js';
import { invalidate } from '../data.js';
import { highlightSql } from '../sql/highlight.js';
import { buildScript, scriptFilename } from '../diff/plan.js';
import { sideName } from './_diff-result.js';

const WARN_KIND = { drop_table: 'danger', drop_column: 'danger', narrowing: 'danger', not_null_nulls: 'danger', not_null: 'warning', fk_dropped: 'warning', fk_missing_table: 'warning', generated_unsupported: 'warning', partitioning_unsupported: 'warning', not_compared: 'warning', routine_recreated: 'warning', definition_missing: 'warning' };

function scriptText(plan, r) {
  return buildScript(plan, {
    driver: r.driver,
    header: [
      t('diff.script.header'),
      t('diff.script.source', { db: sideName(r.source) }),
      t('diff.script.target', { db: sideName(r.target) }),
      t('diff.script.generated', { date: new Date().toISOString() }),
    ],
    phaseLabel: (ph) => t(`diff.phase.${ph}`),
    use: r.driver === 'mysql' ? r.target.db : null,
  });
}

/** Outcome of every executed statement. */
function statementResults(res) {
  return h('ol', { class: 'divide-y divide-border rounded-lg border border-border text-[12.5px]', 'aria-label': t('diff.apply.results') },
    res.results.map((x, i) => h('li', { class: 'flex items-start gap-2 px-3 py-1.5' },
      x.error ? icon('circle-x', 'mt-0.5 text-danger') : icon('circle-check', 'mt-0.5 text-success'),
      h('span', { class: 'sr-only' }, x.error ? t('diff.apply.statementFailed') : t('diff.apply.statementOk')),
      h('div', { class: 'min-w-0 flex-1' },
        h('div', { class: 'truncate font-mono', dir: 'ltr', title: x.sql }, `${i + 1}. ${String(x.sql).split('\n')[0]}`),
        x.error ? h('div', { class: 'mt-0.5 break-words text-danger', dir: 'auto' }, x.error) : null),
      h('span', { class: 'shrink-0 text-xs tabular-nums text-muted' }, `${fmtNumber(x.time_ms)} ms`))));
}

/** @typedef {import('./_diff-result.js').DiffRun} DiffRun */

/**
 * @param {() => void} compareAgain
 * @returns {{box: HTMLElement, generate: (run: DiffRun, btn: HTMLButtonElement) => Promise<void>, hide: () => void}}
 */
export function createScriptPanel(compareAgain) {
  const box = h('section', { class: 'card space-y-3 p-4', hidden: true, tabindex: '-1', 'aria-labelledby': 'diff-script-h' });
  const compareAgainBtn = (extra) => h('button', { type: 'button', class: `btn ${extra}btn-sm`, onClick: () => compareAgain() }, icon('refresh'), t('diff.compareAgain'));
  /** @type {DiffRun} */
  let run;
  let plan = null;
  let seq = 0;

  async function generate(forRun, btn) {
    if (!forRun.selected.size) { toast.info(t('diff.nothingSelected')); return; }
    btn.disabled = true;
    const token = ++seq;
    try {
      const res = await api('diff.plan', { ...forRun.request, selected: [...forRun.selected] });
      if (token !== seq) return; // hidden meanwhile: the comparison is gone
      plan = res;
      run = forRun;
      draw();
      box.hidden = false;
      box.scrollIntoView({ block: 'start', behavior: 'smooth' });
      box.focus({ preventScroll: true });
    } catch (e) {
      toastError(e);
    } finally {
      if (btn.isConnected) btn.disabled = false;
    }
  }

  /** @param {HTMLElement} [status]  outcome of an apply; the plan can't be applied again then */
  function draw(status) {
    const { result: r, request: { target } } = run;
    const ro = isReadOnly(target.conn);
    const text = () => scriptText(plan, r); // carries the current time
    const n = plan.statements.filter((s) => !s.tx_control).length;
    const pre = h('pre', { class: 'max-h-[60vh] overflow-auto rounded-lg border border-border bg-surface-2 p-3 font-mono text-xs leading-relaxed', dir: 'ltr', tabindex: '0', 'aria-label': t('diff.script.title') });
    pre.appendChild(highlightSql(text()));
    const warnings = (plan.warnings || []).map((w) => callout(WARN_KIND[w.code] || 'info', t(`diff.warn.${w.code}`, w.params || {})));
    const applyBtn = ro ? null : h('button', { type: 'button', class: 'btn btn-danger btn-sm', disabled: !n || status, onClick: () => applyDialog() }, icon('play'), t('diff.apply.button'));
    setChildren(box,
      h('div', { class: 'flex flex-wrap items-center gap-2' },
        h('div', { class: 'me-auto min-w-0' },
          h('h2', { id: 'diff-script-h', class: 'text-[15px] font-semibold' }, t('diff.script.title')),
          h('p', { class: 'text-xs text-muted' }, t('diff.script.count', { n: fmtNumber(n), db: r.target.db }))),
        h('button', { type: 'button', class: 'btn btn-sm', onClick: () => copyWithToast(text()) }, icon('copy'), t('common.copy')),
        h('button', { type: 'button', class: 'btn btn-sm', onClick: () => downloadText(scriptFilename(r.source.db, r.target.db), text(), 'application/sql;charset=utf-8') }, icon('download'), t('diff.script.download')),
        h('button', {
          type: 'button', class: 'btn btn-sm',
          onClick: () => {
            appStore.set({ pendingSql: { sql: text(), db: target.db, schema: target.schema } });
            navigate(href.sql(target.conn, { db: target.db, schema: target.schema }));
          },
        }, icon('terminal'), t('diff.script.openEditor')),
        applyBtn),
      ro ? callout('info', t('diff.targetReadOnly')) : null,
      ...warnings,
      r.driver === 'mysql' ? callout('info', t('diff.apply.mysqlNote')) : null,
      n ? pre : callout('info', t('diff.script.empty')),
      status || null);
  }

  function applyDialog() {
    const { result: { driver, changes, target: { db: targetName } }, request, selected } = run;
    let tx = driver === 'mysql' ? 'none' : 'atomic';
    const inputId = uid('dac');
    const radio = (value, label, help) => {
      const id = uid('dtx');
      return h('div', { class: 'flex items-start gap-2' },
        h('input', { id, type: 'radio', name: 'diff-tx', class: 'checkbox mt-0.5', value, checked: tx === value, onChange: () => { tx = value; } }),
        h('label', { for: id, class: 'text-[13px]' }, label, h('span', { class: 'block text-xs text-muted' }, help)));
    };
    const applyBtn = h('button', { type: 'button', class: 'btn btn-danger', disabled: true }, icon('play'), t('diff.apply.confirm'));
    const input = h('input', {
      id: inputId, class: 'input font-mono', autocomplete: 'off', spellcheck: 'false', dir: 'auto',
      onInput: () => { applyBtn.disabled = input.value !== targetName; },
      onKeydown: (e) => { if (e.key === 'Enter' && !applyBtn.disabled) { e.preventDefault(); applyBtn.click(); } },
    });
    const destructive = changes.filter((c) => c.destructive && selected.has(c.id)).length;
    const m = openModal({
      title: t('diff.apply.title', { db: targetName }),
      description: t('diff.apply.description'),
      size: 'md',
      body: [
        destructive ? callout('danger', t('diff.apply.destructive', { n: fmtNumber(destructive) })) : null,
        h('fieldset', { class: 'mt-3 space-y-2' }, h('legend', { class: 'label' }, t('diff.apply.tx')),
          radio('atomic', t('diff.apply.atomic'), driver === 'mysql' ? t('diff.apply.atomicMysql') : t('diff.apply.atomicHelp')),
          radio('none', t('diff.apply.none'), t('diff.apply.noneHelp'))),
        h('div', { class: 'mt-4' }, h('label', { class: 'label', for: inputId }, t('modal.typeToConfirm', { text: targetName })), input),
      ].filter(Boolean),
      actions: [h('button', { type: 'button', class: 'btn', onClick: () => m.close() }, t('common.cancel')), applyBtn],
      initialFocus: input,
    });
    applyBtn.addEventListener('click', async () => {
      applyBtn.disabled = true;
      applyBtn.replaceChildren(icon('loader', 'spin'), t('diff.apply.running'));
      try {
        const res = await api('diff.apply', { ...request, conn: request.target.conn, selected: [...selected], hash: plan.hash, tx });
        m.close();
        invalidate(request.target.conn, request.target.db);
        showApplyResult(res);
      } catch (e) {
        m.close();
        if (e.code === 'stale') {
          draw(callout('warning', h('div', { class: 'space-y-2' }, h('p', {}, t('diff.apply.stale')),
            compareAgainBtn(''))));
        } else {
          toastError(e);
        }
      }
    });
  }

  function showApplyResult(res) {
    const failed = res.failed;
    const okCount = res.results.filter((x) => !x.error).length;
    const head = failed
      ? callout('danger', res.rolled_back ? t('diff.apply.failedRolledBack') : t('diff.apply.failedPartial', { n: fmtNumber(okCount) }))
      : callout('success', t('diff.apply.done', { n: fmtNumber(okCount) }));
    const extra = (res.warnings || []).map((w) => callout('warning', w));
    draw(h('div', { class: 'space-y-2', role: 'status' }, head, ...extra, statementResults(res),
      compareAgainBtn('btn-primary ')));
    announce(failed ? t('diff.apply.failedShort') : t('diff.apply.done', { n: fmtNumber(okCount) }));
    if (!failed) toast.success(t('diff.apply.done', { n: fmtNumber(okCount) }));
  }

  return { box, generate, hide() { seq++; box.hidden = true; } };
}
