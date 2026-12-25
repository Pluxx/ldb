/**
 * Schema diff (#/c/{conn}/db/{db}[@schema]/diff): compare a SOURCE database (desired state) with a
 * TARGET (defaults to the route's connection/database) — on the same or another connection of
 * the same driver — review the changes (tree with include/exclude checkboxes, DDL line diff),
 * generate the migration script (diff.plan), copy / download / open it in the SQL editor and
 * apply it to the target (diff.apply, typed confirmation, atomic or auto-commit).
 *
 * Query params (kept in the URL with replaceState): sc/sdb/ss = source conn/db/schema,
 * tc/tdb/ts = target. sc=@path means "the route's connection" — used by "Open another
 * connection…", which goes through the share-link reconnect flow (login ?next=… swaps the
 * route connection for the new one).
 */
import { h, setChildren } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { announce } from '../ui/toast.js';
import { skeleton, callout, spinner } from '../ui/feedback.js';
import { t, fmtNumber } from '../i18n/index.js';
import { api } from '../api.js';
import { connections } from '../session.js';
import { createSetup, loadOptions } from './_diff-setup.js';
import { createResultView } from './_diff-result.js';
import { createScriptPanel } from './_diff-script.js';

/** Source and target from the query params (unknown connections fall back). */
function sidesFromParams(ctx) {
  const p = ctx.params || {};
  const known = (id) => connections().some((c) => String(c.id) === String(id));
  const resolveConn = (v) => (v === '@path' ? ctx.conn : v);
  const target = { conn: known(resolveConn(p.tc)) ? resolveConn(p.tc) : ctx.conn, db: p.tdb || ctx.db, schema: p.ts || (p.tdb ? '' : ctx.schema || '') };
  const source = { conn: known(resolveConn(p.sc)) ? resolveConn(p.sc) : target.conn, db: p.sdb || '', schema: p.ss || '' };
  return { source, target };
}

let leave = null; // stops what still loads in the background

export default {
  title: (ctx) => t('diff.titleFor', { db: ctx.db }),

  async render(el, ctx) {
    const sides = sidesFromParams(ctx);
    const options = loadOptions();
    /** @type {import('./_diff-result.js').DiffRun|null} */
    let run = null;
    let compareSeq = 0;
    let comparing = false;

    const resultBox = h('div', { class: 'space-y-4', 'aria-live': 'polite', 'aria-busy': 'false' });
    const setup = createSetup({ ctx, sides, options, isComparing: () => comparing, onCompare: compare, onReset: reset });
    const script = createScriptPanel(compare);
    const results = createResultView(resultBox, (btn) => script.generate(run, btn), script.hide);

    el.replaceChildren(h('div', { class: 'min-h-0 flex-1 overflow-auto' },
      h('div', { class: 'mx-auto w-full max-w-[1400px] space-y-4 p-4 sm:p-6' },
        h('div', { class: 'flex flex-wrap items-end justify-between gap-3' },
          h('div', { class: 'min-w-0' },
            h('h1', { class: 'page-title min-w-0 flex items-center gap-2.5' }, icon('git-compare', 'size-5 text-muted'), t('diff.title')),
            h('p', { class: 'mt-0.5 max-w-3xl text-[13px] text-muted' }, t('diff.intro')))),
        setup.box, resultBox, script.box)));

    function reset() {
      if (!run && !comparing) return;
      run = null;
      comparing = false;
      compareSeq++; // a running comparison is of the choice before
      resultBox.setAttribute('aria-busy', 'false');
      resultBox.replaceChildren();
      script.hide();
    }

    async function compare() {
      if (setup.compareBtn.disabled) return;
      const seq = ++compareSeq;
      script.hide();
      comparing = true;
      setup.refresh();
      resultBox.setAttribute('aria-busy', 'true');
      setChildren(resultBox, h('div', { class: 'card p-4' }, h('div', { class: 'mb-3' }, spinner({ label: t('diff.comparing') })), skeleton({ rows: 6 })));
      const sideParams = (s) => ({ conn: s.conn, db: s.db, schema: s.schema || undefined });
      const request = { source: sideParams(sides.source), target: sideParams(sides.target), options };
      try {
        const result = await api('diff.compare', request);
        if (seq !== compareSeq) return;
        run = { request, result, selected: new Set(result.changes.filter((c) => !c.destructive).map((c) => c.id)) };
        results.show(run);
        announce(result.changes.length ? t('diff.foundChanges', { n: fmtNumber(result.changes.length) }) : t(result.warnings?.length ? 'diff.noComparedDifferences' : 'diff.noDifferences'));
      } catch (e) {
        if (seq !== compareSeq) return;
        run = null;
        setChildren(resultBox, callout('danger', e.message));
      } finally {
        if (seq === compareSeq) { comparing = false; setup.refresh(); resultBox.setAttribute('aria-busy', 'false'); }
      }
    }

    leave = () => { compareSeq++; setup.close(); script.hide(); };
    const loaded = setup.draw();
    if (ctx.params?.auto === '1') loaded.then(compare);
  },

  destroy() { leave?.(); leave = null; },
};
