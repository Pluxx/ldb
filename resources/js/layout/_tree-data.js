/**
 * Data behind the sidebar tree (no DOM): databases, schemas and objects of the current connection,
 * loaded on demand, and which rows are expanded (remembered per connection).
 * Reloads keep the old data until the new one arrives; 'loading' only stands for first loads.
 * @module layout/_tree-data
 */
import { storage } from '../store.js';
import { getDatabases, getObjects, getSchemas, getCaps } from '../data.js';

/** @typedef {'loading'|Error|undefined} Pending  state of data that isn't there (yet) */

export const isLoaded = (data) => !!data && data !== 'loading' && !(data instanceof Error);

const schemasKey = (db) => `s|${db}`;
const objectsKey = (db, schema) => `o|${db}|${schema ?? ''}`;

export class TreeData {
  /** @param {() => void} onChange  data arrived or a first load started */
  constructor(onChange) {
    this.onChange = onChange;
    this.conn = null;
    this.caps = {};
    this.databases = null; // array | Error | 'loading'
    this.expanded = new Set();
    this.nodes = new Map(); // key → data | 'loading' | Error
    this.stale = new Set(); // loaded nodes to fetch again
    this.loads = new Map(); // key → token of the newest load
  }

  /** Switch to another connection: forget everything, restore its expanded rows, get its capabilities. */
  async connect(conn) {
    this.conn = conn;
    this.nodes.clear();
    this.stale.clear();
    this.databases = null;
    this.expanded.clear();
    (storage.get(this.storeKey(), []) || []).forEach((k) => this.expanded.add(k));
    const caps = await getCaps(conn);
    if (conn === this.conn) this.caps = caps; // else: switched again meanwhile
  }

  /* ------------------------------------------------------------ expanded rows */
  storeKey() { return `tree.${this.conn}`; }

  saveExpanded() { storage.set(this.storeKey(), [...this.expanded].slice(-50)); }

  isExpanded(key) { return this.expanded.has(key); }

  /** Expand or collapse a row; `load` fetches what an expanded row shows. */
  toggle(key, load) {
    if (this.expanded.has(key)) this.expanded.delete(key);
    else {
      this.expanded.add(key);
      load?.();
    }
    this.saveExpanded();
  }

  /** Make sure a database (and schema) is expanded and loaded. */
  reveal(db, schema) {
    const k = `db|${db}`;
    if (!this.expanded.has(k)) { this.expanded.add(k); this.ensureDb(db); this.saveExpanded(); }
    if (this.caps.schemas && schema) {
      const sk = `sc|${db}|${schema}`;
      if (!this.expanded.has(sk)) { this.expanded.add(sk); this.ensureObjects(db, schema); this.saveExpanded(); }
    }
  }

  /* ------------------------------------------------------------ loading */
  async loadDatabases(force) {
    if (!this.conn) return;
    const c = this.conn;
    if (!Array.isArray(this.databases)) { this.databases = 'loading'; this.onChange(); }
    let res;
    try { res = await getDatabases(c, force); } catch (e) { res = e; }
    if (c !== this.conn) return; // switched to another connection meanwhile
    this.databases = res;
    this.onChange();
  }

  async loadNode(key, loader) {
    const { nodes, loads } = this;
    const c = this.conn;
    const token = {};
    loads.set(key, token);
    this.stale.delete(key);
    if (!nodes.has(key) || nodes.get(key) instanceof Error) { nodes.set(key, 'loading'); this.onChange(); }
    let res;
    try { res = await loader(); } catch (e) { res = e; }
    if (c !== this.conn || loads.get(key) !== token) return;
    nodes.set(key, res);
    this.onChange();
  }

  needs(key) { return !this.nodes.has(key) || this.stale.has(key); }

  /** Load what an expanded database shows (its schemas, or its objects on engines without them) if missing or stale. */
  ensureDb(db) {
    if (this.caps.schemas) {
      const k = schemasKey(db);
      if (this.needs(k)) this.loadNode(k, () => getSchemas(this.conn, db));
    } else {
      this.ensureObjects(db);
    }
  }

  ensureObjects(db, schema) {
    const k = objectsKey(db, schema);
    if (this.needs(k)) this.loadNode(k, () => getObjects(this.conn, db, schema));
  }

  /** Load what the expanded databases / schemas show and is missing or stale. */
  loadExpanded(db) {
    for (const k of [...this.expanded]) {
      const [kind, d, s] = k.split('|');
      if (db !== undefined && d !== db) continue;
      if (kind === 'db') this.ensureDb(d);
      else if (kind === 'sc') this.ensureObjects(d, s);
    }
  }

  /** The server's data changed (in one database, or anywhere): fetch what is shown again. */
  refresh(db) {
    for (const k of this.nodes.keys()) if (db === undefined || k.split('|')[1] === db) this.stale.add(k);
    this.loadDatabases(true);
    this.loadExpanded(db);
  }

  /* ------------------------------------------------------------ access */
  /** @returns {string[]|Pending} */
  schemasOf(db) { return this.nodes.get(schemasKey(db)); }

  /** @returns {{tables?: object[], views?: object[], routines?: object[], triggers?: object[], events?: object[]}|Pending} */
  objectsOf(db, schema) { return this.nodes.get(objectsKey(db, schema)); }

  retrySchemas(db) {
    this.nodes.delete(schemasKey(db));
    this.ensureDb(db);
  }

  retryObjects(db, schema) {
    this.nodes.delete(objectsKey(db, schema));
    this.ensureObjects(db, schema);
  }
}
