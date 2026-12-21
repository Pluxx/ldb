/**
 * Cancelling a running query (sql.cancel), shared by the SQL editor, the browse tab and the
 * column profile: the request that runs the query carries a random run id, a second request
 * asks the server to interrupt it.
 * @module views/_run-cancel
 */
import { api } from '../api.js';

const ATTEMPTS = 6;
const RETRY_MS = 400;

/** Random token for the `run_id` parameter (server accepts [A-Za-z0-9_-]{8,64}). */
export function newRunId() {
  const b = new Uint8Array(16);
  crypto.getRandomValues(b);
  return Array.from(b, (x) => x.toString(16).padStart(2, '0')).join('');
}

/**
 * Ask the server to interrupt a run; retried while the run is not registered yet.
 * @param {string|number} conn
 * @param {string} runId
 * @param {() => boolean} isCurrent  false once the run has ended (stops retrying)
 * @returns {Promise<boolean>} true: interrupted, the running request now ends with "cancelled";
 *   false: refused by the engine (privileges), never found, or ended meanwhile
 */
export async function cancelRun(conn, runId, isCurrent) {
  for (let attempt = 0; attempt < ATTEMPTS && isCurrent(); attempt++) {
    const res = await api('sql.cancel', { conn, run_id: runId });
    if (res?.cancelled) return true;
    if (res?.found) return false;
    await new Promise((r) => setTimeout(r, RETRY_MS));
  }
  return false;
}
