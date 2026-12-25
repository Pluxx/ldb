/**
 * Account security (#/c/{conn}/security): two-factor authentication for the database login
 * behind the connection — set up (QR code + manual key, confirm with a code, recovery codes
 * shown once), regenerate recovery codes and disable (both need a current code).
 * When the `twofa_required` policy forces enrollment the app renders this view without the
 * shell (app.js) and the server refuses every other action until setup is complete.
 */
import { h, downloadText } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { logo } from '../ui/logo.js';
import { openModal } from '../ui/modal.js';
import { copyWithToast, toast, toastError, announce } from '../ui/toast.js';
import { skeleton, errorState, callout } from '../ui/feedback.js';
import { qrSvg } from '../ui/qr.js';
import { t, plural } from '../i18n/index.js';
import { api } from '../api.js';
import { appStore } from '../store.js';
import { setAuth, logout } from '../session.js';
import { href, navigate } from '../router.js';
import { swapConn } from '../share.js';
import { codeField, codeErrorMessage } from './_twofa-code.js';

/** "ABCD EFGH …" for reading the key aloud / typing it into an app. */
const groupKey = (s) => s.replace(/(.{4})/g, '$1 ').trim();

/** Header for enforced enrollment, where the app shell is missing. */
const standaloneHeader = () => h('header', { class: 'flex h-14 shrink-0 items-center gap-2.5 border-b border-border bg-surface px-3 pt-[env(safe-area-inset-top)]' },
  logo('size-[28px]'),
  h('span', { class: 'font-semibold' }, 'LDB'),
  h('div', { class: 'flex-1' }),
  h('button', { type: 'button', class: 'btn btn-ghost btn-sm', onClick: () => logout().catch(toastError) }, icon('log-out'), t('topbar.logout')));

const card = (id, title, ...body) => h('section', { class: 'card space-y-3 p-4 sm:p-5', 'aria-labelledby': id },
  h('h2', { id, class: 'text-[15px] font-semibold' }, title), ...body);

/**
 * Set up 2FA: QR code + manual key, then confirm with a code.
 * @param {string|number} conn
 * @param {HTMLElement} area  replaced by the steps
 * @param {HTMLButtonElement} startBtn
 * @param {{onEnabled: (recoveryCodes: string[]) => void, onExpired: () => void}} o  onExpired: the secret is no longer valid
 */
async function startEnrollment(conn, area, startBtn, { onEnabled, onExpired }) {
  startBtn.disabled = true;
  let data;
  try {
    data = await api('twofa.enrollStart', { conn });
  } catch (e) {
    startBtn.disabled = false;
    toastError(e);
    return;
  }
  let qr = null;
  try {
    qr = h('div', { class: 'mx-auto w-full max-w-[240px] rounded-lg bg-white p-2 sm:mx-0' }, qrSvg(data.uri, { label: t('twofa.qrLabel', { account: data.account }) }));
  } catch { /* the account name is too long for the code: the key below does the same */ }
  const keyText = h('code', { class: 'block select-all break-words rounded-md bg-surface-2 px-2.5 py-1.5 font-mono text-[13px]', dir: 'ltr' }, groupKey(data.secret));
  const copyBtn = h('button', { type: 'button', class: 'btn btn-sm', onClick: () => copyWithToast(data.secret) }, icon('copy'), t('twofa.copySecret'));
  const confirm = enrollConfirmForm(conn, { onEnabled, onExpired });
  const step = (n, title, ...body) => h('li', { class: 'space-y-2' },
    h('h3', { class: 'flex items-center gap-2 text-[14px] font-medium' },
      h('span', { class: 'flex size-6 shrink-0 items-center justify-center rounded-md bg-accent-soft text-xs font-semibold', 'aria-hidden': 'true' }, String(n)), title),
    ...body);
  area.replaceChildren(h('ol', { class: 'space-y-5' },
    step(1, t('twofa.step1'), h('div', { class: 'flex flex-col gap-4 sm:flex-row sm:items-start' }, qr,
      h('div', { class: 'min-w-0 flex-1 space-y-2' }, h('p', { class: 'text-[13px] text-muted' }, t('twofa.manual')), keyText, copyBtn))),
    step(2, t('twofa.step2'), confirm.el)));
  announce(t('twofa.step1'));
  confirm.focus();
}

