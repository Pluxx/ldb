/**
 * Login view: driver picker cards (with availability), presets, host/port/user/password/db,
 * SQLite file path, remembers last driver/host/user/preset (never the password).
 * Honors auth.status settings: allow_arbitrary_server=false / only_presets → preset choice
 * only (no host/port), sqlite_enabled → SQLite option.
 * Two-factor logins: auth.login answers {twofa_required} → code step (auth.verify2fa with a
 * TOTP or recovery code); a reload while a login is pending (status.twofa_pending) resumes it,
 * also in "add connection" mode (a panel's direct login of a 2FA login lands on #/login?add=1).
 */
import { h, cls, uid } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { logo } from '../ui/logo.js';
import { bindMenu } from '../ui/menu.js';
import { callout } from '../ui/feedback.js';
import { t, LOCALES, locale } from '../i18n/index.js';
import { api } from '../api.js';
import { appStore, storage } from '../store.js';
import { setAuth, changeLocale } from '../session.js';
import { sanitizeNext, swapConn, serverHint, withParams } from '../share.js';
import { navigate, href } from '../router.js';
import { themeIcon, themeItems } from '../ui/theme.js';
import { createCodeStep } from './_login-code-step.js';

const DEFAULT_PORTS = { mysql: 3306, pgsql: 5432, sqlsrv: 1433 };
const DRIVER_ICON = { mysql: 'database', pgsql: 'database', sqlite: 'hard-drive', sqlsrv: 'server' };

/** Labelled form field. */
function field(label, input) {
  const id = input.id || uid('lg');
  input.id = id;
  return h('div', { class: 'min-w-0' }, h('label', { class: 'label', for: id }, label), input);
}

const presetLabel = (p) => p.label || `${p.driver} · ${p.host}`;

/**
 * Driver and preset selected at first: a share link's server (?srv), else the last login, else
 * the first preset or usable driver.
 * @param {object} o
 * @param {object[]} o.drivers
 * @param {object[]} o.presets
 * @param {boolean} o.presetOnly
 * @param {boolean} o.sqliteFree  a plain SQLite file is offered next to the presets
 * @param {{driver?: string, preset?: string}} o.last
 * @param {{preset?: object, driver?: object}} o.hint
 * @returns {{driver: string, preset: string}} preset '' = none
 */
function initialTarget({ drivers, presets, presetOnly, sqliteFree, last, hint }) {
  const usable = drivers.filter((d) => d.available);
  const target = { driver: usable.some((d) => d.id === last.driver) ? last.driver : (usable[0]?.id || 'mysql'), preset: '' };
  if (presets.some((p) => p.id === last.preset)) target.preset = last.preset;
  else if (presetOnly && !(sqliteFree && (last.driver === 'sqlite' || !presets.length))) target.preset = presets[0]?.id || '';
  else if (!last.driver) target.preset = presets.find((p) => usable.some((d) => d.id === p.driver))?.id || ''; // first visit: a server the administrator set up
  if (sqliteFree && !target.preset) target.driver = 'sqlite';
  if (hint.preset) target.preset = hint.preset.id;
  else if (hint.driver) {
    target.driver = hint.driver.id;
    if (!presetOnly) target.preset = '';
  }
  return target;
}

/** Password input with a show / hide button. */
function createPasswordInput() {
  const input = h('input', { class: 'input pe-10', name: 'password', type: 'password', autocomplete: 'current-password', dir: 'ltr' });
  const toggle = h('button', {
    type: 'button', class: 'absolute end-1 top-1/2 -translate-y-1/2 btn btn-ghost btn-sm btn-icon', 'aria-label': t('login.showPassword'), 'aria-pressed': 'false',
    onClick: () => {
      const show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      toggle.setAttribute('aria-pressed', String(show));
      toggle.replaceChildren(icon(show ? 'eye-off' : 'eye'));
    },
  }, icon('eye'));
  input.id = uid('lg');
  return { input, el: h('div', {}, h('label', { class: 'label', for: input.id }, t('login.password')), h('div', { class: 'relative' }, input, toggle)) };
}

