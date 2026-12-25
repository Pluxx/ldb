/**
 * SQL editor view: multi-tab editors persisted in localStorage, run (selection / statement
 * under cursor / all), explain, format, results in tabs per statement (time, affected rows,
 * editable grids when the server returns `editable`), query history with search, saved
 * queries (browser-local, Ctrl/Cmd+Shift+S, export/import JSON; migrated from the old
 * "snippets"), shareable links (?q=<base64url SQL>, never auto-run), resizable editor/results split.
 *
 * Also used embedded as the table "SQL" tab (ctx.embedded): single editor prefilled with a
 * SELECT for that table, no editor tabs.
 * Route params: ?db=&schema= (context), ?new=1 (open a fresh tab), ?q= (shared SQL → opens a NEW
 * tab, not run; the param is removed from the URL afterwards). appStore.pendingSql
 * ({sql, db, schema}) hands over SQL from other views ("open in SQL editor").
 */
import { h, dragPointer, copyText, setChildren, on, isMac, modKey } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { createSqlEditor } from '../ui/sqleditor.js';
import { createTabs } from '../ui/tabs.js';
import { createSegmented } from '../ui/segmented.js';
import { promptDialog } from '../ui/modal.js';
import { bindMenu } from '../ui/menu.js';
import { toast, toastError } from '../ui/toast.js';
import { t, fmtNumber } from '../i18n/index.js';
import { api } from '../api.js';
import { appStore, bus, storage } from '../store.js';
import { connections } from '../session.js';
import { encodeSqlParam, serverHint, absoluteUrl, MAX_LINK_SQL_BYTES } from '../share.js';
import { makeEntry } from '../sql/history.js';
import { migrateSharedTabs, tabsKey } from '../sql/tabs.js';
import { href, navigate } from '../router.js';
import { getDatabases, getCompletions, getOverview, invalidate } from '../data.js';
import { splitStatements } from '../sql/split.js';
import { dialectOf, firstRowsSql } from '../ui/sqlliteral.js';
import { keepOnOneRow } from '../ui/toolbar.js';
import { analyzeRisk, confirmRisks, risksForTx } from '../ui/sqlguard.js';
import { createTabStore, openRequested } from './_sql-tabs.js';
import { createResultsPane, announceResult } from './_sql-results.js';
import { createRunControl } from './_sql-run.js';
import { createSavedQueries } from './_sql-saved.js';
import { createSidePanel } from './_sql-panel.js';
import { askParams } from './_sql-params.js';
import { clearTitleNote } from '../ui/titlenote.js';

const MUTATING = /^\s*(create|drop|alter|rename|truncate)\b/i;
const TX_MODES = ['none', 'atomic', 'dryrun'];
const TX_ICONS = { none: 'zap', atomic: 'layers', dryrun: 'eye' };

const guardEnabled = () => storage.get('sql.guard', true) !== false;

/**
 * Transaction mode (persisted). Each run is one request on its own connection, so a
 * transaction never stays open between runs (explained in the tooltip).
 */
function createTxPicker() {
  let mode = storage.get('sql.tx', 'none');
  if (!TX_MODES.includes(mode)) mode = 'none';
  const el = createSegmented({
    label: t('sql.tx.label'),
    items: TX_MODES.map((m) => ({
      id: m, icon: TX_ICONS[m], name: t(`sql.tx.${m}`),
      title: `${t(`sql.tx.${m}`)}: ${t(`sql.tx.hint.${m}`)}\n\n${t('sql.tx.note')}`,
      // only the chosen one has its word where there is little room
      label: h('span', { class: 'hidden group-aria-checked:sm:inline 2xl:inline' }, t(`sql.tx.short.${m}`)),
    })),
    value: mode,
    onPick: (m) => { mode = m; storage.set('sql.tx', m); },
  });
  return { el, mode: () => mode };
}

