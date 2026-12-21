/**
 * Runs once before the browser tests: checks that the app answers and the presets can log in,
 * and drops test databases (ldb_e2e_…) left behind by aborted runs more than an hour ago.
 */
import { BASE_URL, LdbApi } from './fixtures.mjs';

const STALE_SECONDS = 3600;

export default async function globalSetup() {
  let api;
  try {
    api = await LdbApi.open('mariadb');
  } catch (e) {
    throw new Error(`LDB is not reachable at ${BASE_URL} or the "mariadb" preset cannot log in (start it with "ddev start", `
      + `or set LDB_E2E_BASE_URL for the docker compose stack): ${e.message}`);
  }
  try {
    const now = Math.floor(Date.now() / 1000);
    for (const name of await api.listDatabases()) {
      const m = /^ldb_e2e_([0-9a-z]+)_[0-9a-z]+$/.exec(name);
      if (m && now - parseInt(m[1], 36) > STALE_SECONDS) await api.dropDatabase(name).catch(() => {});
    }
  } finally {
    await api.close();
  }
}
