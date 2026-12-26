import { t } from '../i18n.js';
import { fieldByUid, uid } from '../model.js';
import { LIST_VALUE, NO_VALUE, conditionCount, conditionFields, newCondition, operatorLabel } from '../rules.js';

/**
 * Whether a field or page shows always, only when conditions hold, or unless they hold: its show or hide rule.
 */
export function VisibilityRule({ config, doc, rule, target, of, selfUid, name, onChange, errors, errorPrefix }) {
  const fields = conditionFields(doc, config, selfUid);
  const mode = rule ? rule.action : 'always';
  const id = `qfb-visibility-${target}`;
  const setMode = (value) => {
    if (value === 'always') {
      onChange(null);
    } else if (rule) {
      onChange({ ...rule, action: value });
    } else if (fields.length > 0) {
      onChange({ uid: uid(), target, of, action: value, when: { match: 'all', conditions: [newCondition(fields[0], config)] }, url: null, status: null });
    }
  };
  const labels = {
    field: { always: t('Always show this field'), show: t('Show it only when…'), hide: t('Hide it when…') },
    page: { always: t('Always show this page'), show: t('Show it only when…'), hide: t('Skip it when…') },
    submit: { always: t('Always show the send button'), show: t('Show it only when…'), hide: t('Hide it when…') },
  }[target];

  return (
    <div class="qfb-field">
      <span class="qfb-label" id={`${id}-label`}>{name}</span>
      <div class="qfb-radios" role="radiogroup" aria-labelledby={`${id}-label`}>
        {['always', 'show', 'hide'].map((value) => (
          <label key={value} class="qfb-radio">
            <input type="radio" name={id} value={value} checked={mode === value} disabled={value !== 'always' && fields.length === 0}
              onChange={() => setMode(value)} />
            {labels[value]}
          </label>
        ))}
      </div>
      {fields.length === 0 && <p class="qfb-hint">{t('Conditions look at other fields’ answers. Add a field with an answer first.')}</p>}
      {rule && (
        <Group config={config} doc={doc} group={rule.when} depth={1} fields={fields} idPrefix={`${id}-when`} total={conditionCount(rule.when)}
          errors={errors} errorPrefix={`${errorPrefix}.when`} onChange={(when) => onChange({ ...rule, when })} />
      )}
    </div>
  );
}

/**
 * A group of conditions: all of them or any of them, each a condition or a group inside it, up to three deep.
 */
export function Group({ config, doc, group, depth, fields, idPrefix, total, errors = {}, errorPrefix = '', onChange, onRemove }) {
  const set = (index, condition) => onChange({ ...group, conditions: group.conditions.map((item, i) => (i === index ? condition : item)) });
  const remove = (index) => onChange({ ...group, conditions: group.conditions.filter((_, i) => i !== index) });
  const full = total >= config.logicLimits.conditions;
  const error = errors[`${errorPrefix}.conditions`] ?? errors[errorPrefix];

  return (
    <fieldset class={`qfb-group qfb-group--${depth}`}>
      <legend class="qfb-visually-hidden">{depth === 1 ? t('Conditions') : t('Group of conditions')}</legend>
      <div class="qfb-group__match">
        <label for={`${idPrefix}-match`}>{t('When')}</label>
        <div class="select">
          <select id={`${idPrefix}-match`} value={group.match} onChange={(event) => onChange({ ...group, match: event.currentTarget.value })}>
            <option value="all">{t('all of these are true')}</option>
            <option value="any">{t('any of these is true')}</option>
          </select>
        </div>
        {onRemove && <button type="button" class="btn small" onClick={onRemove}>{t('Remove group')}</button>}
      </div>
      {error && <p class="qfb-error">{error}</p>}
      <ol class="qfb-conditions">
        {group.conditions.map((condition, i) => (
          <li key={i}>
            {'match' in condition ? (
              <Group config={config} doc={doc} group={condition} depth={depth + 1} fields={fields} idPrefix={`${idPrefix}-${i}`} total={total}
                errors={errors} errorPrefix={`${errorPrefix}.conditions.${i}`} onChange={(next) => set(i, next)}
                onRemove={() => remove(i)} />
            ) : (
              <Condition config={config} doc={doc} condition={condition} fields={fields} id={`${idPrefix}-${i}`} number={i + 1}
                errors={errors} errorPrefix={`${errorPrefix}.conditions.${i}`} onChange={(next) => set(i, next)}
                onRemove={group.conditions.length > 1 || onRemove ? () => remove(i) : null} />
            )}
          </li>
        ))}
      </ol>
      <div class="qfb-actions">
        <button type="button" class="btn small" disabled={full || fields.length === 0} onClick={() => onChange({ ...group, conditions: [...group.conditions, newCondition(fields[0], config)] })}>
          + {t('Add a condition')}
        </button>
        {depth < config.logicLimits.depth && (
          <button type="button" class="btn small" disabled={full || fields.length === 0}
            onClick={() => onChange({ ...group, conditions: [...group.conditions, { match: group.match === 'all' ? 'any' : 'all', conditions: [newCondition(fields[0], config)] }] })}>
            + {t('Add a group')}
          </button>
        )}
      </div>
    </fieldset>
  );
}