/** Database of the active tab; the list is filled when it arrives. */
function createDatabaseSelect({ conn, disabled, current, onChange }) {
  const el = h('select', { class: 'select input-sm w-auto max-w-[8.5rem] sm:max-w-[11rem]', 'aria-label': t('sql.database'), disabled, onChange: () => onChange(el.value || null) },
    h('option', { value: '' }, t('sql.noDatabase')));
  getDatabases(conn).then((dbs) => {
    const cur = current();
    while (el.options.length > 1) el.remove(1); // a database selected before the list arrived
    dbs.forEach((d) => el.appendChild(h('option', { value: d.name, selected: d.name === cur }, d.name)));
    if (cur && !dbs.some((d) => d.name === cur)) el.appendChild(h('option', { value: cur, selected: true }, cur));
  }).catch(() => {});
  return el;
}

/** Shares of the editor that a click on the separator steps through (the alternative to dragging it). */
const SPLIT_STOPS = [0.25, 0.42, 0.6, 0.8];

/** Editor above, results below, with a draggable separator (position persisted). */
function createSplit(editorPane, resultsPane, onResized) {
  let ratio = Number(storage.get('sql.split', 0.42)) || 0.42;
  const applyRatio = () => { editorPane.style.flex = `0 0 ${Math.round(ratio * 100)}%`; };
  applyRatio();
  const store = () => { storage.set('sql.split', ratio); splitter.setAttribute('aria-valuenow', String(Math.round(ratio * 100))); };
  const splitter = h('div', {
    role: 'separator', 'aria-orientation': 'horizontal', tabindex: '0', 'aria-label': t('sql.resizeSplit'), title: t('a11y.resizeCycle'),
    'aria-valuenow': String(Math.round(ratio * 100)), 'aria-valuemin': '15', 'aria-valuemax': '85',
    class: 'relative h-2 shrink-0 cursor-row-resize touch-none border-y border-border bg-surface-2 hover:bg-surface-3 focus-visible:bg-accent-soft',
    onPointerdown: (e) => {
      const total = split.getBoundingClientRect().height;
      const start = ratio;
      dragPointer(e, (dx, dy) => { ratio = Math.max(0.15, Math.min(0.85, start + dy / total)); applyRatio(); }, (dragged) => {
        if (!dragged) { ratio = SPLIT_STOPS.find((r) => r > ratio + 0.01) ?? SPLIT_STOPS[0]; applyRatio(); }
        store();
        onResized();
      });
    },
    onKeydown: (e) => {
      if (e.key !== 'ArrowUp' && e.key !== 'ArrowDown') return;
      e.preventDefault();
      ratio = Math.max(0.15, Math.min(0.85, ratio + (e.key === 'ArrowDown' ? 0.05 : -0.05)));
      applyRatio();
      store();
    },
  }, h('span', { class: 'absolute start-1/2 top-1/2 h-0.5 w-8 -translate-x-1/2 -translate-y-1/2 rounded-full bg-border-strong rtl:translate-x-1/2' }));
  const split = h('div', { class: 'flex min-h-0 min-w-0 flex-1 flex-col' }, editorPane, splitter, resultsPane);
  return split;
}

/** Copy a shareable link carrying this SQL (base64url in ?q=, never auto-run on open). */
async function copySqlLink(conn, { sql, db, schema }) {
  const enc = encodeSqlParam(sql);
  if (!enc.ok) { toast.warning(enc.reason === 'empty' ? t('share.sqlEmpty') : t('share.sqlTooLarge', { kb: MAX_LINK_SQL_BYTES / 1024 })); return; }
  const hint = serverHint(connections().find((c) => String(c.id) === String(conn)));
  const url = absoluteUrl(href.sql(conn, { db: db || undefined, schema: schema || undefined, q: enc.value, srv: hint || undefined }));
  if (await copyText(url)) toast.success(t('share.linkCopied')); else toast.error(t('share.copyFailed'));
}

let cleanup = [];
let visit = 0;