/** Code form that activates 2FA. */
function enrollConfirmForm(conn, { onEnabled, onExpired }) {
  const field = codeField({ onComplete: () => form.requestSubmit() });
  const submit = h('button', { type: 'submit', class: 'btn btn-primary' }, icon('check'), t('twofa.activate'));
  let busy = false;
  const form = h('form', {
    class: 'space-y-3', novalidate: true,
    onSubmit: async (e) => {
      e.preventDefault();
      if (busy) return;
      const p = field.params();
      if (!p) { field.error(t('twofa.invalid')); field.focus(); return; }
      busy = true;
      submit.disabled = true;
      try {
        const res = await api('twofa.enrollConfirm', { conn, code: p.code });
        // Connection flags changed (twofa_enroll cleared): refresh the auth state.
        setAuth(await api('auth.status').catch(() => appStore.get().auth));
        toast.success(t('twofa.enabledToast'));
        onEnabled(res.recovery_codes);
      } catch (err) {
        if (err.code === 'twofa_expired') { toast.error(t('twofa.setupExpired')); onExpired(); return; }
        field.clear();
        field.error(codeErrorMessage(err));
        field.focus();
      } finally {
        busy = false;
        submit.disabled = false;
      }
    },
  }, field.el, submit);
  return { el: form, focus: () => field.focus() };
}

/** Recovery codes, shown once: copy or download them, then onDone. */
function showRecoveryCodes(account, codes, onDone) {
  const list = h('ol', { class: 'grid grid-cols-2 gap-x-6 gap-y-1 rounded-lg bg-surface-2 p-3 font-mono text-[14px]', dir: 'ltr' },
    codes.map((c) => h('li', {}, c)));
  const text = `${t('twofa.recovery.fileHeader', { account })}\n\n${codes.join('\n')}\n`;
  const doneBtn = h('button', { type: 'button', class: 'btn btn-primary', onClick: () => m.close(true) }, icon('check'), t('twofa.recovery.done'));
  const m = openModal({
    title: t('twofa.recovery.title'),
    description: t('twofa.recovery.intro'),
    dismissible: false,
    body: [list],
    actions: [
      h('button', { type: 'button', class: 'btn', onClick: () => copyWithToast(codes.join('\n')) }, icon('copy'), t('twofa.recovery.copy')),
      h('button', { type: 'button', class: 'btn', onClick: () => downloadText(`ldb-recovery-codes-${String(account).replace(/[^\w.@-]+/g, '_')}.txt`, text) }, icon('download'), t('twofa.recovery.download')),
      doneBtn,
    ],
    initialFocus: doneBtn,
  });
  m.closed.then(() => onDone());
}

/**
 * Ask for a current code (or recovery code) and run an action with it.
 * @returns {Promise<any>} the action's answer, null when cancelled
 */
function confirmWithCode(conn, { title, action, danger = false }) {
  return new Promise((resolve) => {
    let request = null;
    const field = codeField({ recovery: true, autoSubmit: false });
    const okBtn = h('button', { type: 'submit', form: 'twofa-confirm', class: `btn ${danger ? 'btn-danger' : 'btn-primary'}` }, t('common.confirm'));
    const form = h('form', {
      id: 'twofa-confirm', novalidate: true,
      onSubmit: async (e) => {
        e.preventDefault();
        const p = field.params();
        if (!p) { field.error(t('twofa.invalid')); field.focus(); return; }
        okBtn.disabled = true;
        try {
          request = api(action, { conn, ...p });
          await request;
          m.close(true);
        } catch (err) {
          field.clear();
          field.error(codeErrorMessage(err));
          field.focus();
        } finally {
          okBtn.disabled = false;
        }
      },
    }, field.el);
    const m = openModal({
      title,
      description: t('twofa.confirmBody'),
      size: 'sm',
      body: [form],
      actions: [h('button', { type: 'button', class: 'btn', onClick: () => m.close() }, t('common.cancel')), okBtn],
      initialFocus: field.input,
    });
    // Closed while the server is at work: it may have changed something, e.g. made new recovery codes.
    m.closed.then(async () => resolve(await request?.catch(() => null) ?? null));
  });
}

