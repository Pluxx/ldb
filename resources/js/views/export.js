/**
 * Export view. Sources: a whole database, selected tables (checklist with search, select
 * all / none, row counts) or a SQL query. Format cards come from `export.formats`; their
 * options are rendered by a generic bool/select/text form. The download is a form POST to
 * `export.download` aimed at a hidden iframe, so the SPA stays loaded (an error response is
 * rendered into the iframe and reported as a toast).
 *
 * Route params: ?db=&schema= (source), ?tables=a,b (preselection), ?table=x (single table),
 * ?query=<sql> (export a query result, e.g. from the SQL editor), ?format=.
 * Last used options are remembered per format in localStorage (`export.opts.<format>`).
 */
import { h, cls, debounce, setChildren, uid, downloadText } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { createSegmented } from '../ui/segmented.js';
import { toast, toastError } from '../ui/toast.js';
import { skeleton, errorState, emptyState, callout } from '../ui/feedback.js';
import { t, plural, fmtNumber } from '../i18n/index.js';
import { api, currentConn, getCsrf, recoverSession, requireLogin, usingMock } from '../api.js';
import { storage } from '../store.js';
import { href } from '../router.js';
import { getDatabases, getObjects, getSchemas } from '../data.js';

const FRAME = 'oph-export-frame';
const DELIMITER_LABEL = { ',': 'export.choice.comma', ';': 'export.choice.semicolon', '\t': 'export.choice.tab', '|': 'export.choice.pipe' };

/** Translated option label, falling back to the server's English label. */
function optLabel(format, o) {
  const key = `export.opt.${format}.${o.name}`;
  const s = t(key);
  return s === key ? o.label : s;
}

