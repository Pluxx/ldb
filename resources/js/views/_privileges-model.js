/**
 * State of one account in the privileges editor: what the server reported (`orig`), what the user
 * staged (`want`), and the difference as the PrivilegeChanges of server.privilegesPlan / -Apply.
 * @module views/_privileges-model
 */
import { t } from '../i18n/index.js';
import { api } from '../api.js';

/** Privileges with a translated description (privs.desc.<slug>); others use the server's text. */
const DESCRIBED = new Set(['select', 'insert', 'update', 'delete', 'file', 'create', 'alter', 'index', 'drop', 'create_temporary_tables',
  'show_view', 'create_routine', 'alter_routine', 'execute', 'create_view', 'event', 'trigger', 'create_tablespace', 'grant_option',
  'super', 'process', 'reload', 'shutdown', 'show_databases', 'lock_tables', 'references', 'replication_client', 'replication_slave',
  'create_user', 'create_role', 'drop_role', 'delete_history', 'connect', 'temporary', 'usage', 'truncate', 'maintain', 'control',
  'view_definition', 'take_ownership']);

export const slug = (p) => String(p).toLowerCase().replace(/[^a-z0-9]+/g, '_');

/** Key of an object with privileges. */
export const objKey = (level, ...path) => JSON.stringify([level, ...path]);
// MySQL database-level grants are patterns: a wildcard pattern ('p') is a different target than the literal name
export const dbKey = (db, pattern) => (pattern ? objKey('database', db, null, null, 'p') : objKey('database', db));
export const roleKey = (r) => JSON.stringify([r.name, r.host ?? null]);
export const parseRoleKey = (k) => { const [name, host] = JSON.parse(k); return host === null ? { name } : { name, host }; };

export const roleLabel = (r) => (r.host === undefined || r.host === null ? r.name : `${r.name}@${r.host}`);
export const attrLabel = (k) => t(`privs.attr.${k}`);

/** Privilege map of an object row: name → 'G' (granted) or 'D' (denied). */
function mapPrivs(row) {
  const m = new Map();
  (row.privileges || []).forEach((p) => m.set(String(p).toUpperCase(), 'G'));
  (row.denied || []).forEach((p) => m.set(String(p).toUpperCase(), 'D'));
  return m;
}

const mapOfSets = (m) => new Map([...m].map(([k, v]) => [k, new Set(v)]));

function diffSet(a, b) {
  return { add: [...b].filter((x) => !a.has(x)), remove: [...a].filter((x) => !b.has(x)) };
}
const isEmpty = (d) => !d.add.length && !d.remove.length && !d.deny?.length;

export class PrivilegeModel {
  /**
   * @param {string} conn
   * @param {{user: string, host: string|null}} account
   */
  constructor(conn, account) {
    this.conn = conn;
    this.account = account;
    /** @type {object|null} PrivilegeState of the server */
    this.state = null;
    this.features = {};
    /** Database selected for object-level privileges. */
    this.db = null;
    this.orig = { global: new Set(), objs: new Map(), roles: new Set(), defaults: new Set(), dbRoles: new Map(), account: {}, attrs: {} };
    this.want = null;
    /** Databases in which a user is to be created for the login (SQL Server). */
    this.createDbUser = new Set();
    /** States as read per database; grants and default privileges are only those of that database. */
    this.dbStates = new Map();
    /** Object keys of sequences: they have their own GRANT syntax and privileges. */
    this.sequences = new Set();
    this.objCache = new Map();
  }

  /** State as read for the selected database. */
  get dbState() { return this.dbStates.get(this.db) || this.state; }

  /** Request parameters identifying the account. */
  target() {
    return { conn: this.conn, user: this.account.user, host: this.account.host ?? undefined };
  }

  fetchState() {
    return api('server.privileges', { ...this.target(), db: this.db || undefined });
  }

