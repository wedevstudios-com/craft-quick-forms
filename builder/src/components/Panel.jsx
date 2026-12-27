import { useLayoutEffect, useRef, useState } from 'preact/hooks';
import { t } from '../i18n.js';
import { fieldsOf } from '../model.js';
import { formulaProblem, putRule, ruleFor } from '../rules.js';
import { VisibilityRule } from './Conditions.jsx';

const TABS = ['general', 'checks', 'look', 'logic'];

/**
 * The settings of what's selected: a field (its label, handle and the settings of its type, on three tabs), a page,
 * or nothing yet. Settings come from the server's description of each type, with their labels.
 */
export function Panel({ config, doc, field, pageIndex, errors, savedUids, onChange, onInner, onRules, onPage, onDelete }) {
  return (
    <section class="qfb-panel" aria-labelledby="qfb-panel-title">
      {field ? (
        <FieldSettings key={field.uid} config={config} doc={doc} field={field} errors={errors} savedUids={savedUids} onChange={onChange}
          onInner={onInner} onRules={onRules} onDelete={onDelete} />
      ) : pageIndex >= 0 ? (
        <PageSettings config={config} doc={doc} index={pageIndex} errors={errors} onPage={onPage} onRules={onRules} />
      ) : (
        <>
          <h2 id="qfb-panel-title" class="qfb-heading">{t('Settings')}</h2>
          <p class="qfb-hint">{t('Choose a field to change its settings, or a page to rename it.')}</p>
        </>
      )}
    </section>
  );
}

/** Where a rule is in the document, for the server's errors about it (`rules.3.when…`). */
function rulePath(doc, rule) {
  return rule ? `rules.${(doc.rules ?? []).findIndex((item) => item.uid === rule.uid)}` : 'rules.-1';
}

function PageSettings({ config, doc, index, errors, onPage, onRules }) {
  const page = doc.pages[index];
  const error = errors[`page:${page.uid}.label`];
  const rule = ruleFor(doc, 'page', page.uid);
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
      {index > 0 && (
        <VisibilityRule config={config} doc={doc} rule={rule} target="page" of={page.uid} selfUid={null} name={t('When this page shows')}
          errors={errors} errorPrefix={rulePath(doc, rule)} onChange={(next) => onRules(putRule(doc, rule?.uid ?? next?.uid, next), `page-rule.${page.uid}`)} />
      )}
      <div class="qfb-actions">
        <button type="button" class="btn small" disabled={index === 0} onClick={() => onPage.move(index, -1)}>{t('Move back')}</button>
        <button type="button" class="btn small" disabled={index === doc.pages.length - 1} onClick={() => onPage.move(index, 1)}>{t('Move on')}</button>
        <button type="button" class="btn small" disabled={doc.pages.length < 2} onClick={() => onPage.remove(index)}>{t('Delete page')}</button>
      </div>
    </>
  );
}

