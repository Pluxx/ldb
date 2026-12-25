/**
 * The running query of the SQL editor (one at a time per view): the Run button, which turns into
 * Stop, and cancelling through sql.cancel.
 * @module views/_sql-run
 */
import { h, setChildren, isMac } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { toast, toastError, announce } from '../ui/toast.js';
import { t } from '../i18n/index.js';
import { newRunId, cancelRun } from './_run-cancel.js';

/**
 * @param {object} o
 * @param {string|number} o.conn
 * @param {boolean} o.canCancel
 * @param {ReturnType<typeof import('./_sql-results.js').createResultsPane>} o.results
 * @param {() => void} o.onRun  Run was clicked
 * @param {() => boolean} o.hasSelection  Run takes the selection, else the whole script
 */
export function createRunControl({ conn, canCancel, results, onRun, hasSelection }) {
  /** @type {null|{tabId: string, runId: string, started: number, stopping: boolean}} */
  let current = null;
  const mod = isMac() ? '⌘' : 'Ctrl';
  const label = h('span', {});
  const keys = h('kbd', { class: 'kbd tb-label tb-label-low hidden lg:inline-flex', 'aria-hidden': 'true' }); // announced through aria-keyshortcuts
  const idle = [icon('play'), label, keys];
  const button = h('button', { type: 'button', onClick: () => (current ? stop() : onRun()) });

  /** The button says what it will run, with the shortcut that does the same. */
  function showScope() {
    if (current) return;
    const selection = hasSelection();
    const text = t(selection ? 'sql.runSelection' : 'sql.runAll');
    if (label.textContent === text) return;
    label.textContent = text;
    keys.textContent = selection ? `${mod}↵` : `${mod}⇧↵`;
    button.setAttribute('aria-keyshortcuts', `${isMac() ? 'Meta' : 'Control'}+${selection ? '' : 'Shift+'}Enter`);
  }

  function update() {
    if (!current) {
      button.className = 'btn btn-primary btn-sm';
      button.disabled = false;
      button.title = t('sql.runTitle', { one: `${mod}+Enter`, all: `${mod}+Shift+Enter` });
      label.textContent = '';
      showScope();
      setChildren(button, ...idle);
      return;
    }
    if (!canCancel) {
      button.disabled = true;
      setChildren(button, icon('loader', 'spin'), h('span', {}, t('sql.running')));
      return;
    }
    const { stopping } = current;
    button.className = 'btn btn-danger btn-sm';
    button.disabled = stopping;
    button.title = `${t('sql.stopHint')} (Esc)`;
    button.setAttribute('aria-keyshortcuts', 'Escape');
    setChildren(button, icon(stopping ? 'loader' : 'square', stopping ? 'spin' : undefined), h('span', {}, stopping ? t('sql.stopping') : t('sql.stop')));
    results.updateRunning(current);
  }

  function setStopping(run, stopping) {
    run.stopping = stopping;
    update();
  }

  /** Ask the server to interrupt the running query. */
  async function stop() {
    const run = current;
    if (!run || run.stopping || !canCancel) return;
    setStopping(run, true);
    try {
      if (await cancelRun(conn, run.runId, () => current === run)) return; // the running request now ends with "cancelled"
      if (current !== run) return;
      toast.error(t('sql.cancelFailed'));
    } catch (e) {
      if (current === run) toastError(e);
    }
    setStopping(run, false);
  }

  update();
  return {
    button,
    stop,
    showScope,
    isRunning: () => !!current,
    /** @param {string} tabId  editor tab the run belongs to */
    begin(tabId) {
      current = { tabId, runId: newRunId(), started: performance.now(), stopping: false };
      results.showRunning(current);
      update();
      announce(t('sql.running'));
      return current;
    },
    end() {
      current = null;
      results.endRunning();
      update();
    },
  };
}
