/**
 * Toast notifications (aria-live region, bottom-end corner, safe-area aware). Bottom bars marked
 * `data-toast-avoid` (browse pager, pending-changes bars, dialog-less footers) are kept clear: the
 * stack is lifted above them while toasts are open.
 * @module ui/toast
 */
import { h, copyText, leave, topLayer } from './dom.js';
import { icon } from './icons.js';
import { glide } from './motion.js';
import { t } from '../i18n/index.js';

let region = null;

/**
 * Announce a message to screen readers through a persistent, visually hidden live region
 * (regions that exist before the text changes are announced reliably; freshly inserted ones are not).
 * An open dialog has its own: the rest of the page is hidden from screen readers.
 * @param {string} message
 * @param {{assertive?: boolean}} [opts]  assertive for errors
 */
export function announce(message, opts = {}) {
  const k = opts.assertive ? 'assertive' : 'polite';
  const host = topLayer();
  let el = host.querySelector(`:scope > [data-announce="${k}"]`);
  if (!el) {
    el = h('div', { class: 'sr-only', 'data-announce': k, 'aria-live': k, 'aria-atomic': 'true', role: opts.assertive ? 'alert' : 'status' });
    host.appendChild(el);
  }
  el.textContent = '';
  // next frame: an identical repeated message still counts as a change
  setTimeout(() => {
    if (host === topLayer()) el.textContent = message;
    else announce(message, opts); // the dialog was closed (or opened) meanwhile
  }, 60);
}

function ensureRegion() {
  if (region) {
    moveRegion();
    return region;
  }
  region = h('div', {
    class: 'pointer-events-none fixed inset-x-0 bottom-0 z-[100] flex flex-col items-center gap-2 p-4 sm:items-end pb-[max(1rem,env(safe-area-inset-bottom))]',
    role: 'region',
    'aria-label': t('toast.region'),
  });
  moveRegion();
  document.addEventListener('close', moveRegion, true); // before a closed dialog is removed
  return region;
}

/** Toasts can only be seen and used in the dialog on top. */
function moveRegion() {
  const host = topLayer();
  if (region.parentElement !== host) host.appendChild(region);
}

/** Lift the stack above visible bottom bars (`data-toast-avoid`) so toasts do not cover their buttons. */
function placeRegion(r) {
  const vh = window.innerHeight;
  let top = vh;
  document.querySelectorAll('[data-toast-avoid]').forEach((el) => {
    const rc = el.getBoundingClientRect();
    if (rc.height > 0 && rc.top > vh / 2 && rc.top < top) top = rc.top;
  });
  r.style.bottom = `${Math.max(0, Math.round(vh - top))}px`;
}

let placing = null;
/** Keep the stack clear of bars that appear while toasts are open, e.g. on the next page. */
function keepPlaced(r) {
  placing ??= setInterval(() => {
    if (r.childElementCount && r.isConnected) placeRegion(r);
    else { clearInterval(placing); placing = null; }
  }, 250);
}

/** Errors and toasts with an action stay until closed (WCAG 2.2.1), so the stack is limited. */
const MAX_TOASTS = 4;

const TYPES = {
  success: { icon: 'circle-check', cls: 'text-success' },
  error: { icon: 'circle-alert', cls: 'text-danger' },
  warning: { icon: 'warning', cls: 'text-warning' },
  info: { icon: 'info', cls: 'text-info' },
};

/**
 * Show a toast.
 * @param {string} message
 * @param {{type?: 'success'|'error'|'warning'|'info', detail?: string, timeout?: number,
 *   action?: {label: string, onClick: () => void}}} [opts]
 * @returns {{close: () => void}}
 */
export function toast(message, opts = {}) {
  const type = opts.type || 'info';
  const conf = TYPES[type] || TYPES.info;
  const timeout = opts.timeout ?? (type === 'error' || opts.action ? 0 : 6000);
  let timer = null;

  const close = () => {
    clearTimeout(timer);
    if (!el.isConnected || el.inert) return;
    const { offsetLeft: left, offsetTop: top, offsetWidth: width } = el;
    glide(region, () => {
      Object.assign(el.style, { position: 'absolute', left: `${left}px`, top: `${top}px`, width: `${width}px` });
      leave(el);
    });
  };
  const el = h('div', {
    class: 'toast popover pointer-events-auto flex w-full max-w-sm items-start gap-2.5 p-3 text-[13px]',
    'data-testid': 'toast', 'data-type': type, // test hooks (E2E)
    onMouseenter: () => clearTimeout(timer),
    onMouseleave: () => arm(),
    onFocusin: () => clearTimeout(timer),
    onFocusout: () => arm(),
  },
  icon(conf.icon, `mt-0.5 ${conf.cls}`),
  h('div', { class: 'min-w-0 flex-1' },
    h('div', { class: 'font-medium break-words' }, message),
    opts.detail ? h('div', { class: 'mt-0.5 break-words font-mono text-xs text-muted line-clamp-4', dir: 'auto' }, opts.detail) : null,
    opts.action ? h('button', { class: 'link mt-1.5 min-h-[24px] text-[13px]', onClick: () => { opts.action.onClick(); close(); } }, opts.action.label) : null),
  h('button', { class: 'btn btn-ghost btn-sm btn-icon -m-1', 'aria-label': t('common.close'), onClick: close }, icon('x')));

  function arm() {
    clearTimeout(timer);
    if (timeout > 0) timer = setTimeout(close, timeout);
  }
  const r = ensureRegion();
  glide(r, () => {
    placeRegion(r);
    while (r.childElementCount >= MAX_TOASTS) r.firstElementChild.remove();
    r.appendChild(el);
  });
  keepPlaced(r);
  announce(opts.detail ? `${message}. ${opts.detail}` : message, { assertive: type === 'error' });
  arm();
  return { close };
}

toast.success = (msg, opts) => toast(msg, { ...opts, type: 'success' });
toast.error = (msg, opts) => toast(msg, { ...opts, type: 'error' });
toast.warning = (msg, opts) => toast(msg, { ...opts, type: 'warning' });
toast.info = (msg, opts) => toast(msg, { ...opts, type: 'info' });

/** Copy text to the clipboard and say whether it worked. */
export async function copyWithToast(text) {
  if (await copyText(text)) toast.success(t('common.copied'));
  else toast.error(t('grid.copyFailed'));
}

/**
 * Show an error toast for any thrown value (ApiError aware: shows the failing SQL as detail).
 * @param {any} err
 * @param {string} [prefix]  translated context, e.g. t('browse.error.save')
 */
export function toastError(err, prefix) {
  if (err && ['aborted', 'auth_required'].includes(err.code)) return; // stopped on purpose; app.js asks to log in again
  if (err && err.code === 'read_only') {
    // Server-side read-only enforcement (route flag / SQL statement filter).
    toast.error(t('readonly.error'), { detail: err.message && err.message !== 'This connection is read-only' ? err.message : undefined });
    return;
  }
  const msg = err?.message || String(err);
  toast.error(prefix ? `${prefix}: ${msg}` : msg, { detail: err?.sql || undefined });
}
