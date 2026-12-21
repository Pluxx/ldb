/**
 * Kill a server process / connection after confirmation (process list, server monitor).
 * @module views/_kill-process
 */
import { confirmDialog } from '../ui/modal.js';
import { toast, toastError } from '../ui/toast.js';
import { t } from '../i18n/index.js';
import { api } from '../api.js';

/** @returns {Promise<boolean>} true when killed; errors are shown as a toast */
export async function killProcess(conn, driver, id) {
  const ok = await confirmDialog({
    title: t('admin.proc.killTitle', { id }), message: t('admin.proc.killMessage'), danger: true, confirmLabel: t('admin.proc.kill'),
    sql: driver === 'pgsql' ? `SELECT pg_terminate_backend(${Number(id)});` : `KILL ${Number(id)};`,
  });
  if (!ok) return false;
  try {
    await api('server.kill', { conn, id: String(id) });
    toast.success(t('admin.proc.killed', { id }));
    return true;
  } catch (e) { toastError(e); return false; }
}
