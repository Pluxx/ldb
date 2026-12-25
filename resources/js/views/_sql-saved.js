/**
 * Saved queries of the SQL editor (browser-local; the list logic is in sql/saved-queries.js):
 * save the active tab, rename / duplicate / delete, export and import as JSON. Editor tabs opened
 * from a saved query stay linked to it (tab.savedId).
 * @module views/_sql-saved
 */
import { downloadText } from '../ui/dom.js';
import { promptDialog, confirmDialog } from '../ui/modal.js';
import { toast } from '../ui/toast.js';
import { t, plural } from '../i18n/index.js';
import { storage } from '../store.js';
import { connections } from '../session.js';
import {
  loadSaved, persistSaved, addEntry, updateEntry, duplicateEntry, removeEntry, serializeExport,
  parseImport, mergeImport, MAX_SAVED, MAX_IMPORT_BYTES,
} from '../sql/saved-queries.js';

/**
 * @param {object} o
 * @param {string|number} o.conn
 * @param {ReturnType<typeof import('./_sql-tabs.js').createTabStore>} o.tabs
 * @param {() => string} o.getText  text of the editor
 * @param {() => void} o.onListChange
 * @param {() => void} o.onTabsChange  a tab was renamed
 */
export function createSavedQueries({ conn, tabs, getText, onListChange, onTabsChange }) {
  const connLabel = () => connections().find((c) => String(c.id) === String(conn))?.label || '';
  const limitReached = () => toast.error(t('savedQueries.limit', { n: MAX_SAVED }));

  function commit(list) {
    if (!persistSaved(storage, list)) { toast.error(t('savedQueries.storageFailed')); return false; }
    onListChange();
    return true;
  }

  return {
    /** Save the active tab (updates the saved query it was opened from / saved as, else asks for a name). */
    async saveActiveTab() {
      const tb = tabs.active();
      const sql = getText().trim();
      if (!sql) { toast.info(t('sql.nothingToSave')); return; }
      let list = loadSaved(storage);
      const linked = tb.savedId ? list.find((e) => e.id === tb.savedId) : null;
      if (linked) {
        if (commit(updateEntry(list, linked.id, { sql: getText(), db: tb.db || undefined, conn: connLabel() || undefined }))) toast.success(t('savedQueries.updated'));
        return;
      }
      if (list.length >= MAX_SAVED) { limitReached(); return; }
      const name = await promptDialog({ title: t('savedQueries.save'), label: t('savedQueries.name'), value: sql.split('\n')[0].slice(0, 40) });
      if (!name?.trim()) return;
      list = loadSaved(storage);
      const res = addEntry(list, { name, sql: getText(), db: tb.db || undefined, conn: connLabel() || undefined });
      if (!res) { limitReached(); return; }
      if (!commit(res.list)) return;
      tb.savedId = res.entry.id;
      tb.title = res.entry.name;
      tabs.save();
      onTabsChange();
      toast.success(t('savedQueries.saved'));
    },

    async rename(e) {
      const name = await promptDialog({ title: t('savedQueries.rename'), label: t('savedQueries.name'), value: e.name });
      if (!name?.trim()) return;
      const list = updateEntry(loadSaved(storage), e.id, { name });
      const renamed = list.find((x) => x.id === e.id);
      if (!renamed || !commit(list)) return;
      tabs.all().forEach((tb) => { if (tb.savedId === e.id) tb.title = renamed.name; });
      tabs.save();
      onTabsChange();
    },

    async remove(e) {
      const ok = await confirmDialog({ title: t('savedQueries.deleteTitle'), message: t('savedQueries.deleteMessage', { name: e.name }), danger: true, confirmLabel: t('common.delete') });
      if (!ok) return;
      if (!commit(removeEntry(loadSaved(storage), e.id))) return;
      toast.success(t('savedQueries.deleted'));
      tabs.all().forEach((tb) => { if (tb.savedId === e.id) delete tb.savedId; });
      tabs.save();
    },

    duplicate(e) {
      const res = duplicateEntry(loadSaved(storage), e.id);
      if (!res) { limitReached(); return; }
      commit(res.list);
    },

    exportAll() {
      const list = loadSaved(storage);
      if (!list.length) { toast.info(t('savedQueries.empty')); return; }
      downloadText('ldb-saved-queries.json', serializeExport(list), 'application/json');
      toast.success(plural('savedQueries.exported', list.length));
    },

    async importFile(file) {
      if (!file) return;
      try {
        if (file.size > MAX_IMPORT_BYTES) throw Object.assign(new Error('too_large'), { code: 'too_large' });
        const { entries, skipped } = parseImport(await file.text());
        const r = mergeImport(loadSaved(storage), entries);
        if (!commit(r.list)) return;
        toast.success(t('savedQueries.imported', { added: r.added, renamed: r.renamed, duplicates: r.duplicates, skipped }));
        if (r.dropped) toast.warning(t('savedQueries.importDropped', { n: r.dropped, max: MAX_SAVED }));
      } catch (err) {
        toast.error(err.code ? t(`savedQueries.err.${err.code}`) : t('savedQueries.err.bad_json'));
      }
    },
  };
}
