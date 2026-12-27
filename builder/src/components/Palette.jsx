import { useState } from 'preact/hooks';
import { t } from '../i18n.js';
import { drag } from '../drag.js';

/** Letters that stand for each type, as a small picture beside its name. Decorative: screen readers skip them. */
const ICONS = {
  text: 'T', textarea: '¶', email: '@', number: '#', phone: '☎', website: '⌁', date: '▦',
  dropdown: '▾', radios: '◉', checkboxes: '☑', scale: '★', consent: '✓', hidden: '◌', heading: 'H', paragraph: '≡',
  calculation: '=', group: '▤', repeater: '⧉', table: '⊞', payment: '¤',
};

/**
 * The field types, by group. A type is added by clicking it (or Enter), after the selected field, or dragged onto
 * the form.
 */
export function Palette({ config, onAdd }) {
  const [query, setQuery] = useState('');
  const needle = query.trim().toLowerCase();
  const types = Object.entries(config.types).filter(([type, definition]) => definition.offered && (config.advanced || !config.advancedTypes.includes(type))
    && (needle === '' || definition.name.toLowerCase().includes(needle) || type.includes(needle)));

  return (
    <section class="qfb-palette" aria-labelledby="qfb-palette-title">
      <h2 id="qfb-palette-title" class="qfb-heading">{t('Add a field')}</h2>
      <label class="qfb-visually-hidden" for="qfb-palette-search">{t('Find a field type')}</label>
      <input
        id="qfb-palette-search"
        class="text fullwidth"
        type="search"
        placeholder={t('Find a field type')}
        value={query}
        onInput={(event) => setQuery(event.currentTarget.value)}
      />
      <p class="qfb-hint">{t('Choose a type to add it after the selected field, or drag it onto the form.')}</p>
      {Object.entries(config.groups).map(([group, name]) => {
        const inGroup = types.filter(([, definition]) => definition.group === group);
        if (inGroup.length === 0) {
          return null;
        }
        return (
          <div class="qfb-palette__group" key={group}>
            <h3 class="qfb-palette__name">{name}</h3>
            <ul class="qfb-palette__list">
              {inGroup.map(([type, definition]) => (
                <li key={type}>
                  <button
                    type="button"
                    class="qfb-type"
                    draggable
                    onDragStart={(event) => drag.start(event, { kind: 'type', type })}
                    onDragEnd={() => drag.end()}
                    onClick={() => onAdd(type)}
                  >
                    <span class="qfb-type__icon" aria-hidden="true">{ICONS[type] ?? '•'}</span>
                    {definition.name}
                  </button>
                </li>
              ))}
            </ul>
          </div>
        );
      })}
      {types.length === 0 && <p class="qfb-hint">{t('No field type matches.')}</p>}
    </section>
  );
}
