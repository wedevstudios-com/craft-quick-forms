import { t } from '../i18n.js';
import { conditionCount, conditionFields, moveRule, newRule, putRule, ruleFor } from '../rules.js';
import { Group, VisibilityRule } from './Conditions.jsx';
import { Dialog } from './Dialogs.jsx';

/**
 * The rules of the whole form: when the send button shows, where people go after sending, and which status a
 * submission gets. Rules for a field or a page are in its own settings.
 */
export function RulesDialog({ config, doc, errors, onChange, onClose }) {
  const fields = conditionFields(doc, config);
  const rules = doc.rules ?? [];
  const submit = ruleFor(doc, 'submit', null);
  const path = (rule) => `rules.${rules.findIndex((item) => item.uid === rule?.uid)}`;
  const locked = !config.advanced;
  const full = rules.length >= config.logicLimits.rules;

  const list = (target, title, help, add, extra) => {
    const items = rules.filter((rule) => rule.target === target);
    return (
      <section class="qfb-rules__section" aria-labelledby={`qfb-rules-${target}`}>
        <h3 class="qfb-subheading" id={`qfb-rules-${target}`}>{title}</h3>
        <p class="qfb-hint">{help}</p>
        {locked && <p class="qfb-locked">{t('Only people who may change advanced form settings can change these.')}</p>}
        <fieldset class="qfb-rules__set" disabled={locked}>
          <legend class="qfb-visually-hidden">{title}</legend>
          <ol class="qfb-rules__list">
            {items.map((rule, i) => (
              <li key={rule.uid} class="qfb-rule">
                <div class="qfb-rule__head">
                  <span class="qfb-rule__num">{t('Rule {num}', { num: i + 1 })}</span>
                  <button type="button" class="btn small" disabled={i === 0} aria-label={t('Move rule {num} up', { num: i + 1 })} onClick={() => onChange(moveRule(doc, rule.uid, -1))}>↑</button>
                  <button type="button" class="btn small" disabled={i === items.length - 1} aria-label={t('Move rule {num} down', { num: i + 1 })} onClick={() => onChange(moveRule(doc, rule.uid, 1))}>↓</button>
                  <button type="button" class="btn small" onClick={() => onChange(putRule(doc, rule.uid, null))}>{t('Remove')}<span class="qfb-visually-hidden"> {t('rule {num}', { num: i + 1 })}</span></button>
                </div>
                {extra(rule, (next) => onChange(putRule(doc, rule.uid, next)), `qfb-rule-${rule.uid}`)}
                <Group config={config} doc={doc} group={rule.when} depth={1} fields={fields} idPrefix={`qfb-rule-${rule.uid}-when`}
                  total={conditionCount(rule.when)} errors={errors} errorPrefix={`${path(rule)}.when`} onChange={(when) => onChange(putRule(doc, rule.uid, { ...rule, when }), `rule.${rule.uid}`)} />
              </li>
            ))}
          </ol>
          <button type="button" class="btn small" disabled={full || fields.length === 0} onClick={() => onChange(putRule(doc, null, add()))}>+ {t('Add a rule')}</button>
        </fieldset>
      </section>
    );
  };

  return (
    <Dialog title={t('Form rules')} onClose={onClose} wide>
      <p class="qfb-hint">{t('Rules for a field or a page are in its settings, on the Logic tab.')}</p>
      {fields.length === 0 && <p class="qfb-hint">{t('Conditions look at other fields’ answers. Add a field with an answer first.')}</p>}
      <section class="qfb-rules__section">
        <VisibilityRule config={config} doc={doc} rule={submit} target="submit" of={null} selfUid={null} name={t('When the send button shows')}
          errors={errors} errorPrefix={path(submit)} onChange={(next) => onChange(putRule(doc, submit?.uid ?? next?.uid, next), 'submit-rule')} />
      </section>
      {list(
        'redirect',
        t('Where people go after sending'),
        t('The first rule whose conditions hold sends people to its address. When none holds, the form’s own setting decides.'),
        () => newRule('redirect', null, 'goTo', fields[0], config, { url: '' }),
        (rule, change, id) => (
          <div class="qfb-field">
            <label for={`${id}-url`}>{t('Address')}</label>
            <p class="qfb-instructions" id={`${id}-url-text`}>{t('Starts with https://, http:// or /. Answers can go in as placeholders, such as {example}.').replace('{example}', '{field:email}')}</p>
            <input id={`${id}-url`} class="text fullwidth code" maxLength={2000} value={rule.url ?? ''} aria-describedby={`${id}-url-text`}
              aria-invalid={errors[`${path(rule)}.url`] ? 'true' : undefined} onInput={(event) => change({ ...rule, url: event.currentTarget.value })} />
            {errors[`${path(rule)}.url`] && <p class="qfb-error">{errors[`${path(rule)}.url`]}</p>}
          </div>
        ),
      )}
      {list(
        'status',
        t('The status of a new submission'),
        t('The first rule whose conditions hold sets the status. When none holds, submissions get the default status.'),
        () => newRule('status', null, 'set', fields[0], config, { status: config.statuses[0]?.uid ?? null }),
        (rule, change, id) => (
          <div class="qfb-field">
            <label for={`${id}-status`}>{t('Status')}</label>
            <div class="select">
              <select id={`${id}-status`} value={rule.status ?? ''} onChange={(event) => change({ ...rule, status: event.currentTarget.value })}>
                {config.statuses.map((status) => <option key={status.uid} value={status.uid}>{status.name}</option>)}
              </select>
            </div>
            {errors[`${path(rule)}.status`] && <p class="qfb-error">{errors[`${path(rule)}.status`]}</p>}
          </div>
        ),
      )}
    </Dialog>
  );
}