  /** Take over a freshly loaded state; drops staged changes. */
  init(st) {
    this.state = st;
    this.features = st.features || {};
    const { orig } = this;
    orig.global = new Set((st.global || []).map((p) => p.toUpperCase()));
    orig.objs = new Map();
    orig.dbRoles = new Map();
    this.dbStates.clear();
    this.mergeObjects(st, true);
    orig.roles = new Set((st.roles?.granted || []).map(roleKey));
    orig.defaults = new Set((st.roles?.default || []).map(roleKey));
    const a = st.account || {};
    orig.account = {
      locked: !!a.locked, require_ssl: a.require_ssl || 'NONE', expire: 'keep', expire_days: '',
      limits: { ...(a.limits || {}) },
    };
    orig.attrs = { ...(a.attributes || {}) };
    if (orig.attrs.valid_until === null || orig.attrs.valid_until === undefined) orig.attrs.valid_until = '';
    this.reset();
    this.db = this.db || st.current_database || null;
  }

  /** Drop all staged changes. */
  reset() {
    const { orig } = this;
    this.want = {
      global: new Set(orig.global),
      objs: new Map([...orig.objs].map(([k, v]) => [k, new Map(v)])),
      roles: new Set(orig.roles),
      defaults: new Set(orig.defaults),
      dbRoles: mapOfSets(orig.dbRoles),
      account: { ...orig.account, limits: { ...orig.account.limits } },
      attrs: { ...orig.attrs },
    };
    this.createDbUser.clear();
  }

  /** Merge object-level rows of a state into orig (and want, for keys not staged yet). */
  mergeObjects(st, withDatabases) {
    const { orig, want, state: S } = this;
    const add = (key, row) => {
      const m = mapPrivs(row);
      orig.objs.set(key, m);
      if (want && !want.objs.has(key)) want.objs.set(key, new Map(m));
    };
    if (withDatabases) (st.databases || []).forEach((r) => add(dbKey(r.db, r.pattern), r));
    (st.schemas || []).forEach((r) => add(objKey('schema', r.db, r.schema), r));
    (st.tables || []).forEach((r) => add(objKey('table', r.db, r.schema ?? null, r.table), r));
    (st.columns || []).forEach((r) => add(objKey('column', r.db, r.schema ?? null, r.table, r.column), r));
    Object.entries(st.db_roles || {}).forEach(([db, r]) => {
      const set = new Set((r.granted || []).map(roleKey));
      orig.dbRoles.set(db, set);
      if (want && !want.dbRoles.has(db)) want.dbRoles.set(db, new Set(set));
    });
    if (st.current_database) this.dbStates.set(st.current_database, st);
    if (S && st !== S) {
      S.db_users = { ...(S.db_users || {}), ...(st.db_users || {}) };
      S.db_roles = { ...(S.db_roles || {}), ...(st.db_roles || {}) };
      // privileges found only in the other database get their column in the matrix too
      Object.entries(st.catalog || {}).forEach(([level, list]) => {
        const known = S.catalog[level] = S.catalog[level] || [];
        known.push(...list.filter((p) => !known.some((x) => x.name === p.name)));
      });
      ['schemas', 'tables', 'columns', 'routines'].forEach((k) => { S[k] = [...(S[k] || []).filter((r) => r.db !== st.current_database), ...(st[k] || [])]; });
    }
  }

  /** Load the object-level state of another database (PostgreSQL / SQL Server). */
  async ensureDb(db) {
    if (!db || !this.features.object_db || this.dbStates.has(db)) return;
    const st = await api('server.privileges', { ...this.target(), db });
    // PostgreSQL database ACLs are cluster-wide (already loaded); SQL Server's are per database
    this.mergeObjects(st, this.state.driver !== 'pgsql');
  }

  /** Schemas and tables of a database (server.privilegeObjects, cached). */
  async objectsOf(db) {
    const { objCache: cache, conn } = this;
    if (!cache.has(db)) {
      cache.set(db, api('server.privilegeObjects', { conn, db }).then((objects) => {
        (objects.tables || []).filter((x) => x.kind === 'sequence').forEach((x) => this.sequences.add(objKey('table', db, x.schema ?? null, x.name)));
        return objects;
      }).catch((e) => { cache.delete(db); throw e; }));
    }
    return cache.get(db);
  }

  /** Staged privileges of an object (read only). */
  privsOf(key) { return this.want.objs.get(key) || new Map(); }

  /** Make an object known without privileges yet. */
  addObject(key) { if (!this.want.objs.has(key)) this.want.objs.set(key, new Map()); }

  /** Stage a privilege: 'G' (grant), 'D' (deny) or null (none). */
  setPriv(key, p, v) {
    this.addObject(key);
    const m = this.want.objs.get(key);
    if (v) m.set(p, v); else m.delete(p);
  }