export default {
  title: () => t('twofa.title'),

  async render(el, ctx) {
    const { conn } = ctx;
    const standalone = !el.closest('#main'); // enforced enrollment: no shell around us
    const content = h('div', { class: 'mx-auto w-full max-w-2xl space-y-4 p-4 sm:p-6' }, skeleton({ rows: 5 }));
    const scroller = h('div', { class: 'min-h-0 flex-1 overflow-auto' }, content);
    if (standalone) {
      el.className = 'view flex min-h-dvh flex-col bg-bg';
      el.replaceChildren(standaloneHeader(), scroller);
    } else {
      el.replaceChildren(scroller);
    }
    const rerender = () => this.render(el, ctx);

    let st;
    try {
      st = await api('twofa.status', { conn });
    } catch (e) {
      content.replaceChildren(errorState(e, { onRetry: rerender }));
      return;
    }

    const badge = st.enabled
      ? h('span', { class: 'badge badge-success' }, icon('shield-check'), t('twofa.status.enabled'))
      : h('span', { class: 'badge' }, t('twofa.status.disabled'));

    const head = h('div', { class: 'space-y-1' },
      h('h1', { class: 'page-title flex flex-wrap items-center gap-2.5' }, icon('shield-check', 'size-5 text-muted'), t('twofa.heading'), badge),
      h('p', { class: 'text-[13px] text-muted' }, t('twofa.intro')),
      h('p', { class: 'text-[13px]' }, t('twofa.account', { account: st.account }), st.required ? h('span', { class: 'ms-2 text-muted' }, `· ${t('twofa.status.required')}`) : null));

    const parts = [head];
    if (st.enroll_required) parts.push(callout('warning', t('twofa.enrollRequired')));
    if (!st.available) parts.push(callout('warning', t('twofa.unavailable')));
    else if (!st.enabled) parts.push(setupCard());
    else parts.push(recoveryCard(), disableCard());
    parts.push(h('p', { class: 'text-xs text-muted' }, t('twofa.lostDevice')));
    content.replaceChildren(...parts);

    function setupCard() {
      const startBtn = h('button', { type: 'button', class: 'btn btn-primary' }, icon('key-round'), t('twofa.enable'));
      const area = h('div', {}, startBtn);
      startBtn.addEventListener('click', () => startEnrollment(conn, area, startBtn, {
        onEnabled: (codes) => showRecoveryCodes(st.account, codes, () => (st.enroll_required ? navigate(swapConn(ctx.params.next, conn) || href.server(conn)) : rerender())),
        onExpired: rerender,
      }));
      if (st.enroll_required) setTimeout(() => startBtn.click(), 0);
      return card('twofa-setup', t('twofa.enable'), area);
    }

    function recoveryCard() {
      const regenBtn = h('button', { type: 'button', class: 'btn', onClick: async () => {
        const res = await confirmWithCode(conn, { title: t('twofa.recovery.regenerate'), action: 'twofa.recoveryRegenerate' });
        if (res) showRecoveryCodes(st.account, res.recovery_codes, rerender);
      } }, icon('refresh'), t('twofa.recovery.regenerate'));
      return card('twofa-recovery', t('twofa.recovery.title'),
        h('p', { class: 'text-[13px] text-muted' }, plural('twofa.recovery.remaining', st.recovery_remaining ?? 0)),
        h('div', { class: 'flex flex-wrap items-center gap-3' }, regenBtn, h('span', { class: 'help mt-0' }, t('twofa.recovery.regenerateHelp'))));
    }

    function disableCard() {
      const disableBtn = h('button', { type: 'button', class: 'btn btn-danger', disabled: !!st.required, onClick: async () => {
        const res = await confirmWithCode(conn, { title: t('twofa.disable'), action: 'twofa.disable', danger: true });
        if (res) { toast.success(t('twofa.disabledToast')); rerender(); }
      } }, icon('x'), t('twofa.disable'));
      return card('twofa-disable', t('twofa.disable'), st.required ? h('p', { class: 'text-[13px] text-muted' }, t('twofa.disableBlocked')) : null, h('div', {}, disableBtn));
    }
  },
};
