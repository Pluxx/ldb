/**
 * Second login step: two-factor code (TOTP or recovery code) after correct credentials.
 * @module views/_login-code-step
 */
import { h } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { t } from '../i18n/index.js';
import { api } from '../api.js';
import { codeField, codeErrorMessage } from './_twofa-code.js';

/**
 * @param {object} o
 * @param {(res: object) => void} o.onVerified  auth.verify2fa answer
 * @param {(message?: string) => void} o.onBack  back to the credentials (message: why)
 * @returns {{el: HTMLElement, focus: () => void}}
 */
export function createCodeStep({ onVerified, onBack }) {
  const intro = h('p', { class: 'text-[13px] text-muted' });
  const code = codeField({ recovery: true, onComplete: () => stepForm.requestSubmit() });
  const verifyBtn = h('button', { type: 'submit', class: 'btn btn-primary h-10 w-full' }, icon('shield-check'), t('twofa.verify'));
  const syncIntro = () => { intro.textContent = code.isRecovery() ? t('twofa.login.bodyRecovery') : t('twofa.login.body'); };
  code.el.querySelector('button')?.addEventListener('click', syncIntro);
  syncIntro();
  let busy = false;
  const stepForm = h('form', {
    class: 'grid gap-4', novalidate: true, 'aria-labelledby': 'twofa-step-title',
    onSubmit: async (e) => {
      e.preventDefault();
      if (busy) return;
      const params = code.params();
      if (!params) { code.error(t('twofa.invalid')); code.focus(); return; }
      busy = true;
      verifyBtn.disabled = true;
      verifyBtn.replaceChildren(icon('loader', 'spin'), t('twofa.verifying'));
      try {
        onVerified(await api('auth.verify2fa', params, { silentAuth: true }));
      } catch (err) {
        if (err.code === 'twofa_expired') { onBack(codeErrorMessage(err)); return; }
        code.clear();
        code.error(codeErrorMessage(err));
        code.focus();
      } finally {
        busy = false;
        verifyBtn.disabled = false;
        verifyBtn.replaceChildren(icon('shield-check'), t('twofa.verify'));
      }
    },
  },
  h('div', { class: 'flex items-start gap-3' },
    h('span', { class: 'flex size-9 shrink-0 items-center justify-center rounded-lg bg-accent-soft text-accent' }, icon('shield-check', 'size-5')),
    h('div', { class: 'min-w-0' }, h('h2', { id: 'twofa-step-title', class: 'text-[15px] font-semibold' }, t('twofa.heading')), intro)),
  code.el, verifyBtn,
  h('button', { type: 'button', class: 'inline-flex items-center justify-center gap-1 text-[13px] text-muted hover:text-fg', onClick: () => onBack() }, icon('arrow-left', 'size-3.5'), t('twofa.login.back')));
  return { el: stepForm, focus: () => code.focus() };
}
