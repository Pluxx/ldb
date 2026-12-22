/**
 * Import view: drag & drop / file picker, size check against the server limit (`import.options`),
 * format auto-detection by extension, SQL options (stop on error, resume from statement) and
 * CSV options (target table, delimiter auto-detect, enclosure, header row, encoding, NULL
 * handling, truncate first) with a client-side preview of the first rows decoded through
 * TextDecoder in the chosen encoding and a file column → table column mapping.
 * Uploads through XMLHttpRequest (api.uploadForm) for progress; shows the result (counts, time,
 * errors) and offers "resume" after an aborted SQL import. Route params: ?db=&schema=&table=.
 */
import { h, cls, setChildren, uid } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { formDialog } from '../ui/modal.js';
import { toast, toastError } from '../ui/toast.js';
import { skeleton, errorState, callout, readOnlyState } from '../ui/feedback.js';
import { t, plural, fmtNumber, fmtBytes } from '../i18n/index.js';
import { api, uploadForm } from '../api.js';
import { href } from '../router.js';
import { getDatabases, getObjects, getSchemas, getTableInfo, invalidate } from '../data.js';
import { PREVIEW_BYTES, guessEncoding, previewCsv, defaultMapping } from './_import-csv.js';
import { csvPreview } from './_import-preview.js';
import { createUploadProgress, importResult } from './_import-result.js';

const ACCEPT = '.sql,.gz,.zip,.bz2,.csv,.tsv,.txt';
const DELIMITER_LABEL = { ',': 'export.choice.comma', ';': 'export.choice.semicolon', '\t': 'export.choice.tab', '|': 'export.choice.pipe' };

/** Detect format from a file name. */
function detectFormat(name) {
  const n = name.toLowerCase().replace(/\.(gz|zip|bz2)$/, '');
  return /\.(csv|tsv|txt)$/.test(n) ? 'csv' : 'sql';
}
const isCompressed = (name) => /\.(gz|zip|bz2)$/i.test(name);

const field = (label, control, help) => {
  const id = control.id || uid('imo');
  control.id = id;
  return h('div', { class: 'min-w-0' }, h('label', { class: 'label', for: id }, label), control, help ? h('p', { class: 'help' }, help) : null);
};
const check = (label, value, onChange, help) => {
  const id = uid('imc');
  return h('div', {}, h('label', { for: id, class: 'flex min-h-9 items-center gap-2 text-[13px]' },
    h('input', { id, type: 'checkbox', class: 'checkbox', checked: value, onChange: (e) => onChange(e.target.checked) }), label),
  help ? h('p', { class: 'help ms-6' }, help) : null);
};

/** Label for picking or dropping a file. @returns {{el: HTMLElement, content: HTMLElement}} content: what it shows */
function createDropZone(onFile) {
  const input = h('input', { type: 'file', accept: ACCEPT, class: 'sr-only', id: uid('imf'), onChange: () => input.files[0] && onFile(input.files[0]) });
  const content = h('div', { class: 'min-w-0 text-center' });
  const highlight = (on) => ['border-accent', 'bg-accent-soft'].forEach((c) => el.classList.toggle(c, on));
  const el = h('label', {
    for: input.id,
    class: 'flex min-h-36 cursor-pointer flex-col items-center justify-center gap-2 border-2 border-dashed border-border-strong bg-surface px-4 py-6 text-[13px] transition-colors hover:border-accent focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-focus',
    onDragover: (e) => { e.preventDefault(); highlight(true); },
    onDragleave: () => highlight(false),
    onDrop: (e) => { e.preventDefault(); highlight(false); const f = e.dataTransfer?.files?.[0]; if (f) onFile(f); },
  }, input, content);
  return { el, content };
}

