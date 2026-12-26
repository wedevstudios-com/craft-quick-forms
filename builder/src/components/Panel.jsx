import { useState } from 'preact/hooks';
import { t } from '../i18n.js';

const TABS = ['general', 'checks', 'look'];

/**
 * The settings of what's selected: a field (its label, handle and the settings of its type, on three tabs), a page,
 * or nothing yet. Settings come from the server's description of each type, with their labels.
 */
export function Panel({ config, doc, field, pageIndex, errors, savedUids, onChange, onPage, onDelete }) {
  return (
    <section class="qfb-panel" aria-labelledby="qfb-panel-title">
      {field ? (
        <FieldSettings key={field.uid} config={config} doc={doc} field={field} errors={errors} savedUids={savedUids} onChange={onChange} onDelete={onDelete} />
      ) : pageIndex >= 0 ? (
        <PageSettings config={config} doc={doc} index={pageIndex} errors={errors} onPage={onPage} />
      ) : (
        <>
          <h2 id="qfb-panel-title" class="qfb-heading">{t('Settings')}</h2>
          <p class="qfb-hint">{t('Choose a field to change its settings, or a page to rename it.')}</p>
        </>
      )}
    </section>
  );
}

function PageSettings({ doc, index, errors, onPage }) {
  const page = doc.pages[index];
  const error = errors[`page:${page.uid}.label`];
  return (
    <>
      <h2 id="qfb-panel-title" class="qfb-heading">{t('Page {num}', { num: index + 1 })}</h2>
      <div class="qfb-field">
        <label for="qfb-page-label">{t('Page name')}</label>
        <p class="qfb-instructions" id="qfb-page-label-text">{t('Shown in the progress bar of forms with more than one page.')}</p>
        <input id="qfb-page-label" data-autofocus class="text fullwidth" value={page.label} maxLength={255} aria-describedby="qfb-page-label-text"
          aria-invalid={error ? 'true' : undefined} onInput={(event) => onPage.rename(index, event.currentTarget.value)} />
        {error && <p class="qfb-error">{error}</p>}
      </div>
      <div class="qfb-actions">
        <button type="button" class="btn small" disabled={index === 0} onClick={() => onPage.move(index, -1)}>{t('Move back')}</button>
        <button type="button" class="btn small" disabled={index === doc.pages.length - 1} onClick={() => onPage.move(index, 1)}>{t('Move on')}</button>
        <button type="button" class="btn small" disabled={doc.pages.length < 2} onClick={() => onPage.remove(index)}>{t('Delete page')}</button>
      </div>
    </>
  );
}