/**
 * Driver cards (radio group; arrow keys move between the available drivers).
 * @param {object[]} drivers
 * @param {(id: string) => void} onPick  clicked or reached by keyboard
 */
function createDriverCards(drivers, onPick) {
  const el = h('div', { class: 'grid grid-cols-2 gap-2', role: 'radiogroup', 'aria-label': t('login.driver') });

  function onKeydown(e, selected) {
    const fwd = ['ArrowRight', 'ArrowDown'];
    const back = ['ArrowLeft', 'ArrowUp'];
    if (![...fwd, ...back].includes(e.key)) return;
    e.preventDefault();
    const avail = drivers.filter((x) => x.available);
    const i = avail.findIndex((x) => x.id === selected);
    const rtl = document.documentElement.dir === 'rtl';
    let dirn = fwd.includes(e.key) ? 1 : -1;
    if (rtl && (e.key === 'ArrowLeft' || e.key === 'ArrowRight')) dirn = -dirn;
    onPick(avail[(i + dirn + avail.length) % avail.length].id);
    el.querySelector('[aria-checked="true"]')?.focus();
  }

  return {
    el,
    draw(selected) {
      el.replaceChildren(...drivers.map((d) => {
        const checked = d.id === selected;
        return h('button', {
          type: 'button', role: 'radio', 'aria-checked': String(checked), disabled: !d.available,
          tabindex: checked ? '0' : '-1',
          class: 'choice flex min-h-14 items-center gap-2.5 p-2.5 text-start',
          onClick: () => onPick(d.id),
          onKeydown: (e) => onKeydown(e, selected),
        },
        h('span', { class: cls('flex size-8 shrink-0 items-center justify-center rounded-md', checked ? 'bg-accent-fill text-accent-fg' : 'bg-surface-3 text-muted') }, icon(DRIVER_ICON[d.id] || 'database')),
        h('span', { class: 'min-w-0' },
          h('span', { class: 'block truncate text-[13px] font-medium' }, d.label),
          !d.available ? h('span', { class: 'block truncate text-xs text-warning' }, t('login.unavailable')) : null));
      }));
    },
  };
}

/**
 * Read-only checkbox: the user may opt in; a read_only preset or the global config forces it
 * (checked + disabled).
 */
function createReadOnlyOption(initial) {
  let choice = initial;
  const input = h('input', { type: 'checkbox', class: 'checkbox mt-0.5', name: 'read_only', checked: initial });
  input.addEventListener('change', () => { if (!input.disabled) choice = input.checked; });
  const help = h('span', { class: 'help mt-0.5 block' });
  return {
    el: h('label', { class: 'flex cursor-pointer items-start gap-2' }, input,
      h('span', { class: 'min-w-0' }, h('span', { class: 'inline-flex items-center gap-1 font-medium' }, icon('lock', 'size-3.5 text-muted'), t('readonly.loginOption')), help)),
    isChecked: () => input.checked,
    /** What the user chose, whether or not it is forced now. */
    choice: () => choice,
    force(forced) {
      input.disabled = forced;
      input.checked = forced || choice;
      help.textContent = forced ? t('readonly.loginForced') : t('readonly.loginHelp');
    },
  };
}

/** Notice for a link into a connection that isn't open (?next): connect, or use one that is. */
function reconnectNotice(next, serverName, existing) {
  return callout('info', h('div', { class: 'space-y-2' },
    h('div', { class: 'font-medium' }, t('share.reconnect.title')),
    h('p', {}, serverName ? t('share.reconnect.body', { server: serverName }) : t('share.reconnect.bodyGeneric')),
    existing.length ? h('div', { class: 'flex flex-wrap gap-2' }, existing.map((c) => h('a', { class: 'btn btn-sm', href: swapConn(next, c.id) || href.server(c.id) }, icon('plug'), t('share.reconnect.useExisting', { name: c.label || c.id })))) : null,
    existing.length ? h('p', { class: 'text-xs text-muted' }, t('share.reconnect.orConnect')) : null));
}