export default {
  title: () => t('nav.import'),

  async render(el, ctx) {
    const { conn, caps } = ctx;
    const params = ctx.params || {};
    const body = h('div', { class: 'mx-auto w-full max-w-5xl space-y-5 p-4 sm:p-6' }, skeleton({ rows: 8 }));
    el.replaceChildren(h('div', { class: 'min-h-0 flex-1 overflow-auto' }, body));
    if (ctx.readOnly) { setChildren(body, readOnlyState()); return; }

    let opts;
    let dbs;
    try {
      [opts, dbs] = await Promise.all([api('import.options', { conn }).catch(() => ({ encodings: [{ id: 'UTF-8', label: 'Unicode (UTF-8)' }], upload_max: 0 })), getDatabases(conn)]);
    } catch (e) {
      setChildren(body, errorState(e, { onRetry: () => this.render(el, ctx) }));
      return;
    }
    const encodings = opts.encodings?.length ? opts.encodings : [{ id: 'UTF-8', label: 'UTF-8' }];
    const limit = Number(opts.upload_max) || 0;

    const state = {
      db: params.db || ctx.db || '',
      schema: params.schema || ctx.schema || '',
      file: null,
      bytes: null,       // Uint8Array preview slice
      format: 'sql',
      sql: { stop_on_error: true, skip_statements: 0 },
      csv: { table: params.table || '', delimiter: 'auto', enclosure: '"', header: true, encoding: 'UTF-8', null_as: '\\N', empty_as_null: false, truncate_first: false },
      tables: [],
      tableCols: [],
      mapping: [],       // per file column: table column name or '' (skip)
      preview: null,     // {rows, delim, error?}
      busy: null,        // AbortController while uploading
      result: null,
    };

    /* -------------------------------------------------------------- target */
    const targetBox = h('div', { class: 'flex flex-wrap items-end gap-3' });
    async function drawTarget() {
      const dbId = uid('imdb');
      const dbSel = h('select', { id: dbId, class: 'select', onChange: async () => { state.db = dbSel.value; state.schema = ''; state.csv.table = ''; await drawTarget(); await loadTables(); } },
        h('option', { value: '' }, t('import.chooseDb')),
        dbs.map((d) => h('option', { value: d.name, selected: d.name === state.db }, d.name)));
      let schemaField = null;
      if (caps.schemas && state.db) {
        const list = await getSchemas(conn, state.db).catch(() => []);
        if (!state.schema) state.schema = list.includes('public') ? 'public' : (list[0] || '');
        const scId = uid('imsc');
        const scSel = h('select', { id: scId, class: 'select', onChange: () => { state.schema = scSel.value; state.csv.table = ''; loadTables(); } },
          list.map((s) => h('option', { value: s, selected: s === state.schema }, s)));
        schemaField = h('div', { class: 'min-w-0 flex-1 sm:max-w-xs' }, h('label', { class: 'label', for: scId }, t('import.schema')), scSel);
      }
      setChildren(targetBox,
        h('div', { class: 'min-w-0 flex-1 sm:max-w-sm' }, h('label', { class: 'label', for: dbId }, t('import.database')), dbSel),
        schemaField,
        caps.create_database !== false ? h('button', { type: 'button', class: 'btn', onClick: createDb }, icon('plus'), t('import.newDb')) : null);
    }

    async function createDb() {
      const res = await formDialog({
        title: t('server.createDb'), submitLabel: t('common.create'),
        fields: [{ name: 'name', label: t('server.dbName'), required: true, mono: true }],
        onSubmit: async (v) => { await api('db.create', { conn, name: v.name }); return v; },
      });
      if (!res) return;
      toast.success(t('server.dbCreated', { name: res.name }));
      invalidate(conn);
      dbs = await getDatabases(conn, true).catch(() => dbs);
      state.db = res.name;
      state.schema = '';
      await drawTarget();
      await loadTables();
    }

    async function loadTables() {
      state.tables = [];
      if (state.db) {
        try {
          const o = await getObjects(conn, state.db, state.schema || undefined);
          state.tables = (o.tables || []).filter((x) => x.type !== 'view').map((x) => x.name);
        } catch (e) { toastError(e); }
      }
      if (state.csv.table && !state.tables.includes(state.csv.table)) state.csv.table = '';
      if (!state.csv.table && state.file && state.tables.length) {
        const base = state.file.name.replace(/\.(gz|zip|bz2)$/i, '').replace(/\.[^.]+$/, '').toLowerCase();
        state.csv.table = state.tables.find((n) => n.toLowerCase() === base) || '';
      }
      await loadTableCols();
    }

    async function loadTableCols() {
      state.tableCols = [];
      if (state.db && state.csv.table) {
        try { state.tableCols = (await getTableInfo(conn, state.db, state.schema || undefined, state.csv.table)).columns.map((c) => c.name); } catch (e) { toastError(e); }
      }
      autoMap();
      drawOptions();
    }

    /* -------------------------------------------------------------- file */
    const drop = createDropZone(setFile);

    function drawDrop() {
      const f = state.file;
      if (!f) {
        setChildren(drop.content,
          h('span', { class: 'mx-auto mb-1 flex size-10 items-center justify-center bg-surface-2 text-muted' }, icon('file-up', 'size-5')),
          h('div', { class: 'font-medium' }, t('import.dropHere')),
          h('div', { class: 'text-muted' }, t('import.orPick')),
          h('div', { class: 'mt-1 text-xs text-muted' }, t('import.accepted', { list: ACCEPT.replace(/,/g, ' ') }), limit ? ` · ${t('import.limit', { size: fmtBytes(limit) })}` : ''));
        return;
      }
      const tooBig = limit && f.size > limit;
      setChildren(drop.content,
        h('span', { class: 'mx-auto mb-1 flex size-10 items-center justify-center bg-accent-soft text-accent' }, icon(state.format === 'csv' ? 'table-2' : 'file-code', 'size-5')),
        h('div', { class: 'max-w-full truncate font-medium', dir: 'auto', title: f.name }, f.name),
        h('div', { class: cls('tabular-nums', tooBig ? 'font-medium text-danger' : 'text-muted') },
          limit ? t('import.sizeOfLimit', { size: fmtBytes(f.size), limit: fmtBytes(limit) }) : fmtBytes(f.size)),
        h('div', { class: 'mt-1 text-xs text-accent' }, t('import.changeFile')));
    }

    async function setFile(f) {
      state.file = f;
      state.result = null;
      state.format = detectFormat(f.name);
      if (/\.tsv(\.(gz|zip|bz2))?$/i.test(f.name)) state.csv.delimiter = '\t';
      state.bytes = null;
      if (state.format === 'csv' && !isCompressed(f.name)) {
        try { await readPreviewBytes(); } catch { state.bytes = null; }
      }
      state.sql.skip_statements = 0;
      drawDrop();
      drawFormat();
      if (state.format === 'csv') await loadTables(); else drawOptions();
      drawResult();
    }

    async function readPreviewBytes() {
      state.bytes = new Uint8Array(await state.file.slice(0, PREVIEW_BYTES).arrayBuffer());
      state.csv.encoding = guessEncoding(state.bytes, encodings) || state.csv.encoding;
    }

    /* -------------------------------------------------------------- format + options */
    const formatBox = h('div');
    function drawFormat() {
      setChildren(formatBox, state.file ? h('div', { class: 'flex flex-wrap items-center gap-3' },
        h('span', { class: 'label mb-0' }, t('import.format')),
        h('div', { class: 'segmented', role: 'radiogroup', 'aria-label': t('import.format') },
          [['sql', 'SQL', 'file-code'], ['csv', 'CSV', 'table-2']].map(([id, label, ic]) => h('button', {
            type: 'button', role: 'radio', 'aria-checked': String(state.format === id),
            onClick: () => setFormat(id),
          }, icon(ic), label)))) : null);
    }

    async function setFormat(id) {
      if (state.format === id) return;
      state.format = id;
      if (id === 'csv' && !state.bytes && !isCompressed(state.file.name)) await readPreviewBytes();
      drawFormat();
      drawDrop();
      if (id === 'csv') await loadTables(); else drawOptions();
    }

    const optionsBox = h('div', { class: 'space-y-4' });

    function drawOptions() {
      setChildren(optionsBox, !state.file ? null : state.format === 'sql' ? sqlOptions() : [csvOptions(), previewBlock()]);
      updateSubmit();
    }

    function sqlOptions() {
      const skipIn = h('input', { type: 'number', min: '0', class: 'input w-40 tabular-nums', value: String(state.sql.skip_statements || 0), onInput: () => { state.sql.skip_statements = Math.max(0, Number(skipIn.value) || 0); } });
      return h('div', { class: 'card grid grid-cols-1 gap-4 p-4 sm:grid-cols-2' },
        check(t('import.stopOnError'), state.sql.stop_on_error, (v) => { state.sql.stop_on_error = v; }, t('import.stopOnErrorHelp')),
        field(t('import.skipStatements'), skipIn, t('import.skipStatementsHelp')));
    }

    function csvOptions() {
      const c = state.csv;
      // other file columns: map them anew; else keep the user's choice
      const fileColumns = () => JSON.stringify(c.header ? state.preview?.rows[0] : state.mapping.length);
      const reparse = () => {
        const before = fileColumns();
        const { mapping } = state;
        autoMap();
        if (fileColumns() === before && state.mapping.length === mapping.length) state.mapping = mapping;
        drawOptions();
      };
      const tableSel = h('select', { class: 'select', onChange: () => { c.table = tableSel.value; loadTableCols(); } },
        h('option', { value: '' }, state.tables.length ? t('import.chooseTable') : t('import.noTables')),
        state.tables.map((n) => h('option', { value: n, selected: n === c.table }, n)));
      const delimSel = h('select', { class: 'select', onChange: () => { c.delimiter = delimSel.value; reparse(); } },
        [['auto', t('import.delimAuto')], ...Object.entries(DELIMITER_LABEL).map(([d, key]) => [d, t(key)])]
          .map(([v, l]) => h('option', { value: v, selected: v === c.delimiter }, l)));
      const encIn = h('input', { class: 'input w-20 font-mono', dir: 'ltr', maxlength: '1', value: c.enclosure, onChange: () => { c.enclosure = encIn.value || '"'; reparse(); } });
      const encodingSel = h('select', { class: 'select', onChange: () => { c.encoding = encodingSel.value; reparse(); } },
        encodings.map((e) => h('option', { value: e.id, selected: e.id === c.encoding }, e.label)));
      const nullIn = h('input', { class: 'input font-mono', dir: 'ltr', value: c.null_as, onInput: () => { c.null_as = nullIn.value; } });

      return h('div', { class: 'card grid grid-cols-1 gap-4 p-4 sm:grid-cols-2 lg:grid-cols-3' },
        field(t('import.targetTable'), tableSel, t('import.targetTableHelp')),
        field(t('import.encoding'), encodingSel),
        field(t('import.delimiter'), delimSel, c.delimiter === 'auto' && state.preview?.delim ? t('import.delimDetected', { d: t(DELIMITER_LABEL[state.preview.delim]) }) : null),
        field(t('import.enclosure'), encIn),
        field(t('import.nullAs'), nullIn, t('import.nullAsHelp')),
        h('div', { class: 'space-y-1' },
          check(t('import.header'), c.header, (v) => { c.header = v; autoMap(); drawOptions(); }),
          check(t('import.emptyAsNull'), c.empty_as_null, (v) => { c.empty_as_null = v; }),
          check(t('import.truncateFirst'), c.truncate_first, (v) => { c.truncate_first = v; })));
    }

    function buildPreview() {
      state.preview = null;
      if (state.format !== 'csv' || !state.bytes) return;
      state.preview = previewCsv(state.bytes, state.csv)
        || { rows: [], delim: ',', error: t('import.decoderMissing', { enc: state.csv.encoding }) };
    }

    function autoMap() {
      buildPreview();
      state.mapping = defaultMapping(state.preview?.rows || [], state.tableCols, state.csv.header);
    }

    function previewBlock() {
      if (!state.bytes) {
        return callout('info', isCompressed(state.file.name) ? t('import.noPreviewCompressed') : t('import.noPreview'));
      }
      if (!state.preview) return null;
      if (state.preview.error) return callout('warning', state.preview.error);
      return csvPreview({
        rows: state.preview.rows, csv: state.csv, tableCols: state.tableCols, mapping: state.mapping,
        onMap: (i, column) => { state.mapping[i] = column; drawOptions(); },
      });
    }

    /* -------------------------------------------------------------- upload */
    const progress = createUploadProgress();
    const submitBtn = h('button', { type: 'button', class: 'btn btn-primary', onClick: () => start() }, icon('upload'), t('import.submit'));
    const cancelBtn = h('button', { type: 'button', class: 'btn', hidden: true, onClick: () => state.busy?.abort() }, t('common.cancel'));
    const submitHint = h('span', { class: 'text-[12.5px] text-muted' });

    function blocker() {
      if (!state.db) return t('import.chooseDb');
      if (!state.file) return t('import.chooseFile');
      if (limit && state.file.size > limit) return t('import.tooLarge', { limit: fmtBytes(limit) });
      if (state.format === 'csv' && !state.csv.table) return t('import.chooseTable');
      if (state.format === 'csv' && state.bytes && state.tableCols.length && !state.mapping.some(Boolean)) return t('import.noMapping');
      return null;
    }
    function updateSubmit() {
      const b = blocker();
      submitBtn.disabled = !!b || !!state.busy;
      submitHint.textContent = state.busy ? '' : b || '';
    }

    /** Parameters of import.upload. */
    function uploadFields() {
      const fields = { conn, db: state.db, schema: state.schema || undefined, format: state.format, file: state.file };
      if (state.format === 'sql') {
        fields.options = { stop_on_error: state.sql.stop_on_error, skip_statements: state.sql.skip_statements || 0 };
        return fields;
      }
      const { table, ...csvParams } = state.csv;
      const delim = csvParams.delimiter === 'auto' ? (state.preview?.delim || ',') : csvParams.delimiter;
      csvParams.delimiter = delim === '\t' ? 'tab' : delim;
      if (state.bytes && state.tableCols.length && state.mapping.length) csvParams.columns = state.mapping.map((m) => m || null);
      fields.table = table;
      fields.csv_options = csvParams;
      return fields;
    }

    async function start() {
      if (blocker() || state.busy) return;
      const fields = uploadFields();
      state.busy = new AbortController();
      state.result = null;
      drawResult();
      progress.el.hidden = false;
      cancelBtn.hidden = false;
      updateSubmit();
      progress.set(0, fields.file.size);
      try {
        const res = await uploadForm('import.upload', fields, { onProgress: progress.set, signal: state.busy.signal });
        state.result = res;
        invalidate(conn, state.db);
        const n = state.format === 'csv' ? plural('import.rowsImported', res.rows ?? res.statements ?? 0) : plural('import.statementsRun', res.statements ?? 0);
        if (res.errors?.length) toast.warning(t('import.doneWithErrors', { what: n, n: res.errors.length }));
        else toast.success(t('import.done', { what: n }));
      } catch (e) {
        if (e.code !== 'aborted') toastError(e, t('import.failed'));
        else toast.info(t('import.cancelled'));
      } finally {
        state.busy = null;
        progress.el.hidden = true;
        cancelBtn.hidden = true;
        updateSubmit();
        drawResult();
      }
    }

    /* -------------------------------------------------------------- result */
    const resultBox = h('div');
    function drawResult() {
      const r = state.result;
      if (!r) { setChildren(resultBox); return; }
      setChildren(resultBox, importResult(r, {
        csv: r.rows !== undefined && state.format === 'csv',
        target: { conn, db: state.db, schema: state.schema, table: state.csv.table },
        onResume: (skip) => {
          state.sql.skip_statements = skip;
          drawOptions();
          toast.info(t('import.resumeSet', { n: fmtNumber(skip) }));
        },
      }));
    }

    /* -------------------------------------------------------------- layout */
    const section = (title, ...children) => h('section', { class: 'space-y-3' }, h('h2', { class: 'text-[14px] font-semibold' }, title), ...children);
    setChildren(body,
      h('div', { class: 'flex flex-wrap items-end justify-between gap-3' },
        h('div', { class: 'min-w-0' },
          h('h1', { class: 'flex items-center gap-2 text-xl font-semibold tracking-tight' }, icon('upload', 'size-5 text-muted'), t('nav.import')),
          h('p', { class: 'mt-0.5 text-[13px] text-muted' }, t('import.subtitle'))),
        h('a', { href: href.export(conn, { db: state.db || undefined, schema: state.schema || undefined }), class: 'btn btn-sm' }, icon('download'), t('nav.export'))),
      section(t('import.target'), targetBox),
      section(t('import.file'), drop.el, formatBox),
      optionsBox,
      h('div', { class: 'flex flex-wrap items-center gap-3' }, submitBtn, cancelBtn, submitHint),
      progress.el,
      resultBox);

    drawDrop();
    await drawTarget();
    if (state.db) await loadTables();
    updateSubmit();
  },
};
