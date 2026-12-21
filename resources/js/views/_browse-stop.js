/**
 * Stop button in the loading overlay of the browse grid: cancels the page query and the count
 * through sql.cancel, using the run id sent with the load.
 * @module views/_browse-stop
 */
import { h, setChildren } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { toast, toastError } from '../ui/toast.js';
import { t } from '../i18n/index.js';
import { newRunId, cancelRun } from './_run-cancel.js';

const SHOW_AFTER_MS = 400; // quick loads don't flash the button

/** @param {string|number} conn */
export function createLoadStop(conn) {
  /** @type {null|{runId: string, stopping: boolean, ctrl: AbortController}} */
  let run = null;
  let showTimer = null;
  const button = h('button', { type: 'button', class: 'btn btn-sm pointer-events-auto', title: t('browse.stopHint'), onClick: () => stop() });

  function draw(stopping) {
    button.disabled = stopping;
    setChildren(button, stopping ? icon('loader', 'spin') : icon('square'), h('span', {}, stopping ? t('sql.stopping') : t('sql.stop')));
  }

  async function stop() {
    const current = run;
    if (!current || current.stopping) return;
    current.stopping = true;
    draw(true);
    let cancelled = false;
    try {
      cancelled = await cancelRun(conn, current.runId, () => run === current);
    } catch (e) {
      if (run === current) toastError(e);
    }
    if (cancelled || run !== current) return;
    // the server could not stop it: at least free the view (the query may run on)
    toast.warning(t('sql.cancelFailed'));
    current.ctrl.abort();
  }

  /** No load to stop (finished, not cancellable, or the view is gone). */
  function end() {
    clearTimeout(showTimer);
    run = null;
  }

  return {
    button,
    /**
     * A load starts.
     * @param {AbortController} ctrl  aborted when the server can't stop the query
     * @returns {string} run id to send along
     */
    begin(ctrl) {
      end();
      run = { runId: newRunId(), stopping: false, ctrl };
      button.hidden = true;
      draw(false);
      showTimer = setTimeout(() => { button.hidden = false; }, SHOW_AFTER_MS);
      return run.runId;
    },
    end,
  };
}