/** Language and theme menus. */
let offTheme = null;
function pageControls() {
  const langBtn = h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon', title: t('lang.label') }, icon('languages'), h('span', { class: 'sr-only' }, `${t('lang.label')} ${LOCALES.find((l) => l.code === locale())?.name}`));
  bindMenu(langBtn, () => LOCALES.map((l) => ({ label: l.name, lang: l.code, checked: l.code === locale(), onSelect: () => changeLocale(l.code) })), { align: 'end' });
  const themeBtn = h('button', { type: 'button', class: 'btn btn-ghost btn-sm btn-icon', 'aria-label': t('theme.label') }, icon(themeIcon(appStore.get().theme)));
  offTheme?.();
  offTheme = appStore.select('theme', (p) => themeBtn.replaceChildren(icon(themeIcon(p))));
  bindMenu(themeBtn, themeItems, { align: 'end' });
  return h('div', { class: 'ms-auto flex shrink-0 gap-1 self-start' }, langBtn, themeBtn);
}

export default {
  title: () => t('login.title'),

  render(el, ctx) {
    const status = appStore.get().auth || {};
    const settings = status.settings || {};
    const presets = status.presets || [];
    const presetOnly = settings.allow_arbitrary_server === false || settings.only_presets === true;
    const sqliteEnabled = settings.sqlite_enabled !== false;
    const drivers = (status.drivers || [
      { id: 'mysql', label: 'MySQL / MariaDB', available: true },
      { id: 'pgsql', label: 'PostgreSQL', available: true },
      { id: 'sqlite', label: 'SQLite', available: true },
      { id: 'sqlsrv', label: 'SQL Server', available: true },
    ]).filter((d) => d.id !== 'sqlite' || sqliteEnabled);
    const adding = !!ctx.params.add && (status.connections || []).length > 0;
    // Opened from a share link / deep link whose connection isn't open: connect, then continue there.
    const next = sanitizeNext(ctx.params.next);
    const srv = next ? String(ctx.params.srv || '') : '';

    const last = storage.get('login.last', {}) || {};
    // Preset-only login (no free host) still offers a plain SQLite file when SQLite is usable
    // (sqlite_paths configured, not only_presets) and no SQLite preset already provides it.
    const sqliteFree = presetOnly && drivers.some((d) => d.id === 'sqlite' && d.available) && !presets.some((p) => p.driver === 'sqlite');
    const hintPreset = srv ? presets.find((p) => p.id === srv) : null;
    const hintDriver = srv && !hintPreset ? drivers.find((d) => d.id === srv && d.available) : null;
    const state = initialTarget({ drivers, presets, presetOnly, sqliteFree, last, hint: { preset: hintPreset, driver: hintDriver } });

    // ----- fields
    const hostIn = h('input', { class: 'input', name: 'host', autocomplete: 'off', spellcheck: 'false', dir: 'ltr', value: last.host || 'localhost' });
    const portIn = h('input', { class: 'input', name: 'port', inputmode: 'numeric', dir: 'ltr', placeholder: String(DEFAULT_PORTS[state.driver] || ''), value: last.port || '' });
    const userIn = h('input', { class: 'input', name: 'username', autocomplete: 'username', spellcheck: 'false', dir: 'auto', value: last.user || '' });
    const password = createPasswordInput();
    const dbIn = h('input', { class: 'input', name: 'database', spellcheck: 'false', dir: 'auto', placeholder: t('login.databaseOptional') });
    const fileIn = h('input', { class: 'input font-mono', name: 'file', spellcheck: 'false', dir: 'ltr', placeholder: '/var/lib/ldb/app.sqlite', value: last.file || '' });
    const labelIn = h('input', { class: 'input', name: 'label', dir: 'auto', placeholder: t('login.labelPlaceholder') });

    const SQLITE_OPT = '__sqlite';
    const presetSel = presets.length || sqliteFree ? h('select', {
      class: 'select', name: 'preset',
      onChange: () => {
        if (presetSel.value === SQLITE_OPT) { state.preset = ''; state.driver = 'sqlite'; } else { state.preset = presetSel.value; applyPreset(); }
        sync();
      },
    },
    presetOnly ? null : h('option', { value: '' }, t('login.customServer')),
    presets.map((p) => h('option', { value: p.id, selected: p.id === state.preset }, presetLabel(p))),
    sqliteFree ? h('option', { value: SQLITE_OPT, selected: !state.preset && state.driver === 'sqlite' }, t('login.sqliteOption')) : null) : null;

    const driverCards = createDriverCards(drivers, (id) => {
      state.driver = id;
      state.preset = '';
      if (presetSel) presetSel.value = '';
      sync();
    });

    let presetDatabase = ''; // filled in from the chosen preset
    function applyPreset() {
      const p = presets.find((x) => x.id === state.preset);
      if (!p) return;
      state.driver = p.driver;
      hostIn.value = p.host || '';
      portIn.value = p.port ? String(p.port) : '';
      if (p.database || dbIn.value === presetDatabase) dbIn.value = p.database || '';
      presetDatabase = p.database || '';
    }

    const serverRow = h('div', { class: 'grid grid-cols-[1fr_6.5rem] gap-3' }, field(t('login.host'), hostIn), field(t('login.port'), portIn));
    const userRow = field(t('login.user'), userIn);
    const credRows = h('div', { class: 'grid gap-3' },
      userRow,
      password.el);
    const dbRow = field(t('login.database'), dbIn);
    const fileRow = field(t('login.sqliteFile'), fileIn);
    fileRow.appendChild(h('p', { class: 'help' }, t('login.sqliteHelp')));
    const readOnlyOption = createReadOnlyOption(!!last.readOnly);
    const more = h('details', { class: 'group text-[13px]' },
      h('summary', { class: 'cursor-pointer list-none text-muted hover:text-fg [&::-webkit-details-marker]:hidden' },
        h('span', { class: 'inline-flex items-center gap-1' }, icon('chevron-right', 'size-3.5 transition-transform group-open:rotate-90 rtl:group-open:-rotate-90'), t('login.moreOptions'))),
      h('div', { class: 'mt-3 grid gap-3' }, field(t('login.label'), labelIn), readOnlyOption.el));

    const errorBox = h('div', { hidden: true });
    function showError(message) {
      errorBox.replaceChildren(callout('danger', message));
      errorBox.hidden = false;
    }
    /** What went wrong in plain words, with the server's own message below. */
    function loginError(err) {
      if (err.code === 'rate_limited') return t('login.rateLimited');
      if (err.code === 'network') return t('login.networkError');
      const reason = { unreachable: t('login.unreachable'), denied: t('login.denied') }[err.details?.reason];
      return reason ? h('div', {}, h('p', { class: 'font-medium' }, reason), h('p', { class: 'mt-1 break-words font-mono text-xs', dir: 'auto' }, err.message)) : err.message;
    }
    const cardBody = h('div', {});
    const submitBtn = h('button', { type: 'submit', class: 'btn btn-primary h-10 w-full' }, icon('plug'), t('login.connect'));

    function sync() {
      const p = presets.find((x) => x.id === state.preset);
      if (p) state.driver = p.driver;
      driverCards.draw(state.driver);
      const sqlite = state.driver === 'sqlite';
      driverCards.el.hidden = presetOnly;
      if (sqliteFree && presetSel) presetSel.value = state.preset || (state.driver === 'sqlite' ? SQLITE_OPT : '');
      serverRow.hidden = sqlite || presetOnly || !!p;
      // SQLite has no users; the password is the server-wide sqlite_password_hash (if required)
      credRows.hidden = sqlite && settings.sqlite_password === false;
      userRow.hidden = sqlite;
      fileRow.hidden = !sqlite;
      dbRow.hidden = sqlite;
      portIn.placeholder = String(DEFAULT_PORTS[state.driver] || '');
      const forced = settings.read_only === true || !!p?.read_only;
      readOnlyOption.force(forced);
      if (forced) more.open = true;
    }

    /** Parameters of auth.login. */
    function credentials() {
      const params = { driver: state.driver };
      if (state.preset) params.preset = state.preset;
      if (state.driver === 'sqlite') {
        params.file = fileIn.value.trim();
        if (settings.sqlite_password !== false) params.password = password.input.value;
      } else {
        if (!state.preset) {
          params.host = hostIn.value.trim();
          if (portIn.value.trim()) params.port = Number(portIn.value.trim());
        }
        params.user = userIn.value;
        params.password = password.input.value;
        if (dbIn.value.trim()) params.database = dbIn.value.trim();
      }
      if (labelIn.value.trim()) params.label = labelIn.value.trim();
      if (readOnlyOption.isChecked()) params.read_only = true;
      return params;
    }

    const form = h('form', {
      class: 'grid gap-4', novalidate: true,
      onSubmit: async (e) => {
        e.preventDefault();
        errorBox.hidden = true;
        const sqlite = state.driver === 'sqlite';
        const params = credentials();
        submitBtn.disabled = true;
        submitBtn.replaceChildren(icon('loader', 'spin'), t('login.connecting'));
        try {
          const res = await api('auth.login', params, { silentAuth: true });
          storage.set('login.last', { driver: state.driver, preset: state.preset, host: hostIn.value.trim(), port: portIn.value.trim(), user: userIn.value, file: sqlite ? params.file : last.file, readOnly: readOnlyOption.choice() });
          if (res.twofa_required) {
            setAuth(res);
            showCodeStep();
            return;
          }
          finish(res);
        } catch (err) {
          showError(loginError(err));
          password.input.value = '';
          (sqlite ? fileIn : password.input).focus();
        } finally {
          submitBtn.disabled = false;
          submitBtn.replaceChildren(icon('plug'), t('login.connect'));
        }
      },
    },
    presetSel ? field(presetOnly ? t('login.server') : t('login.preset'), presetSel) : null,
    driverCards.el, serverRow, credRows, dbRow, fileRow, more, errorBox, submitBtn);

    function finish(res) {
      setAuth(res);
      const newConn = res.conn ?? res.connections?.[res.connections.length - 1]?.id;
      if (res.twofa_enroll) navigate(withParams(href.security(newConn), { next }));
      else navigate((next && swapConn(next, newConn)) || href.server(newConn));
    }

    function showCodeStep() {
      const step = createCodeStep({
        onVerified: finish,
        onBack: (message) => {
          cardBody.replaceChildren(form);
          if (message) showError(message);
          setTimeout(() => password.input.focus(), 0);
        },
      });
      cardBody.replaceChildren(step.el);
      setTimeout(() => step.focus(), 0);
    }

    let reconnectBox = null;
    if (next) {
      const serverName = hintPreset ? presetLabel(hintPreset) : hintDriver?.label || null;
      reconnectBox = reconnectNotice(next, serverName, (status.connections || []).filter((c) => srv && serverHint(c) === srv));
    }

    el.className = 'view min-h-dvh overflow-auto bg-bg';
    el.replaceChildren(
      h('main', { class: 'mx-auto flex min-h-dvh w-full max-w-[440px] flex-col justify-center gap-4 px-3 py-8 pt-[max(2rem,env(safe-area-inset-top))]' },
        h('div', { class: 'flex items-center gap-3.5' },
          logo('size-[56px]'),
          h('div', { class: 'min-w-0' },
            h('h1', { class: 'text-[17px] font-semibold leading-6' }, adding ? t('login.addTitle') : t('login.heading')),
            h('p', { class: 'mt-0.5 text-[13px] text-muted' }, t('login.subtitle'))),
          pageControls()),
        h('div', { class: 'card p-5 sm:p-6' },
          adding ? h('a', { href: href.server(status.connections[0].id), class: 'mb-4 inline-flex items-center gap-1 text-[13px] text-muted hover:text-fg' }, icon('arrow-left', 'size-3.5'), t('common.back')) : null,
          reconnectBox ? h('div', { class: 'mb-4' }, reconnectBox) : null,
          cardBody),
        h('p', { class: 'text-center text-xs text-subtle' }, status.version ? `LDB ${status.version}` : 'LDB')),
    );
    if (state.preset) applyPreset();
    sync();
    if (status.twofa_pending && (!status.authenticated || adding)) { showCodeStep(); return; }
    cardBody.replaceChildren(form);
    const focusTarget = state.driver === 'sqlite' ? fileIn : (userIn.value ? password.input : (serverRow.hidden ? userIn : hostIn));
    setTimeout(() => focusTarget.focus(), 0);
  },

  destroy() { offTheme?.(); },
};
