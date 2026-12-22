/**
 * Saved filters of a table (browser-local): the menu in the filter panel.
 * @module views/_browse-filters
 */
import { h } from '../ui/dom.js';
import { icon } from '../ui/icons.js';
import { bindMenu } from '../ui/menu.js';
import { promptDialog } from '../ui/modal.js';
import { toast } from '../ui/toast.js';
import { t } from '../i18n/index.js';
import { readTableList, saveTableList } from './_table-storage.js';

const KEY = 'browse.savedFilters'; // [{name, filters}] per table
const MAX_NAME = 60;

/**
 * @param {object} o
 * @param {string} o.scope  tableScope()
 * @param {() => object[]} o.current  conditions of the filter form
 * @param {(filters: object[]) => void} o.onApply
 */
export function createSavedFiltersButton({ scope, current, onApply }) {
  const list = () => readTableList(KEY, scope).filter((f) => f && typeof f.name === 'string' && Array.isArray(f.filters));
  const store = (next) => { if (!saveTableList(KEY, scope, next)) toast.error(t('savedQueries.storageFailed')); };

  async function save(filters) {
    const input = await promptDialog({ title: t('filter.save'), label: t('db.col.name') });
    const name = input?.trim().slice(0, MAX_NAME);
    if (name) store([...list().filter((f) => f.name !== name), { name, filters }]);
  }

  const button = h('button', { type: 'button', class: 'btn btn-ghost btn-sm' }, icon('bookmark'), t('filter.saved'));
  bindMenu(button, () => {
    const filters = current();
    const same = (f) => JSON.stringify(f.filters) === JSON.stringify(filters);
    const saved = list();
    const active = saved.find(same);
    return [
      ...saved.map((f) => ({ label: f.name, dir: 'auto', checked: f === active, onSelect: () => onApply(f.filters) })),
      ...(saved.length ? [{ separator: true }] : []),
      { label: t('filter.save'), icon: 'bookmark-plus', disabled: !filters.length, onSelect: () => save(filters) },
      ...(active ? [{ label: `${t('common.delete')}: ${active.name}`, icon: 'trash', danger: true, onSelect: () => store(saved.filter((f) => f !== active)) }] : []),
    ];
  });
  return button;
}