function FieldSettings({ config, doc, field, parent = null, errors, savedUids, onChange, onInner, onRules, onDelete, onBack }) {
  const [tab, setTab] = useState('general');
  const [editing, setEditing] = useState(null);
  // Focus goes into a field inside when it opens, and back to its Change button (or the Add controls) after.
  const edited = useRef(null);
  useLayoutEffect(() => {
    if (editing) {
      edited.current = editing;
      document.querySelector('.qfb-panel [data-autofocus]')?.focus();
    } else if (edited.current) {
      (document.querySelector(`.qfb-panel [data-inner="${edited.current}"]`) ?? document.querySelector('.qfb-panel .qfb-inner__add select'))?.focus();
      edited.current = null;
    }
  }, [editing]);
  const type = config.types[field.type];
  const locked = !config.advanced && config.advancedTypes.includes(field.type);
  // Templates and integrations use a saved field's handle, so changing it is an advanced change.
  const handleLocked = !config.advanced && savedUids.has(field.uid);
  const rules = { ...config.common, ...type.common, ...type.settings };
  const names = [...Object.keys(config.common), ...Object.keys(type.settings)]
    .filter((name) => name !== 'required' || type.canBeRequired)
    .filter((name) => name !== 'hideLabel' || (type.hasValue && field.type !== 'hidden'))
    .filter((name) => name !== 'instructions' || type.hasValue)
    .filter((name) => name !== 'prefill' || (!parent && type.hasValue && !type.computed && type.subFieldTypes.length === 0))
    // A payment's amount is fixed, or comes from a field, with limits.
    .filter((name) => field.type !== 'payment' || (field.settings.amountFrom === 'field' ? name !== 'amount' : !['amountField', 'minAmount', 'maxAmount'].includes(name)));
  const onTab = (name) => names.filter((setting) => (rules[setting].tab ?? 'general') === name);
  const tabNames = { general: t('General'), checks: t('Checks'), look: t('Look'), logic: t('Logic') };
  // Fields inside a group, repeater or table show with it: their conditions are the group's.
  const tabs = TABS.filter((name) => name === 'general' || onTab(name).length > 0 || (name === 'logic' && !parent));
  const id = (name) => `qfb-setting-${parent ? 'inner-' : ''}${name}`;
  const rule = parent ? null : ruleFor(doc, 'field', field.uid);

  const inner = editing ? (field.settings.fields ?? []).find((item) => item.uid === editing) : null;
  if (inner) {
    return (
      <FieldSettings key={inner.uid} config={config} doc={doc} field={inner} parent={field} errors={errors} savedUids={savedUids}
        onChange={(uid, patch, key) => onInner(field.uid, uid, patch, key)} onInner={onInner} onRules={onRules}
        onDelete={(uid) => { onInner(field.uid, uid, null, 'remove'); setEditing(null); }}
        onBack={() => setEditing(null)} />
    );
  }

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
      {parent && (
        <p class="qfb-back">
          <button type="button" class="qfb-link" onClick={onBack}>← {t('Back to “{label}”', { label: parent.label || parent.handle })}</button>
        </p>
      )}
      <h2 id="qfb-panel-title" class="qfb-heading">{field.label || field.handle}</h2>
      <p class="qfb-hint">{parent ? t('{type} inside “{label}”', { type: type.name, label: parent.label || parent.handle }) : type.name}</p>
      {locked && <p class="qfb-locked">{field.type === 'payment' ? t('Only people who may change advanced form settings can change payments.') : t('Only people who may change advanced form settings can change hidden fields.')}</p>}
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
        {tab === 'logic' && !parent && (
          <VisibilityRule config={config} doc={doc} rule={rule} target="field" of={field.uid} selfUid={field.uid} name={t('When this field shows')}
            errors={errors} errorPrefix={rulePath(doc, rule)} onChange={(next) => onRules(putRule(doc, rule?.uid ?? next?.uid, next), `field-rule.${field.uid}`)} />
        )}
        {onTab(tab).map((name, i) => name === 'formula' ? (
          <FormulaSetting key={name} id={id(name)} rules={rules[name]} doc={doc} field={field} first={i === 0}
            error={errors[`${field.uid}.settings.formula`]} onChange={(value) => onChange(field.uid, { settings: { formula: value } }, 'settings.formula')} />
        ) : rules[name].fieldOf ? (
          <FieldChoice key={name} id={id(name)} rules={rules[name]} config={config} doc={doc} field={field} first={i === 0}
            error={errors[`${field.uid}.settings.${name}`]} value={field.settings[name]}
            onChange={(value) => onChange(field.uid, { settings: { [name]: value } }, `settings.${name}`)} />
        ) : name === 'fields' ? (
          <InnerFields key={name} id={id(name)} rules={rules[name]} config={config} field={field} errors={errors}
            onEdit={setEditing} onInner={onInner} />
        ) : (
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
            scoring={!!doc.settings?.scoring}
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

/**
 * A calculation's formula, checked as it's typed with the evaluator the form uses, with the fields it can use as
 * buttons that put their handle in.
 */
function FormulaSetting({ id, rules, doc, field, first, error, onChange }) {
  const value = field.settings.formula ?? '';
  const problem = value.trim() === '' ? null : formulaProblem(value, doc, field.handle);
  const message = error ?? problem?.message ?? null;
  const usable = fieldsOf(doc).map((item) => item.field).filter((item) => item.uid !== field.uid && item.handle && item.type !== 'heading' && item.type !== 'paragraph');
  const insert = (handle) => onChange(`${value}${value === '' || value.endsWith(' ') ? '' : ' '}{${handle}}`);
  return (
    <div class="qfb-field">
      <label for={id}>{rules.label}</label>
      <p class="qfb-instructions" id={`${id}-text`}>{rules.instructions}</p>
      <textarea id={id} class="text fullwidth code" rows={3} maxLength={rules.max} value={value} data-autofocus={first ? '' : undefined}
        aria-describedby={`${id}-text${message ? ` ${id}-error` : ''}`} aria-invalid={message ? 'true' : undefined}
        onInput={(event) => onChange(event.currentTarget.value)} />
      {message && <p class="qfb-error" id={`${id}-error`}>{message}</p>}
      {usable.length > 0 && (
        <div class="qfb-chips" role="group" aria-label={t('Add a field to the calculation')}>
          {usable.map((item) => (
            <button key={item.uid} type="button" class="btn small" onClick={() => insert(item.handle)}>
              <span class="qfb-visually-hidden">{t('Add')} </span>{`{${item.handle}}`}
            </button>
          ))}
        </div>
      )}
      <details class="qfb-details">
        <summary>{t('What a calculation can use')}</summary>
        <p class="qfb-hint">{t('Numbers, + - * / % ^, brackets, comparisons such as > and ==, and the functions abs, round, floor, ceil, min, max, sum, avg, count, if, length, contains, number, today, year, month, day, weekday, days, addDays and age. For a group’s or repeater’s field, write {example}.').replace('{example}', '{people.age}')}</p>
      </details>
    </div>
  );
}

/** A choice of another field of the form, of the types the setting takes: a payment's amount, or its payer's email. */
function FieldChoice({ id, rules, config, doc, field, first, value, error, onChange }) {
  const usable = fieldsOf(doc).map((item) => item.field).filter((item) => item.uid !== field.uid && rules.fieldOf.includes(item.type));
  const describedBy = [rules.instructions ? `${id}-text` : null, error ? `${id}-error` : null].filter(Boolean).join(' ') || undefined;
  return (
    <div class="qfb-field">
      <label for={id}>{rules.label}</label>
      {rules.instructions && <p class="qfb-instructions" id={`${id}-text`}>{rules.instructions}</p>}
      <div class="select fullwidth">
        <select id={id} aria-describedby={describedBy} aria-invalid={error ? 'true' : undefined} data-autofocus={first ? '' : undefined}
          value={value ?? ''} onChange={(event) => onChange(event.currentTarget.value || null)}>
          <option value="">{usable.length > 0 ? t('Choose a field') : t('None of this form’s fields can be used')}</option>
          {usable.map((item) => <option key={item.uid} value={item.uid}>{`${item.label || item.handle} (${config.types[item.type]?.name ?? item.type})`}</option>)}
          {value && !usable.some((item) => item.uid === value) && <option value={value}>{t('A field that’s gone')}</option>}
        </select>
      </div>
      {error && <p class="qfb-error" id={`${id}-error`}>{error}</p>}
    </div>
  );
}

/** The fields inside a group, repeater or table: each with buttons to change, move and remove it, and a way to add one. */
function InnerFields({ id, rules, config, field, errors, onEdit, onInner }) {
  const inner = field.settings.fields ?? [];
  const allowed = config.types[field.type].subFieldTypes;
  const [type, setType] = useState(allowed[0]);
  const error = errors[`${field.uid}.settings.fields`];
  return (
    <div class="qfb-field">
      <span class="qfb-label" id={`${id}-label`}>{rules.label}</span>
      {error && <p class="qfb-error">{error}</p>}
      <ul class="qfb-inner" aria-labelledby={`${id}-label`}>
        {inner.map((item, i) => {
          const problems = Object.keys(errors).some((key) => key.startsWith(`${item.uid}.`));
          return (
            <li key={item.uid} class={problems ? 'has-error' : ''}>
              <span class="qfb-inner__name">{item.label || item.handle}{item.required ? ' *' : ''}</span>
              <span class="qfb-light">{config.types[item.type]?.name}</span>
              <button type="button" class="btn small" data-inner={item.uid} onClick={() => onEdit(item.uid)}>{t('Change')}<span class="qfb-visually-hidden"> {item.label || item.handle}</span></button>
              <button type="button" class="btn small" disabled={i === 0} aria-label={t('Move “{label}” up', { label: item.label || item.handle })} onClick={() => onInner(field.uid, item.uid, { move: -1 }, 'move')}>↑</button>
              <button type="button" class="btn small" disabled={i === inner.length - 1} aria-label={t('Move “{label}” down', { label: item.label || item.handle })} onClick={() => onInner(field.uid, item.uid, { move: 1 }, 'move')}>↓</button>
              <button type="button" class="btn small" disabled={inner.length < 2} aria-label={t('Remove “{label}”', { label: item.label || item.handle })} onClick={() => onInner(field.uid, item.uid, null, 'remove')}>×</button>
            </li>
          );
        })}
      </ul>
      <div class="qfb-inner__add">
        <label class="qfb-visually-hidden" for={`${id}-type`}>{t('Type of the new field')}</label>
        <div class="select">
          <select id={`${id}-type`} value={type} onChange={(event) => setType(event.currentTarget.value)}>
            {allowed.map((name) => <option key={name} value={name}>{config.types[name].name}</option>)}
          </select>
        </div>
        <button type="button" class="btn small" disabled={inner.length >= 20} onClick={() => onEdit(onInner(field.uid, null, { add: type }, 'add'))}>+ {t('Add a field inside')}</button>
      </div>
    </div>
  );
}

/** One setting, drawn from its rules: text, lines, a number, yes or no, a choice, a date, or a field's choices. */
function Setting({ id, name, rules, value, error, first, readOnly, code, scoring, onChange }) {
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
        <Options id={id} value={value ?? []} onChange={onChange} error={error} scoring={scoring} />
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

/** A choice's score as typed: a number, nothing when it's empty, or the text for the server to refuse. */
function toScore(text) {
  if (text.trim() === '') {
    return undefined;
  }
  const number = Number(text);
  return Number.isFinite(number) ? number : text;
}

/**
 * A field's choices: label, value and whether it's chosen at first, with buttons to add, move and remove them. A
 * quiz also gives each choice a score.
 */
function Options({ id, value, onChange, error, scoring }) {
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
            {scoring && <th scope="col">{t('Score')}</th>}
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
              {scoring && (
                <td class="qfb-options__score">
                  <input class="text fullwidth" type="number" step="any" min={-1000} max={1000} aria-label={t('Score of choice {num}', { num: index + 1 })}
                    value={option.score ?? ''} onInput={(event) => {
                      const { score, ...rest } = option;
                      const next = toScore(event.currentTarget.value);
                      onChange(value.map((item, i) => (i === index ? (next === undefined ? rest : { ...rest, score: next }) : item)));
                    }} />
                </td>
              )}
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