/** One condition: a field, how its answer compares, and what with. */
function Condition({ config, doc, condition, fields, id, number, errors, errorPrefix, onChange, onRemove }) {
  const field = fieldByUid(doc, condition.field);
  const kind = field ? config.types[field.type].kind : 'text';
  const operators = config.operators[kind] ?? [];
  const options = field?.settings?.options ?? null;
  const error = ['field', 'operator', 'value'].map((part) => errors[`${errorPrefix}.${part}`]).find(Boolean) ?? errors[errorPrefix];

  const pickField = (uid) => {
    const next = fieldByUid(doc, uid);
    if (next) {
      onChange(newCondition(next, config));
    }
  };
  const pickOperator = (operator) => {
    const value = NO_VALUE.includes(operator) ? null
      : LIST_VALUE.includes(operator) ? (Array.isArray(condition.value) ? condition.value : [])
        : (Array.isArray(condition.value) || condition.value === null ? '' : condition.value);
    onChange({ ...condition, operator, value });
  };

  let value = null;
  if (LIST_VALUE.includes(condition.operator) && options) {
    const chosen = Array.isArray(condition.value) ? condition.value : [];
    value = (
      <fieldset class="qfb-condition__choices">
        <legend class="qfb-visually-hidden">{t('Answers for condition {num}', { num: number })}</legend>
        {options.map((option, i) => (
          <label key={i} class="qfb-radio">
            <input type="checkbox" class="checkbox" checked={chosen.includes(option.value)}
              onChange={(event) => onChange({ ...condition, value: event.currentTarget.checked ? [...chosen, option.value] : chosen.filter((item) => item !== option.value) })} />
            {option.label}
          </label>
        ))}
      </fieldset>
    );
  } else if (!NO_VALUE.includes(condition.operator)) {
    const label = t('Answer for condition {num}', { num: number });
    if (options && ['is', 'isNot', 'includes', 'excludes'].includes(condition.operator)) {
      value = (
        <div class="select">
          <select aria-label={label} value={String(condition.value ?? '')} onChange={(event) => onChange({ ...condition, value: event.currentTarget.value })}>
            <option value="">{t('Choose…')}</option>
            {options.map((option, i) => <option key={i} value={option.value}>{option.label}</option>)}
          </select>
        </div>
      );
    } else {
      const type = kind === 'date' ? 'date' : ['number', 'calc'].includes(kind) ? 'number' : 'text';
      value = (
        <input class="text" type={type} step={type === 'number' ? 'any' : undefined} aria-label={label} maxLength={255} value={String(condition.value ?? '')}
          onInput={(event) => onChange({ ...condition, value: event.currentTarget.value })} />
      );
    }
  }

  return (
    <div class={`qfb-condition${error ? ' has-error' : ''}`} role="group" aria-label={t('Condition {num}', { num: number })}>
      <div class="select">
        <select aria-label={t('Field for condition {num}', { num: number })} value={condition.field} onChange={(event) => pickField(event.currentTarget.value)}>
          {!field && <option value={condition.field}>{t('A field that’s gone')}</option>}
          {fields.map((item) => <option key={item.uid} value={item.uid}>{item.label || item.handle}</option>)}
        </select>
      </div>
      <div class="select">
        <select aria-label={t('Comparison for condition {num}', { num: number })} value={condition.operator} onChange={(event) => pickOperator(event.currentTarget.value)}>
          {operators.map((operator) => <option key={operator} value={operator}>{operatorLabel(operator, kind)}</option>)}
        </select>
      </div>
      {value}
      {onRemove && (
        <button type="button" class="btn small" aria-label={t('Remove condition {num}', { num: number })} onClick={onRemove}>×</button>
      )}
      {error && <p class="qfb-error">{error}</p>}
    </div>
  );
}
