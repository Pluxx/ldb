/**
 * Database insights (#/c/{conn}/db/{db}[@{schema}]/insights), loaded on demand:
 * - Size breakdown: stacked data / index / free bars per table (db.objects, already cached for the
 *   database page; free space where the engine reports it), top 20 + "others", shares, totals.
 * - Growth: one snapshot per day in this browser's localStorage (_insights-record.js), sparkline and
 *   change over 7 / 30 days per table.
 * - Index health (db.indexHealth): duplicate, redundant and unused indexes, tables without primary
 *   key, foreign keys without index. Suggested DROP statements are only copied, never executed.
 */
import { h, setChildren } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { skeleton, errorState, refreshButton } from '../ui/feedback.js';
import { t } from '../i18n/index.js';
import { api } from '../api.js';
import { getObjects } from '../data.js';
import { recordSizes } from './_insights-record.js';
import { sizeCard } from './_insights-size-card.js';
import { healthCard } from './_insights-health.js';

export default {
  title: (ctx) => `${t('insights.title')} · ${ctx.db}`,

  async render(el, ctx) {
    const { conn, db, schema } = ctx;
    const sizeBox = h('div', {}, skeleton({ rows: 6 }));
    const healthBox = h('div', {}, skeleton({ rows: 6 }));
    const scroller = h('div', { class: 'min-h-0 flex-1 overflow-auto' },
      h('div', { class: 'w-full space-y-4 p-4 sm:p-6' },
        h('div', { class: 'flex flex-wrap items-end justify-between gap-3' },
          h('div', { class: 'min-w-0' },
            h('h1', { class: 'flex items-center gap-2 text-xl font-semibold tracking-tight' }, icon('chart-line', 'size-5 text-muted'),
              h('span', {}, t('insights.title')), h('span', { class: 'truncate font-normal text-muted', dir: 'auto' }, schema ? `${db}.${schema}` : db)),
            h('p', { class: 'mt-0.5 text-[13px] text-muted' }, t('insights.subtitle'))),
          refreshButton(() => load(true))),
        sizeBox,
        healthBox));
    el.replaceChildren(scroller);

    async function loadSizes(force) {
      try {
        const objects = await getObjects(conn, db, schema, force);
        const history = recordSizes(conn, db, schema, objects.tables || []);
        setChildren(sizeBox, sizeCard(ctx, objects.tables || [], history));
      } catch (e) {
        setChildren(sizeBox, h('section', { class: 'card' }, errorState(e, { onRetry: () => loadSizes(true) })));
      }
    }

    async function loadHealth() {
      try {
        setChildren(healthBox, healthCard(ctx, await api('db.indexHealth', { conn, db, schema })));
      } catch (e) {
        setChildren(healthBox, h('section', { class: 'card' }, errorState(e, { onRetry: () => loadHealth() })));
      }
    }

    function load(force) {
      if (force) {
        setChildren(sizeBox, skeleton({ rows: 6 }));
        setChildren(healthBox, skeleton({ rows: 6 }));
      }
      return Promise.all([loadSizes(force), loadHealth()]);
    }

    await load(false);
  },
};