function FieldSettings({ config, doc, field, errors, savedUids, onChange, onDelete }) {
  const [tab, setTab] = useState('general');
  const type = config.types[field.type];
  const locked = !config.advanced && config.advancedTypes.includes(field.type);
  // Templates and integrations use a saved field's handle, so changing it is an advanced change.
  const handleLocked = !config.advanced && savedUids.has(field.uid);
  const rules = { ...config.common, ...type.common, ...type.settings };
  const names = [...Object.keys(config.common), ...Object.keys(type.settings)]
    .filter((name) => name !== 'required' || type.hasValue)
    .filter((name) => name !== 'hideLabel' || (type.hasValue && field.type !== 'hidden'))
    .filter((name) => name !== 'instructions' || type.hasValue);
  const onTab = (name) => names.filter((setting) => (rules[setting].tab ?? 'general') === name);
  const tabNames = { general: t('General'), checks: t('Checks'), look: t('Look') };
  const tabs = TABS.filter((name) => name === 'general' || onTab(name).length > 0);
  const id = (name) => `qfb-setting-${name}`;

  const tabKeys = (event) => {
    const at = tabs.indexOf(tab);
    const keys = { ArrowRight: 1, ArrowLeft: -1 };
    if (keys[event.key]) {
      event.preventDefault();
      const next = tabs[(at + keys[event.key] + tabs.length) % tabs.length];
      setTab(next);
      event.currentTarget.parentElement.querySelector(`#qfb-tab-${next}`)?.focus();
    }
  };

  return (
    <>
      <h2 id="qfb-panel-title" class="qfb-heading">{field.label || field.handle}</h2>
      <p class="qfb-hint">{type.name}</p>
      {locked && <p class="qfb-locked">{t('Only people who may change advanced form settings can change hidden fields.')}</p>}
      <div class="qfb-tabs" role="tablist" aria-label={t('Settings')}>
        {tabs.map((name) => (
          <button key={name} type="button" role="tab" id={`qfb-tab-${name}`} aria-selected={tab === name ? 'true' : 'false'} aria-controls="qfb-tabpanel"
            tabIndex={tab === name ? 0 : -1} onClick={() => setTab(name)} onKeyDown={tabKeys}>
            {tabNames[name]}
          </button>
        ))}
      </div>
      <div class="qfb-tabpanel" id="qfb-tabpanel" role="tabpanel" aria-labelledby={`qfb-tab-${tab}`}>
      <fieldset class="qfb-tabpanel__set" disabled={locked}>
        {onTab(tab).map((name, i) => (
          <Setting
            key={name}
            id={id(name)}
            name={name}
            rules={rules[name]}
            value={name in config.common ? field[name] : field.settings[name]}
            common={name in config.common}
            first={i === 0}
            error={errors[`${field.uid}.${name in config.common ? name : `settings.${name}`}`]}
            readOnly={name === 'handle' ? handleLocked : false}
            onChange={(value) => onChange(field.uid, name in config.common ? { [name]: value } : { settings: { [name]: value } }, name in config.common ? name : `settings.${name}`)}
          />
        ))}
        {tab === 'general' && (
          <Setting
            id={id('handle')}
            name="handle"
            rules={{ type: 'string', max: 64, label: t('Handle'), instructions: handleLocked ? t('Templates use it, so only people who may change advanced form settings can change it.') : t('How templates, placeholders and exports name the field.') }}
            value={field.handle}
            code
            error={errors[`${field.uid}.handle`]}
            readOnly={handleLocked}
            onChange={(value) => onChange(field.uid, { handle: value }, 'handle')}
          />
        )}
      </fieldset>
      </div>
      {!locked && (
        <div class="qfb-actions">
          <button type="button" class="btn small" onClick={() => onDelete(field.uid)}>{t('Delete field')}</button>
        </div>
      )}
    </>
  );
}

/** One setting, drawn from its rules: text, lines, a number, yes or no, a choice, a date, or a field's choices. */
function Setting({ id, name, rules, value, error, first, readOnly, code, onChange }) {
  const describedBy = [rules.instructions ? `${id}-text` : null, error ? `${id}-error` : null].filter(Boolean).join(' ') || undefined;
  const common = {
    id,
    'aria-describedby': describedBy,
    'aria-invalid': error ? 'true' : undefined,
    'data-autofocus': first ? '' : undefined,
  };
  const instructions = rules.instructions ? <p class="qfb-instructions" id={`${id}-text`}>{rules.instructions}</p> : null;
  const errorText = error ? <p class="qfb-error" id={`${id}-error`}>{error}</p> : null;

  if (rules.type === 'bool') {
    return (
      <div class="qfb-field qfb-field--check">
        <input type="checkbox" class="checkbox" {...common} checked={!!value} onChange={(event) => onChange(event.currentTarget.checked)} />
        <label for={id}>{rules.label}</label>
        {instructions}
        {errorText}
      </div>
    );
  }
  if (rules.type === 'options') {
    return (
      <div class="qfb-field">
        <span class="qfb-label" id={`${id}-label`}>{rules.label}</span>
        {instructions}
        <Options id={id} value={value ?? []} onChange={onChange} error={error} />
        {errorText}
      </div>
    );
  }

  let input;
  if (rules.choices || rules.type === 'enum') {
    const choices = rules.choices ?? Object.fromEntries(rules.values.map((item) => [item, item]));
    input = (
      <div class="select fullwidth">
        <select {...common} value={String(value ?? '')} onChange={(event) => {
          const picked = event.currentTarget.value;
          onChange(rules.type === 'int' ? parseInt(picked, 10) : picked);
        }}>
          {Object.entries(choices).map(([choice, label]) => <option key={choice} value={choice}>{label}</option>)}
        </select>
      </div>
    );
  } else if (rules.type === 'text') {
    input = <textarea {...common} class="text fullwidth" rows={name === 'text' ? 5 : 3} maxLength={rules.max} value={value ?? ''} onInput={(event) => onChange(event.currentTarget.value)} />;
  } else if (rules.type === 'int' || rules.type === 'number') {
    input = (
      <input {...common} type="number" class="text" size={10} min={rules.min} max={rules.max} step={rules.type === 'int' ? 1 : 'any'}
        value={value ?? ''} onInput={(event) => onChange(toNumber(event.currentTarget.value, rules))} />
    );
  } else if (rules.type === 'date') {
    input = <input {...common} type="date" class="text" value={value ?? ''} onInput={(event) => onChange(event.currentTarget.value)} />;
  } else {
    input = (
      <input {...common} type="text" class={`text fullwidth${code ? ' code' : ''}`} maxLength={rules.max ?? 255} value={value ?? ''}
        readOnly={readOnly} onInput={(event) => onChange(event.currentTarget.value)} />
    );
  }

  return (
    <div class="qfb-field">
      <label for={id}>{rules.label}</label>
      {instructions}
      {input}
      {errorText}
    </div>
  );
}