export default {
  title: (ctx) => (ctx.embedded ? `${ctx.table} · ${t('table.tab.sql')}` : t('nav.sql')),

  async render(el, ctx) {
    cleanup = [clearTitleNote];
    const { conn } = ctx;
    const embedded = !!ctx.embedded;
    const thisVisit = ++visit;
    const overview = await getOverview(conn).catch(() => null);
    if (thisVisit !== visit) return; // left meanwhile
    const driver = overview?.info?.driver;
    const quote = driver && driver !== 'mysql' ? '"' : '`';
    // Stop needs DriverInterface::cancelBackend (not SQLite: in-process engine).
    const canCancel = !!overview?.capabilities?.cancel;
    const mod = isMac() ? '⌘' : 'Ctrl';

    if (!embedded) migrateSharedTabs(storage, connections().map(tabsKey));
    const tabs = createTabStore({
      key: embedded ? `sql.table.${conn}.${ctx.db}.${ctx.schema ? `${ctx.schema}.` : ''}${ctx.table}` : tabsKey(connections().find((c) => String(c.id) === String(conn))),
      onlyTabId: embedded ? 'q' : undefined,
      initialSql: embedded ? firstRowsSql(ctx.table, dialectOf(driver)) : '',
      db: ctx.db,
      schema: ctx.schema,
    });
    if (!embedded) openRequested(tabs, ctx);
    let shownTabId = tabs.activeId(); // tab whose text the editor currently holds
    let completionSeq = 0;
    let guarding = false; // a dialog before the run (variables, risks) is open
    const paramValues = new Map(); // last values of the variables, for this visit only

    // ----- editor
    const editor = createSqlEditor({
      value: tabs.active().sql,
      quote,
      dialect: driver,
      ariaLabel: t('editor.label'),
      placeholder: t('sql.placeholder'),
      className: 'min-h-0 flex-1',
      onChange: (v) => { const tb = tabs.active(); if (tb) { tb.sql = v; saveDebounced(); } },
      onRun: (sql) => run(sql),
      onFormat: async (sql) => (await api('sql.format', { sql, driver })).sql,
    });
    let saveTimer = null;
    const saveDebounced = () => { clearTimeout(saveTimer); saveTimer = setTimeout(tabs.save, 400); };
    cleanup.push(() => { clearTimeout(saveTimer); tabs.save(); editor.destroy(); });
    cleanup.push(on(window, 'pagehide', tabs.save)); // reloaded right after typing
    cleanup.push(tabs.follow(showExternalChange));

    // ----- results, running, side panel
    const results = createResultsPane({ conn, readOnly: ctx.readOnly, quote, dialect: driver, canCancel, activeTab: tabs.active, onStop: () => runControl.stop() });
    cleanup.push(() => results.dispose());
    const runControl = createRunControl({ conn, canCancel, results, onRun: runSelectionOrAll, hasSelection });
    cleanup.push(on(document, 'selectionchange', runControl.showScope));
    // Esc in the editor stops the running query (autocomplete handles Esc first when open).
    editor.textarea.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && runControl.isRunning() && !e.defaultPrevented) { e.preventDefault(); runControl.stop(); }
    });
    const saved = createSavedQueries({ conn, tabs, getText: () => editor.getValue(), onListChange: () => panel.refresh('saved'), onTabsChange: refreshTabs });
    const panel = createSidePanel({ saved, onOpenSql: openSql, onOpenSaved: openSaved, onCopyLink: (e) => copySqlLink(conn, { sql: e.sql, db: e.db }) });
    cleanup.push(() => panel.closeDialog());
    cleanup.push(on(window, 'resize', () => panel.onResize()));
    cleanup.push(on(window, 'keydown', (e) => {
      if (!modKey(e) || !e.shiftKey || e.altKey || e.key.toLowerCase() !== 's' || !el.isConnected) return;
      e.preventDefault();
      if (document.querySelector('dialog[open]')) return;
      saved.saveActiveTab();
    }, true));

    // ----- toolbar
    const dbSel = createDatabaseSelect({
      conn,
      disabled: embedded,
      current: () => tabs.active()?.db,
      onChange: (db) => { const tb = tabs.active(); tb.db = db; tb.schema = null; tabs.save(); loadCompletions(); },
    });
    const txPicker = createTxPicker();
    const limitSel = h('select', { class: 'select input-sm w-auto max-sm:hidden', 'aria-label': t('sql.limit') },
      [100, 1000, 5000, 10000].map((n) => h('option', { value: String(n), selected: n === Number(storage.get('sql.limit', 1000)) }, t('sql.limitN', { n: fmtNumber(n) }))));
    limitSel.addEventListener('change', () => storage.set('sql.limit', Number(limitSel.value)));

    // ----- layout
    const editorTabs = embedded ? null : createEditorTabs();
    editorTabs?.panel(editor.el);
    const editorPane = h('div', { class: 'flex min-h-[120px] flex-col' }, editorTabs?.el, editor.el);
    setChildren(el, embedded ? null : h('h1', { class: 'sr-only' }, t('editor.label')), createToolbar(),
      h('div', { class: 'flex min-h-0 flex-1' }, createSplit(editorPane, results.el, () => editor.refresh()), panel.aside));

    results.render();
    loadCompletions();
    // created / dropped / altered tables: offer the new names and columns
    cleanup.push(bus.on('data:changed', (p) => {
      if (String(p?.conn) === String(conn) && (p.db === undefined || p.db === tabs.active()?.db)) loadCompletions();
    }));
    requestAnimationFrame(() => { editor.refresh(); editor.focus(); });

    function createToolbar() {
      const explainBtn = h('button', { type: 'button', class: 'btn btn-sm', title: t('sql.explain'), 'aria-label': t('sql.explain'), onClick: () => explain() }, icon('workflow'), h('span', { class: 'tb-label tb-label-low hidden md:inline' }, t('sql.explain')));
      const formatBtn = h('button', { type: 'button', class: 'btn btn-sm', title: `${t('sql.format')} (${mod}+Shift+F)`, 'aria-label': t('sql.format'), onClick: () => editor.format().catch((e) => toastError(e)) }, icon('wand'), h('span', { class: 'tb-label tb-label-low hidden md:inline' }, t('sql.format')));
      const saveBtn = h('button', { type: 'button', class: 'btn btn-sm btn-icon max-sm:hidden', title: `${t('savedQueries.saveHint')} (${mod}+Shift+S)`, 'aria-label': t('savedQueries.saveHint'), 'aria-keyshortcuts': isMac() ? 'Meta+Shift+S' : 'Control+Shift+S', onClick: () => saved.saveActiveTab() }, icon('bookmark-plus'));
      const shareBtn = h('button', { type: 'button', class: 'btn btn-sm btn-icon max-2xl:hidden', title: t('share.queryLink'), 'aria-label': t('share.queryLink'), onClick: () => copyCurrentLink() }, icon('link'));
      const settingsBtn = h('button', { type: 'button', class: 'btn btn-sm btn-icon', title: t('sqlGuard.settingsLabel'), 'aria-label': t('sqlGuard.settingsLabel') }, icon('settings'));
      bindMenu(settingsBtn, () => [
        { label: t('savedQueries.save'), icon: 'bookmark-plus', hint: `${mod}+Shift+S`, onSelect: () => saved.saveActiveTab() },
        { label: t('share.queryLink'), icon: 'link', onSelect: () => copyCurrentLink() },
        { separator: true },
        { label: t('sqlGuard.setting'), checked: guardEnabled(), onSelect: () => storage.set('sql.guard', !guardEnabled()) },
      ], { align: 'end' });
      const bar = h('div', { class: 'flex flex-wrap items-center gap-1.5 border-b border-border bg-surface px-3 py-2', role: 'toolbar', 'aria-label': t('sql.toolbar') },
        embedded ? null : dbSel, runControl.button, txPicker.el, explainBtn, formatBtn, saveBtn, shareBtn, limitSel, h('div', { class: 'flex-1' }), panel.buttons, settingsBtn);
      cleanup.push(keepOnOneRow(bar).dispose);
      return bar;
    }

    // ----- completions
    async function loadCompletions() {
      const tb = tabs.active();
      const seq = ++completionSeq;
      if (!tb?.db) { editor.setCompletions({ tables: {}, keywords: undefined, functions: [] }); return; }
      const scopes = [tb.db, tb.schema || { pgsql: 'public', sqlsrv: 'dbo' }[driver]].filter(Boolean);
      try {
        const c = await getCompletions(conn, tb.db, tb.schema || undefined);
        if (seq === completionSeq) editor.setCompletions({ ...c, scopes }); // else: another tab / database is active by now
      } catch {
        if (seq === completionSeq) editor.setCompletions(null); // not the tables of the previous database
      }
    }

    // ----- editor tabs
    function createEditorTabs() {
      return createTabs({
        ariaLabel: t('sql.tabs'),
        className: 'bg-surface px-2',
        items: tabItems(),
        active: tabs.activeId(),
        onSelect: (id) => switchTab(id),
        onAdd: () => openInNewTab(''),
        onClose: (id) => closeTab(id),
        onDblClick: async (id) => {
          const tb = tabs.find(id);
          const name = await promptDialog({ title: t('sql.renameTab'), label: t('sql.tabName'), value: tb.title });
          if (name?.trim()) { tb.title = name.trim(); tabs.save(); refreshTabs(); }
        },
      });
    }
    function tabItems() {
      const all = tabs.all();
      return all.map((x) => ({ id: x.id, label: x.title, closable: all.length > 1, dir: 'auto', title: x.db ? `${x.title} · ${x.db}` : x.title }));
    }
    function refreshTabs() { editorTabs?.setItems(tabItems(), tabs.activeId()); }

    /** Select a database in the toolbar, also one the list does not have (yet). */
    function selectDatabase(db) {
      if (db && ![...dbSel.options].some((o) => o.value === db)) dbSel.appendChild(h('option', { value: db }, db));
      dbSel.value = db || '';
    }

    function switchTab(id, force) {
      if (!force && id === tabs.activeId() && editor.getValue() === tabs.active().sql) return;
      const left = tabs.find(shownTabId); // not tabs.active(): tabs.add() already switched it
      if (left) left.sql = editor.getValue();
      shownTabId = id;
      tabs.activate(id);
      editor.setValue(tabs.active().sql);
      selectDatabase(tabs.active().db);
      refreshTabs();
      results.render();
      loadCompletions();
      editor.focus();
    }
    function openInNewTab(sql, db) {
      const tb = tabs.add(sql, db);
      refreshTabs();
      switchTab(tb.id, true);
      return tb;
    }
    function closeTab(id) {
      const { title, sql } = tabs.find(id);
      const restore = tabs.remove(id);
      if (!restore) return;
      const result = results.get(id);
      results.forget(id);
      switchTab(tabs.activeId(), true);
      if (!sql.trim()) return;
      const { close } = toast.info(t('sql.tabClosed', { name: title }), {
        action: {
          label: t('structure.undo'),
          onClick: () => {
            restore();
            if (result && !result.running) results.set(id, result);
            switchTab(id, true);
          },
        },
      });
      cleanup.push(close);
    }

    /** Another window opened, changed or closed tabs. */
    function showExternalChange() {
      const { id, sql, db } = tabs.active();
      if (id !== shownTabId) { switchTab(id, true); return; }
      if (editor.getValue() !== sql) editor.setValue(sql);
      if (dbSel.value !== (db || '')) { selectDatabase(db); loadCompletions(); }
      refreshTabs();
    }

    /** Put a statement into the active tab when it is empty, else into a new one. @returns {object} the tab */
    function openStatement(sql, db) {
      const cur = tabs.active();
      if (editor.getValue().trim()) return openInNewTab(sql, db ?? cur.db);
      editor.replaceAll(sql);
      if (db && db !== cur.db) {
        cur.db = db;
        cur.schema = null;
        selectDatabase(db);
        tabs.save();
        refreshTabs();
        loadCompletions();
      }
      return cur;
    }

    /** The table's SQL tab has one editor for one table: other statements open in the SQL editor. */
    function openInSqlEditor({ sql, db = ctx.db, saved: entry }) {
      appStore.set({ pendingSql: { sql, db, schema: db === ctx.db ? ctx.schema : null, saved: entry } });
      navigate(href.sql(conn));
    }

    /** Open a history entry. */
    function openSql(sql, db) {
      if (embedded) { openInSqlEditor({ sql, db }); return; }
      openStatement(sql, db);
      panel.closeDialog();
      editor.focus();
    }

    /** Open a saved query; the tab stays linked to it. */
    function openSaved(e) {
      if (embedded) { openInSqlEditor({ sql: e.sql, db: e.db, saved: e }); return; }
      const tb = openStatement(e.sql, e.db);
      tb.title = e.name;
      tb.savedId = e.id;
      tabs.save();
      refreshTabs();
      panel.closeDialog();
      editor.focus();
    }

    function copyCurrentLink() {
      const tb = tabs.active();
      return copySqlLink(conn, { sql: editor.getValue(), db: tb?.db, schema: tb?.schema });
    }

    // ----- running
    function hasSelection() {
      const { selectionStart, selectionEnd } = editor.textarea;
      return selectionStart !== selectionEnd;
    }
    function runSelectionOrAll() {
      const ta = editor.textarea;
      const sql = hasSelection() ? ta.value.slice(ta.selectionStart, ta.selectionEnd) : ta.value;
      run(sql);
    }

    /** Replace the variables by values the user enters. @returns {Promise<string|null>} null: cancelled */
    async function withValues(sql) {
      guarding = true;
      try { return await askParams(sql, dialectOf(driver), paramValues); } finally { guarding = false; }
    }

    /** Ask about risky statements (when the guard is on). @returns {Promise<boolean>} go on */
    async function confirmGuard(sql, tx) {
      if (!guardEnabled()) return true;
      const risks = risksForTx(analyzeRisk(sql, driver || 'mysql'), tx);
      if (!risks.length) return true;
      guarding = true;
      try { return await confirmRisks(risks, driver); } finally { guarding = false; }
    }

    async function run(text) {
      if (runControl.isRunning() || guarding) return;
      const written = (text || '').trim();
      if (!written) { toast.info(t('sql.nothingToRun')); return; }
      const sql = await withValues(written);
      if (sql === null) { editor.focus(); return; }
      const tx = txPicker.mode();
      if (!(await confirmGuard(sql, tx))) { editor.focus(); return; }
      const tb = tabs.active();
      const { db, schema } = tb; // the user may select another database while it runs
      const current = runControl.begin(tb.id);
      let ok = true;
      try {
        const res = await api('sql.execute', {
          conn, db: db || undefined, schema: schema || undefined, sql, limit: Number(limitSel.value) || 1000,
          tx: tx === 'none' ? undefined : tx, run_id: canCancel ? current.runId : undefined,
        });
        const items = res.results || [];
        ok = !items.some((x) => x.error) && !res.cancelled;
        const firstErr = items.findIndex((x) => x.error);
        results.set(tb.id, {
          items, db, schema, active: firstErr >= 0 ? firstErr : Math.max(0, items.findIndex((x) => x.is_result_set)),
          tx: res.tx || tx, rolledBack: !!res.rolled_back, cancelled: !!res.cancelled, warnings: res.warnings || [],
          elapsed: performance.now() - current.started,
        });
        if (!res.rolled_back && splitStatements(sql, { dialect: driver }).some((s) => MUTATING.test(s.text)) && db) invalidate(conn, db);
      } catch (e) {
        ok = false;
        results.set(tb.id, { items: [failedItem(e, sql, current)], active: 0 });
      } finally {
        runControl.end();
      }
      panel.addHistory(makeEntry({ sql: written, db, ok, ms: performance.now() - current.started, items: results.get(tb.id)?.items }));
      showFinished(tb.id);
    }

    async function explain() {
      if (runControl.isRunning() || guarding) return;
      const written = editor.getRunnable().trim();
      if (!written) { toast.info(t('sql.nothingToRun')); return; }
      const sql = await withValues(written);
      if (sql === null) { editor.focus(); return; }
      const tb = tabs.active();
      const { db, schema } = tb;
      const current = runControl.begin(tb.id);
      try {
        const q = await api('sql.explain', { conn, db: db || undefined, schema: schema || undefined, sql, run_id: canCancel ? current.runId : undefined });
        results.set(tb.id, { items: [{ ...q, label: t('sql.explain') }], db, schema, active: 0 });
      } catch (e) {
        const cancelled = e.code === 'cancelled';
        results.set(tb.id, {
          items: [{ ...failedItem(e, sql, current), error_code: cancelled ? 'cancelled' : null, label: t('sql.explain') }],
          active: 0, cancelled, elapsed: performance.now() - current.started,
        });
      } finally {
        runControl.end();
      }
      showFinished(tb.id);
    }

    /** Result item for a request that failed as a whole. */
    function failedItem(e, sql, { started }) {
      return { sql: e.sql || sql, error: e.message, is_result_set: false, columns: [], rows: [], time_ms: performance.now() - started };
    }

    function showFinished(tabId) {
      announceResult(results.get(tabId));
      if (tabs.activeId() === tabId) results.render();
    }
  },

  destroy() {
    visit++;
    cleanup.forEach((fn) => { try { fn(); } catch { /* ignore */ } });
    cleanup = [];
  },
};