  /** Staged roles in a database (SQL Server); the returned set may be changed. */
  dbRolesOf(db) {
    if (!this.want.dbRoles.has(db)) this.want.dbRoles.set(db, new Set());
    return this.want.dbRoles.get(db);
  }

  /** The login has a user in the database, or one is staged (SQL Server). */
  hasDbUser(db) { return this.state.db_users?.[db] || this.createDbUser.has(db); }

  objectDiff(key) {
    const before = this.orig.objs.get(key) || new Map();
    const after = this.privsOf(key);
    const out = { add: [], remove: [], deny: [] };
    new Set([...before.keys(), ...after.keys()]).forEach((p) => {
      const b = after.get(p);
      if (before.get(p) === b) return;
      if (!b) out.remove.push(p);
      else if (b === 'D') out.deny.push(p);
      else out.add.push(p);
    });
    return out;
  }

  objectChanged(key) { return !isEmpty(this.objectDiff(key)); }

  describe(p) {
    const s = slug(p);
    if (DESCRIBED.has(s)) return t(`privs.desc.${s}`);
    return this.state?.descriptions?.[p] || '';
  }

  objectLabel(key) {
    const [level, db, schema, table, col] = JSON.parse(key);
    if (level === 'database') return this.state.driver === 'mysql' ? `${db}.*` : db;
    if (level === 'schema') return `${db}: ${schema}`;
    const tbl = schema ? `${schema}.${table}` : `${db}.${table}`;
    return level === 'column' ? `${tbl}.${col}` : tbl;
  }

  /**
   * Staged changes: the request for the server and [icon, text] items for the pending list.
   * @returns {{changes: object, items: Array<[string, string]>}}
   */
  changes() {
    const changes = {};
    const items = [];
    if (this.want) {
      const note = (ic, text) => items.push([ic, text]);
      this.collectGlobal(changes, note);
      this.collectObjects(changes, note);
      this.collectRoles(changes, note);
      this.collectDbRoles(changes, note);
      this.collectAccount(changes, note);
      this.collectLimits(changes, note);
      this.collectAttributes(changes, note);
    }
    return { changes, items };
  }

  dirty() { return this.changes().items.length > 0; }

  collectGlobal(changes, note) {
    if (!this.features.global) return;
    const d = diffSet(this.orig.global, this.want.global);
    if (isEmpty(d)) return;
    changes.global = d;
    d.add.forEach((p) => note('plus', t('privs.pending.grant', { priv: p, object: '*.*' })));
    d.remove.forEach((p) => note('minus', t('privs.pending.revoke', { priv: p, object: '*.*' })));
  }

  collectObjects(changes, note) {
    new Set([...this.orig.objs.keys(), ...this.want.objs.keys()]).forEach((key) => {
      const d = this.objectDiff(key);
      if (isEmpty(d)) return;
      const { list, entry } = this.changeEntry(key);
      if (d.add.length) entry.add = d.add;
      if (d.remove.length) entry.remove = d.remove;
      if (d.deny.length) entry.deny = d.deny;
      (changes[list] = changes[list] || []).push(entry);
      const object = this.objectLabel(key);
      d.add.forEach((p) => note('plus', t('privs.pending.grant', { priv: p, object })));
      d.remove.forEach((p) => note('minus', t('privs.pending.revoke', { priv: p, object })));
      d.deny.forEach((p) => note('x', t('privs.pending.deny', { priv: p, object })));
    });
  }

  /** The PrivilegeChanges list an object belongs to, and its identifying fields there. */
  changeEntry(key) {
    const [level, db, schema, table, col] = JSON.parse(key);
    if (level === 'schema') return { list: 'schemas', entry: { db, schema } };
    if (level === 'database') return { list: 'databases', entry: { db, ...(col === 'p' ? { pattern: true } : {}) } };
    const entry = { db, ...(schema !== null ? { schema } : {}), table };
    if (level === 'column') return { list: 'columns', entry: { ...entry, column: col } };
    const row = (this.state.tables || []).find((r) => r.db === db && (r.schema ?? null) === schema && r.table === table);
    if (row?.kind === 'sequence' || this.sequences.has(key)) entry.kind = 'sequence';
    return { list: 'tables', entry };
  }