/** A number setting's value: a number, null when it's empty and may be, or the text as typed for the server to refuse. */
function toNumber(text, rules) {
  if (text.trim() === '') {
    return rules.nullable ? null : '';
  }
  const number = Number(text);
  if (!Number.isFinite(number) || (rules.type === 'int' && !Number.isInteger(number))) {
    return text;
  }
  return number;
}

/** The value a choice gets from its label: letters and digits in camel case. */
export function valueOf(label) {
  const words = String(label).normalize('NFKD').replace(/[\u0300-\u036f]/g, '').split(/[^A-Za-z0-9]+/).filter(Boolean);
  return words.map((word, i) => (i === 0 ? word.toLowerCase() : word.charAt(0).toUpperCase() + word.slice(1).toLowerCase())).join('') || String(label).trim();
}

/** A field's choices: label, value and whether it's chosen at first, with buttons to add, move and remove them. */
function Options({ id, value, onChange, error }) {
  const update = (index, patch) => onChange(value.map((option, i) => (i === index ? { ...option, ...patch } : option)));
  const move = (index, by) => {
    const next = [...value];
    const [option] = next.splice(index, 1);
    next.splice(index + by, 0, option);
    onChange(next);
  };
  const add = () => {
    let n = value.length + 1;
    while (value.some((option) => option.value === `option${n}`)) {
      n++;
    }
    onChange([...value, { label: t('Option {num}', { num: n }), value: `option${n}`, selected: false }]);
  };

  return (
    <div class={`qfb-options${error ? ' has-error' : ''}`} role="group" aria-labelledby={`${id}-label`}>
      <table>
        <thead>
          <tr>
            <th scope="col">{t('Label')}</th>
            <th scope="col">{t('Value')}</th>
            <th scope="col"><span title={t('Chosen at first')}>{t('At first')}</span></th>
            <th scope="col"><span class="qfb-visually-hidden">{t('Actions')}</span></th>
          </tr>
        </thead>
        <tbody>
          {value.map((option, index) => (
            <tr key={index}>
              <td>
                <input class="text fullwidth" aria-label={t('Label of choice {num}', { num: index + 1 })} value={option.label} maxLength={255}
                  onInput={(event) => {
                    const label = event.currentTarget.value;
                    // The value follows the label until someone changes the value.
                    const follows = option.value === '' || option.value === valueOf(option.label);
                    update(index, follows ? { label, value: valueOf(label) } : { label });
                  }} />
              </td>
              <td>
                <input class="text fullwidth code" aria-label={t('Value of choice {num}', { num: index + 1 })} value={option.value} maxLength={255}
                  onInput={(event) => update(index, { value: event.currentTarget.value })} />
              </td>
              <td class="qfb-options__check">
                <input type="checkbox" class="checkbox" id={`${id}-selected-${index}`} checked={option.selected}
                  onChange={(event) => update(index, { selected: event.currentTarget.checked })} />
                <label for={`${id}-selected-${index}`}><span class="qfb-visually-hidden">{t('Choice {num} is chosen at first', { num: index + 1 })}</span></label>
              </td>
              <td class="qfb-options__actions">
                <button type="button" class="btn small" disabled={index === 0} aria-label={t('Move choice {num} up', { num: index + 1 })} onClick={() => move(index, -1)}>↑</button>
                <button type="button" class="btn small" disabled={index === value.length - 1} aria-label={t('Move choice {num} down', { num: index + 1 })} onClick={() => move(index, 1)}>↓</button>
                <button type="button" class="btn small" disabled={value.length < 2} aria-label={t('Remove choice {num}', { num: index + 1 })} onClick={() => onChange(value.filter((_, i) => i !== index))}>×</button>
              </td>
            </tr>
          ))}
        </tbody>
      </table>
      <button type="button" class="btn small" onClick={add}>+ {t('Add a choice')}</button>
    </div>
  );
}