/** Now as Ymd_His in the user's time zone; sent along, so that the file gets the name shown here. */
function timeStamp() {
  const d = new Date();
  const p = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}${p(d.getMonth() + 1)}${p(d.getDate())}_${p(d.getHours())}${p(d.getMinutes())}${p(d.getSeconds())}`;
}

/** {db}[_{table}]_{Ymd_His} — mirrors ExportController::fileBase(). */
function fileName(db, single, stamp, ext, compression) {
  const base = [db || 'export', single, stamp].filter(Boolean).join('_').replace(/[\x00-\x1F\x7F/\\:*?"<>|]+/g, '_');
  if (compression === 'zip') return `${base}.zip`;
  return `${base}.${ext}${compression === 'gzip' ? '.gz' : ''}`;
}

/**
 * Submit a hidden form POST into a hidden iframe (downloads keep the SPA; an error page
 * fires the iframe's load event, which successful attachments do not).
 * @param {(error?: {code: string, message: string}) => void} onError
 */
function postDownload(fields, onError, isRetry = false) {
  let frame = document.getElementById(FRAME);
  if (!frame) {
    frame = h('iframe', { id: FRAME, name: FRAME, hidden: true, tabindex: '-1', 'aria-hidden': 'true', title: '' });
    document.body.appendChild(frame);
  }
  frame.onload = () => {
    let error;
    try {
      if (frame.contentWindow.location.href === 'about:blank') return; // the new frame itself (Firefox)
    } catch { /* an error page of the browser */ }
    try { error = JSON.parse(frame.contentDocument?.body?.textContent || '').error; } catch { /* no answer of LDB */ }
    recoverSession(isRetry ? undefined : error?.code)
      .then((again) => (again ? postDownload(fields, onError, true) : onError(error)));
  };
  const form = h('form', { method: 'POST', action: 'api.php?action=export.download', target: FRAME, hidden: true });
  const add = (name, value) => form.appendChild(h('input', { type: 'hidden', name, value: String(value) }));
  add('csrf', getCsrf() || '');
  for (const [k, v] of Object.entries({ ...fields, conn: currentConn(fields.conn) })) { // the id changes when the user logs in again
    if (Array.isArray(v)) v.forEach((x) => add(`${k}[]`, x));
    else if (v !== undefined && v !== null) add(k, v);
  }
  document.body.appendChild(form);
  form.submit();
  form.remove();
}

/** Control for one format option (bool / select / text). */
function optionField(formatId, o, value, onChange) {
  const id = uid('exo');
  const label = optLabel(formatId, o);
  if (o.type === 'bool') {
    return h('label', { for: id, class: 'flex min-h-9 items-center gap-2 text-[13px]' },
      h('input', { id, type: 'checkbox', class: 'checkbox', checked: !!value, onChange: (e) => onChange(e.target.checked) }), label);
  }
  const control = o.type === 'select'
    ? h('select', { id, class: 'select', onChange: (e) => onChange(e.target.value) },
      (o.choices || []).map((c) => h('option', { value: c.value, selected: c.value === value }, o.name === 'delimiter' && DELIMITER_LABEL[c.value] ? t(DELIMITER_LABEL[c.value]) : c.label)))
    : h('input', { id, class: 'input font-mono', dir: 'ltr', spellcheck: 'false', value: value ?? '', onInput: (e) => onChange(e.target.value) });
  return h('div', {}, h('label', { class: 'label', for: id }, label), control);
}

/**
 * Checklist of tables and views with search, select all / none (of the matches) and a count.
 * @param {object} o
 * @param {{name: string, type?: string, rows?: number}[]} o.items
 * @param {{selected: Set<string>, filter: string}} o.state  changed in place (the filter outlives this list)
 * @param {() => void} o.onChange  the selection changed
 */
function createTableChecklist({ items, state, onChange }) {
  const { selected } = state;
  const el = h('div', { class: 'card overflow-hidden' });

  function itemRow(x, updateCount) {
    const id = uid('ext');
    return h('li', {},
      h('label', { for: id, class: 'flex min-h-10 cursor-pointer items-center gap-3 px-3 py-1.5 text-[13px] hover:bg-surface-2' },
        h('input', {
          id, type: 'checkbox', class: 'checkbox', checked: selected.has(x.name),
          onChange: (e) => { if (e.target.checked) selected.add(x.name); else selected.delete(x.name); updateCount(); onChange(); },
        }),
        icon(x.type === 'view' ? 'eye' : 'table', 'text-muted'),
        h('span', { class: 'min-w-0 flex-1 truncate', dir: 'auto' }, x.name),
        x.type === 'view' ? h('span', { class: 'badge' }, t('db.view')) : null,
        h('span', { class: 'shrink-0 text-xs text-muted tabular-nums' }, x.rows === null || x.rows === undefined ? '' : plural('export.rows', Number(x.rows)))));
  }

  function draw() {
    const visible = items.filter((x) => !state.filter || x.name.toLowerCase().includes(state.filter));
    const count = h('span', { class: 'me-auto text-[12.5px] text-muted', 'aria-live': 'polite' });
    const updateCount = () => { count.textContent = t('export.selectedOf', { n: fmtNumber(selected.size), total: fmtNumber(items.length) }); };
    updateCount();
    const search = h('input', {
      type: 'search', class: 'input input-sm w-full sm:w-56', placeholder: t('db.filter'), 'aria-label': t('db.filter'), value: state.filter,
      onInput: debounce(() => { state.filter = search.value.trim().toLowerCase(); draw(); el.querySelector('input[type=search]')?.focus(); }, 120),
    });
    const setAll = (on) => { visible.forEach((x) => (on ? selected.add(x.name) : selected.delete(x.name))); draw(); onChange(); };
    setChildren(el,
      h('div', { class: 'flex flex-wrap items-center gap-2 border-b border-border bg-surface-2/40 px-3 py-2' },
        count,
        h('button', { type: 'button', class: 'btn btn-ghost btn-sm', onClick: () => setAll(true) }, t('export.selectAll')),
        h('button', { type: 'button', class: 'btn btn-ghost btn-sm', onClick: () => setAll(false) }, t('export.selectNone')),
        search),
      h('ul', { class: 'max-h-80 divide-y divide-border overflow-auto', role: 'list' },
        visible.length ? visible.map((x) => itemRow(x, updateCount)) : h('li', { class: 'px-3 py-4 text-center text-[13px] text-muted' }, t('sidebar.noMatches'))));
  }
  draw();
  return el;
}

export default {
  title: () => t('nav.export'),

  async render(el, ctx) {
    const { conn, caps } = ctx;
    const params = ctx.params || {};
    const body = h('div', { class: 'mx-auto w-full max-w-5xl space-y-5 p-4 sm:p-6' }, skeleton({ rows: 8 }));
    const footer = h('div', { 'data-toast-avoid': true, class: 'flex flex-wrap items-center gap-3 border-t border-border bg-surface px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:px-6' });
    el.replaceChildren(h('div', { class: 'min-h-0 flex-1 overflow-auto' }, body), footer);

    let meta;
    let dbs;
    try {
      [meta, dbs] = await Promise.all([api('export.formats', { conn }), getDatabases(conn)]);
    } catch (e) {
      setChildren(body, errorState(e, { onRetry: () => this.render(el, ctx) }));
      footer.hidden = true;
      return;
    }
    const formats = meta.formats || [];
    const compressions = (meta.compression || ['none']).map((c) => (typeof c === 'string' ? c : c.id));

    const preTables = (params.tables || params.table || '').split(',').map((s) => s.trim()).filter(Boolean);
    const known = (list, ...wanted) => wanted.find((x) => list.includes(x));
    const formatIds = formats.map((f) => f.id);
    const state = {
      db: params.db || ctx.db || '',
      schema: params.schema || ctx.schema || '',
      mode: params.query ? 'query' : preTables.length ? 'tables' : 'database',
      selected: new Set(preTables),
      query: params.query || '',
      format: known(formatIds, params.format, storage.get('export.format')) ?? formatIds[0],
      compression: known(compressions, storage.get('export.compression')) ?? 'none',
      options: {},
      stamp: '',
      includeObjects: null, // routines, triggers and events: null = not chosen, only with a whole database
      objects: null,
      filter: '',
    };
    if (!state.db && dbs.length === 1) state.db = dbs[0].name;

    const fmt = () => formats.find((f) => f.id === state.format);
    const loadOptions = () => {
      const f = fmt();
      const saved = storage.get(`export.opts.${state.format}`, {}) || {};
      state.options = {};
      for (const o of f?.options || []) {
        const v = saved[o.name];
        const valid = v !== undefined && (o.type !== 'select' || (o.choices || []).some((c) => c.value === v));
        state.options[o.name] = valid ? v : o.default;
      }
      applyObjects();
    };
    /** Not remembered: what fits depends on the source. A whole database without its routines is not whole. */
    const applyObjects = () => {
      if ('objects' in state.options) state.options.objects = state.includeObjects ?? state.mode === 'database';
    };
    const saveOptions = () => {
      const { objects, ...remembered } = state.options;
      storage.set(`export.opts.${state.format}`, remembered);
      storage.set('export.format', state.format);
      storage.set('export.compression', state.compression);
    };
    loadOptions();

    /* -------------------------------------------------------------- source */
    const serverBox = h('div', { class: 'flex flex-wrap gap-3' });
    const tablesBox = h('div');
    const allObjects = () => {
      if (!state.objects) return [];
      const seen = new Set();
      return [...(state.objects.tables || []), ...(state.objects.views || []).map((v) => ({ ...v, type: 'view' }))]
        .filter((x) => (seen.has(x.name) ? false : seen.add(x.name)));
    };
    const chosenTables = () => (state.mode === 'tables' ? allObjects().filter((x) => state.selected.has(x.name)).map((x) => x.name) : state.mode === 'database' ? allObjects().map((x) => x.name) : []);

    async function loadObjects() {
      state.objects = null;
      if (!state.db) { drawTables(); refresh(); return; }
      tablesBox.replaceChildren(skeleton({ rows: 4 }));
      try {
        if (caps.schemas && !state.schema) {
          const schemas = await getSchemas(conn, state.db).catch(() => []);
          state.schema = schemas.includes('public') ? 'public' : (schemas[0] || '');
          drawSource();
        }
        state.objects = await getObjects(conn, state.db, state.schema || undefined);
        const names = new Set(allObjects().map((x) => x.name));
        for (const n of [...state.selected]) if (!names.has(n)) state.selected.delete(n);
      } catch (e) {
        tablesBox.replaceChildren(errorState(e, { onRetry: loadObjects }));
        return;
      }
      drawTables();
      refresh();
    }

    function drawSource() {
      const dbId = uid('exdb');
      const scId = uid('exsc');
      const dbSel = h('select', { id: dbId, class: 'select', onChange: () => { state.db = dbSel.value; state.schema = ''; state.selected.clear(); drawSource(); loadObjects(); } },
        h('option', { value: '' }, t('export.chooseDb')),
        dbs.map((d) => h('option', { value: d.name, selected: d.name === state.db }, d.name)));
      let schemaField = null;
      if (caps.schemas && state.db) {
        const scSel = h('select', { id: scId, class: 'select', onChange: () => { state.schema = scSel.value; state.selected.clear(); loadObjects(); } });
        getSchemas(conn, state.db).then((list) => {
          setChildren(scSel, list.map((s) => h('option', { value: s, selected: s === state.schema }, s)));
        }).catch(() => {});
        schemaField = h('div', { class: 'min-w-0 flex-1' }, h('label', { class: 'label', for: scId }, t('export.schema')), scSel);
      }
      setChildren(serverBox,
        h('div', { class: 'min-w-0 flex-1 sm:max-w-sm' }, h('label', { class: 'label', for: dbId }, t('export.database')), dbSel),
        schemaField);
    }

    const queryArea = h('textarea', {
      class: 'textarea font-mono text-[13px]', rows: 5, dir: 'ltr', spellcheck: 'false', placeholder: 'SELECT …', 'aria-label': t('export.mode.query'),
      onInput: () => { state.query = queryArea.value; refresh(); },
    });
    queryArea.value = state.query;
    const queryBox = h('div', {}, queryArea, h('p', { class: 'help' }, t('export.queryHelp')));
    const modePicker = createSegmented({
      label: t('export.source'),
      items: ['database', 'tables', 'query'].map((id) => ({ id, label: t(`export.mode.${id}`), icon: { database: 'database', tables: 'table', query: 'terminal' }[id] })),
      value: state.mode,
      onPick: (id) => { state.mode = id; applyObjects(); drawOptions(); drawMode(); drawTables(); refresh(); },
    });
    function drawMode() {
      queryBox.hidden = state.mode !== 'query';
      tablesBox.hidden = state.mode === 'query';
    }

    /** Whether routines, triggers and events of the database are in the file, null if it has none. */
    function objectsNote() {
      const labels = { routines: 'sidebar.group.routines', triggers: 'routines.groupTriggers', events: 'routines.groupEvents' };
      const list = Object.entries(labels).filter(([kind]) => state.objects[kind]?.length)
        .map(([kind, key]) => `${t(key)}: ${fmtNumber(state.objects[kind].length)}`).join(', ');
      if (!list) return null;
      return h('p', {}, t(state.options.objects && state.options.structure ? 'export.objects.included' : 'export.objects.left', { list }));
    }

    function drawTables() {
      if (state.mode === 'query') return;
      if (!state.db) { tablesBox.replaceChildren(callout('info', t('export.chooseDbHint'))); return; }
      if (!state.objects) return;
      const items = allObjects();
      if (state.mode === 'database') {
        tablesBox.replaceChildren(h('div', { class: 'space-y-1 text-[13px] text-muted' }, h('p', {}, plural('export.allTables', items.length)), objectsNote()));
        return;
      }
      if (!items.length) { tablesBox.replaceChildren(emptyState({ icon: 'table', title: t('db.noTables') })); return; }
      tablesBox.replaceChildren(createTableChecklist({ items, state, onChange: refresh }));
    }

    /* -------------------------------------------------------------- format + options */
    const formatBox = h('div', { class: 'grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-6', role: 'radiogroup', 'aria-label': t('export.format') });
    const optionsBox = h('div', { class: 'grid grid-cols-1 gap-x-6 gap-y-3 sm:grid-cols-2' });

    function drawFormats() {
      setChildren(formatBox, formats.map((f) => {
        const on = f.id === state.format;
        return h('button', {
          type: 'button', role: 'radio', 'aria-checked': String(on),
          class: 'choice flex min-h-14 flex-col items-start gap-0.5 px-3 py-2 text-start',
          onClick: () => { if (state.format === f.id) return; saveOptions(); state.format = f.id; loadOptions(); drawFormats(); drawOptions(); drawTables(); refresh(); },
        },
        h('span', { class: 'text-[13px] font-medium' }, t(`export.format.${f.id}`) === `export.format.${f.id}` ? f.label : t(`export.format.${f.id}`)),
        h('span', { class: 'font-mono text-xs text-muted', dir: 'ltr' }, `.${f.extension}`));
      }));
    }

    function drawOptions() {
      const f = fmt();
      const fields = (f?.options || []).map((o) => optionField(f.id, o, state.options[o.name], (v) => { state.options[o.name] = v; if (o.name === 'objects') state.includeObjects = v; if (state.mode === 'database') drawTables(); saveOptions(); refresh(); }));
      setChildren(optionsBox, fields.length ? fields : h('p', { class: 'text-[13px] text-muted' }, t('export.noOptions')));
      const reset = h('button', { type: 'button', class: 'btn btn-ghost btn-sm', onClick: () => { storage.remove(`export.opts.${state.format}`); state.includeObjects = null; loadOptions(); drawOptions(); drawTables(); refresh(); } }, icon('refresh'), t('export.resetOptions'));
      optionsBox.appendChild(h('div', { class: 'sm:col-span-2' }, reset));
    }

    const compressionPicker = createSegmented({
      label: t('export.compression'), items: compressions.map((c) => ({ id: c, label: t(`export.compression.${c}`) })), value: state.compression,
      onPick: (id) => { state.compression = id; saveOptions(); refresh(); },
    });

    /* -------------------------------------------------------------- summary + submit */
    const fileLabel = h('code', { class: 'min-w-0 truncate font-mono text-[12.5px]', dir: 'ltr' });
    const warnBox = h('div');
    const exportBtn = h('button', { type: 'button', class: 'btn btn-primary', onClick: () => submit() }, icon('download'), t('export.submit'));
    // button on the start side: toasts appear in the bottom-end corner and would cover it
    setChildren(footer,
      exportBtn,
      h('div', { class: 'flex min-w-0 flex-1 items-center gap-2 text-muted' }, icon('file-down', 'shrink-0'), h('span', { class: 'sr-only' }, t('export.filename')), fileLabel));

    /** Why nothing can be exported yet, or null. */
    function missing() {
      if (!fmt()) return t('export.noFormat');
      if (state.mode === 'query') return state.query.trim() ? null : t('export.needQuery');
      if (!state.db) return t('export.chooseDbHint');
      return state.objects && !chosenTables().length ? t('export.needTables') : null;
    }

    function refresh() {
      const f = fmt();
      const tables = chosenTables();
      const single = state.mode === 'query' ? 'query' : tables.length === 1 ? tables[0] : null;
      state.stamp = timeStamp();
      fileLabel.textContent = f ? fileName(state.db, single, state.stamp, f.extension, state.compression) : '';
      fileLabel.title = fileLabel.textContent;
      const reason = missing();
      exportBtn.disabled = !!reason || (state.mode !== 'query' && !state.objects);
      exportBtn.title = reason || '';
      const multiCsv = f?.id === 'csv' && state.mode !== 'query' && tables.length > 1;
      setChildren(warnBox, multiCsv && !state.options.multi ? callout('info', t('export.csvMulti')) : null);
    }

    /** Errors after the download started would only truncate the file: check the query first. */
    async function isQueryValid() {
      exportBtn.disabled = true;
      try {
        await api('export.check', { conn, db: state.db || undefined, schema: state.schema || undefined, query: state.query });
      } catch (e) {
        if (e.code === 'read_only') toast.error(t('export.onlyReading'), { detail: e.message });
        else toastError(e, t('export.failed'));
        return false;
      } finally {
        refresh();
      }
      return true;
    }

    async function submit() {
      const f = fmt();
      if (!f || exportBtn.disabled) return;
      if (state.mode === 'query' && !(await isQueryValid())) return;
      saveOptions();
      refresh();
      const options = { ...state.options, compression: state.compression };
      let tables = chosenTables();
      if (state.mode === 'query') { options.query = state.query; tables = []; }
      if (f.id === 'csv' && tables.length > 1) options.multi = true;
      const fields = { conn, db: state.db || undefined, schema: state.schema || undefined, format: f.id, options: JSON.stringify(options), stamp: state.stamp };
      // whole database: no table list, the server exports every table (also ones created meanwhile)
      if (state.mode === 'tables') fields.tables = JSON.stringify(tables);
      const name = fileLabel.textContent;
      if (usingMock()) {
        api('export.download', { ...fields, tables })
          .then((res) => { downloadText(res.filename || name, res.content || '', res.mime); toast.success(t('export.started', { name })); })
          .catch((e) => toastError(e, t('export.failed')));
        return;
      }
      let started = null;
      postDownload(fields, (error) => {
        started?.close();
        if (error?.code === 'auth_required') requireLogin(error);
        else toast.error(t('export.failed'), { detail: error?.message || undefined });
      });
      started = toast.success(t('export.started', { name }), { detail: t('export.startedHint') });
    }

    /* -------------------------------------------------------------- layout */
    const section = (title, ...children) => h('section', { class: 'space-y-3' }, h('h2', { class: 'text-[15px] font-semibold' }, title), ...children);
    setChildren(body,
      h('div', { class: 'flex flex-wrap items-end justify-between gap-3' },
        h('div', { class: 'min-w-0' },
          h('h1', { class: 'page-title min-w-0 flex items-center gap-2.5' }, icon('download', 'size-5 text-muted'), t('nav.export')),
          h('p', { class: 'mt-0.5 text-[13px] text-muted' }, t('export.subtitle'))),
        h('a', { href: href.import(conn, { db: state.db || undefined, schema: state.schema || undefined }), class: 'btn btn-sm' }, icon('upload'), t('nav.import'))),
      section(t('export.source'), h('div', { class: 'space-y-3' }, serverBox, modePicker, queryBox, tablesBox)),
      section(t('export.format'), formatBox),
      section(t('export.options'), h('div', { class: 'card space-y-4 p-4' }, optionsBox, warnBox)),
      section(t('export.compression'), compressionPicker));

    drawSource();
    drawMode();
    drawFormats();
    drawOptions();
    refresh();
    await loadObjects();
  },
};