  collectRoles(changes, note) {
    const { orig, want, features: F } = this;
    const d = diffSet(orig.roles, want.roles);
    if (!isEmpty(d)) {
      changes[F.server_roles ? 'server_roles' : 'roles'] = { add: d.add.map(parseRoleKey), remove: d.remove.map(parseRoleKey) };
      d.add.forEach((r) => note('plus', t('privs.pending.roleAdd', { role: roleLabel(parseRoleKey(r)) })));
      d.remove.forEach((r) => note('minus', t('privs.pending.roleRemove', { role: roleLabel(parseRoleKey(r)) })));
    }
    if (F.default_roles && !isEmpty(diffSet(orig.defaults, want.defaults))) {
      changes.roles = changes.roles || {};
      changes.roles.default = [...want.defaults].map(parseRoleKey);
      note('check', t('privs.pending.defaultRoles', { roles: changes.roles.default.map(roleLabel).join(', ') || t('privs.roles.none') }));
    }
  }

  /** Database roles and new database users (SQL Server). */
  collectDbRoles(changes, note) {
    this.want.dbRoles.forEach((set, db) => {
      const d = diffSet(this.orig.dbRoles.get(db) || new Set(), set);
      if (isEmpty(d)) return;
      (changes.db_roles = changes.db_roles || []).push({ db, add: d.add.map(parseRoleKey), remove: d.remove.map(parseRoleKey) });
      d.add.forEach((r) => note('plus', t('privs.pending.dbRoleAdd', { role: parseRoleKey(r).name, db })));
      d.remove.forEach((r) => note('minus', t('privs.pending.dbRoleRemove', { role: parseRoleKey(r).name, db })));
    });
    if (this.createDbUser.size) {
      changes.create_db_user = [...this.createDbUser].map((db) => ({ db }));
      this.createDbUser.forEach((db) => note('plus', t('privs.pending.dbUser', { db })));
    }
  }

  /** Account options: lock, TLS requirement, password expiry. */
  collectAccount(changes, note) {
    const F = this.features;
    const before = this.orig.account;
    const after = this.want.account;
    const acc = {};
    if (F.lock && before.locked !== after.locked && this.state.driver !== 'pgsql') { acc.lock = after.locked; note('lock', after.locked ? t('privs.pending.lock') : t('privs.pending.unlock')); }
    if (F.require_ssl && before.require_ssl !== after.require_ssl) { acc.require_ssl = after.require_ssl; note('lock', t('privs.pending.requireSsl', { value: after.require_ssl })); }
    if (F.password_expire && after.expire !== 'keep') {
      acc.password_expire = after.expire === 'interval' ? Number(after.expire_days) : (after.expire === 'now' ? true : after.expire);
      note('clock', t(`privs.pending.expire.${after.expire}`, { days: after.expire_days }));
    }
    if (Object.keys(acc).length) changes.account = acc;
  }

  collectLimits(changes, note) {
    const before = this.orig.account.limits;
    const after = this.want.account.limits;
    const lim = {};
    (this.features.limits || []).forEach((k) => {
      const v = after[k];
      if (v === '' || v === undefined || v === null || Number(v) === Number(before[k] ?? 0)) return;
      lim[k] = k === 'max_statement_time' ? Number(v) : Math.trunc(Number(v));
      note('gauge', t('privs.pending.limit', { name: t(`privs.limit.${k}`), value: String(v) }));
    });
    if (Object.keys(lim).length) changes.limits = lim;
  }

  /** PostgreSQL role attributes. */
  collectAttributes(changes, note) {
    const at = {};
    (this.features.attributes || []).forEach((k) => {
      const a = this.orig.attrs[k]; const b = this.want.attrs[k];
      if (k === 'connection_limit') { if (b !== '' && b !== undefined && Number(b) !== Number(a)) at[k] = Math.trunc(Number(b)); return; }
      if (k === 'valid_until') { if ((b || '') !== (a || '')) at[k] = b || null; return; }
      if (!!a !== !!b) at[k] = !!b;
    });
    Object.entries(at).forEach(([k, v]) => note('settings', t('privs.pending.attr', { name: attrLabel(k), value: v === null ? '∞' : String(v) })));
    if (Object.keys(at).length) changes.attributes = at;
  }
}
