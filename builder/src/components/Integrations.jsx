import { useEffect, useLayoutEffect, useRef, useState } from 'preact/hooks';
import { post } from '../api.js';
import { t, setMessages } from '../i18n.js';
import { Check } from './Check.jsx';
import { Dialog } from './Dialogs.jsx';
import { Group } from './Conditions.jsx';
import { answerFields } from '../notifications.js';
import { conditionCount, conditionFields, newCondition } from '../rules.js';
import { integrationErrorKeys, newIntegration, sourceOf, suggestMapping, updateIntegration } from '../integrations.js';

const HEALTH = () => ({
  working: t('Working'),
  failing: t('Failing'),
  stopped: t('Stopped'),
  off: t('Off'),
  new: t('Not called yet'),
});

const CALL_STATES = () => ({
  queued: t('Waiting'),
  sending: t('Sending'),
  retrying: t('Trying again'),
  done: t('Done'),
  failed: t('Failed'),
  stopped: t('Stopped'),
  skipped: t('Not sent'),
});

/**
 * A form's integrations: the list beside the one being edited, the services to add, and the form's recent calls.
 * It saves the whole form, like the builder, so the server checks everything again.
 */
export function IntegrationsApp({ config }) {
  setMessages(config.messages);
  const providers = Object.fromEntries(config.providers.map((provider) => [provider.handle, provider]));
  const [doc, setDoc] = useState(config.document);
  const [saved, setSaved] = useState(config.document);
  const [version, setVersion] = useState(config.version);
  const asked = new URLSearchParams(window.location.search).get('integration');
  const [selected, setSelected] = useState(
    (config.document.integrations ?? []).find((item) => item.uid === asked)?.uid ?? config.document.integrations?.[0]?.uid ?? null,
  );
  const [errors, setErrors] = useState({});
  const [notice, setNotice] = useState(null);
  const [saving, setSaving] = useState(false);
  const [adding, setAdding] = useState(false);
  const [live, setLive] = useState('');
  const [focus, setFocus] = useState(null);
  const [calls, setCalls] = useState(config.recentCalls ?? []);
  const root = useRef(null);
  const leaving = useRef(false);
  const dirty = JSON.stringify(doc) !== JSON.stringify(saved);
  const integrations = doc.integrations ?? [];
  const current = integrations.find((item) => item.uid === selected) ?? null;
  const locked = !config.advanced;
  const lockedItem = (item) => locked || (providers[item.type]?.adminOnly && !config.admin);

  const announce = (text) => {
    setLive('');
    requestAnimationFrame(() => setLive(text));
  };

  useLayoutEffect(() => {
    if (focus) {
      root.current?.querySelector(focus)?.focus();
      setFocus(null);
    }
  }, [focus, doc, selected]);

  useEffect(() => {
    const warn = (event) => {
      if (dirty && !leaving.current) {
        event.preventDefault();
        event.returnValue = '';
      }
    };
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [dirty]);

  const change = (patch) => {
    setDoc((before) => updateIntegration(before, selected, patch));
    const keys = Object.keys(patch);
    if (keys.some((key) => Object.keys(errors).some((error) => error.startsWith(`${selected}.${key}`)))) {
      setErrors(Object.fromEntries(Object.entries(errors).filter(([error]) => !keys.some((key) => error.startsWith(`${selected}.${key}`)))));
    }
  };

  const add = (provider) => {
    setAdding(false);
    if (integrations.length >= config.integrationLimits.integrations || locked) {
      return;
    }
    const item = newIntegration(provider, integrations);
    item.mapping = provider.targets.length > 0 ? suggestMapping(provider, answerFields(doc, config)) : [];
    setDoc({ ...doc, integrations: [...integrations, item] });
    setSelected(item.uid);
    setFocus('#qfb-i-name');
    announce(t('Added “{label}”.', { label: item.name }));
  };

  const remove = () => {
    if (!current || lockedItem(current) || !window.confirm(t('Delete the integration “{name}”? Calls already made stay in the log.', { name: current.name }))) {
      return;
    }
    const index = integrations.indexOf(current);
    const rest = integrations.filter((item) => item.uid !== current.uid);
    setDoc({ ...doc, integrations: rest });
    setSelected(rest[Math.min(index, rest.length - 1)]?.uid ?? null);
    setFocus(rest.length > 0 ? '.qfb-n-list [aria-current="true"]' : '.qfb-n-add');
    announce(t('Deleted “{label}”.', { label: current.name }));
  };

  const save = async (overwrite = false) => {
    if (saving) {
      return;
    }
    setSaving(true);
    setNotice({ kind: 'info', text: t('Saving…') });
    const sent = doc;
    const { ok, status, data } = await post(config, 'quick-forms/builder/save', {
      formId: String(config.formId),
      version: String(version),
      document: JSON.stringify(sent),
      ...(overwrite ? { overwrite: '1' } : {}),
    });
    setSaving(false);
    if (ok) {
      setDoc(data.document);
      setSaved(data.document);
      setVersion(data.version);
      setErrors({});
      setNotice({ kind: 'success', text: data.message ?? t('Form saved.') });
      announce(data.message ?? t('Form saved.'));
      return;
    }
    if (status === 409) {
      setNotice({ kind: 'error', text: data.message, conflict: true });
    } else if (status === 400 && data.errors) {
      const keyed = integrationErrorKeys(sent, data.errors);
      setErrors(keyed);
      setNotice({ kind: 'error', text: data.message, errors: keyed });
    } else {
      setNotice({ kind: 'error', text: data.message ?? t('The form couldn’t be saved. Check your connection, then try again.') });
    }
    announce(data.message ?? t('The form couldn’t be saved.'));
  };

  useLayoutEffect(() => {
    const onKey = (event) => {
      if ((event.metaKey || event.ctrlKey) && !event.altKey && !event.shiftKey && event.key.toLowerCase() === 's') {
        event.preventDefault();
        save();
      }
    };
    document.addEventListener('keydown', onKey);
    return () => document.removeEventListener('keydown', onKey);
  });

  const tryNow = async (call) => {
    const { ok, data } = await post(config, 'quick-forms/integrations/try-now', { deliveryId: String(call.id) });
    const text = data.message ?? (ok ? t('It will be tried again in a moment.') : t('It couldn’t be tried again.'));
    announce(text);
    setNotice({ kind: ok ? 'success' : 'error', text });
    if (ok) {
      setCalls(calls.map((other) => (other.id === call.id ? { ...other, state: 'queued' } : other)));
    }
  };

  const health = HEALTH();
  const states = CALL_STATES();

  return (
    <div class="qfb qfb-n qfb-i" ref={root}>
      <div class="qfb-toolbar" role="toolbar" aria-label={t('Integrations')}>
        <a class="qfb-link" href={config.statusUrl}>{t('Integration status')}</a>
        <span class="qfb-toolbar__gap" />
        <button type="button" class="btn submit" onClick={() => save()} disabled={saving} aria-keyshortcuts="Control+S Meta+S">{t('Save')}</button>
        <span class="qfb-dirty">{dirty ? t('Unsaved changes') : t('All changes saved')}</span>
      </div>

      {notice && (
        <div class={`qfb-notice qfb-notice--${notice.kind}`} role={notice.kind === 'error' ? 'alert' : 'status'}>
          <p>{notice.text}</p>
          {notice.conflict && (
            <p class="qfb-notice__actions">
              <button type="button" class="btn small" onClick={() => save(true)}>{t('Save mine anyway')}</button>
              <button type="button" class="btn small" onClick={() => { if (window.confirm(t('Your unsaved changes will be lost.'))) { leaving.current = true; window.location.reload(); } }}>{t('Load theirs')}</button>
            </p>
          )}
          {notice.errors && (
            <ul class="qfb-notice__list">
              {Object.entries(notice.errors).map(([key, message]) => {
                const item = integrations.find((candidate) => key.startsWith(`${candidate.uid}.`));
                return (
                  <li key={key}>
                    {item ? <button type="button" class="qfb-link" onClick={() => setSelected(item.uid)}>{item.name}</button> : null}
                    {item ? ': ' : ''}{message}
                  </li>
                );
              })}
            </ul>
          )}
          <button type="button" class="qfb-notice__close" onClick={() => setNotice(null)} aria-label={t('Close')}>×</button>
        </div>
      )}

      <div class="qfb-n-layout">
        <nav class="qfb-n-list" aria-label={t('Integrations')}>
          {integrations.length === 0 ? (
            <p class="qfb-hint">{t('No integrations yet. Add one to send the answers to a CRM, a mailing list, a sheet, a chat or your own webhook.')}</p>
          ) : (
            <ul>
              {integrations.map((item) => {
                const state = item.enabled ? (config.states[item.uid]?.health ?? 'new') : 'off';
                return (
                  <li key={item.uid}>
                    <button type="button" class="qfb-n-item" aria-current={item.uid === selected ? 'true' : undefined} onClick={() => setSelected(item.uid)}>
                      <span class="qfb-n-item__name">{item.name || t('Untitled')}</span>
                      <span class="qfb-n-item__to">{providers[item.type]?.name ?? item.type}</span>
                      <span class={`qfb-pill qfb-pill--${state}`}>{health[state]}</span>
                      {Object.keys(errors).some((key) => key.startsWith(`${item.uid}.`)) && <span class="qfb-tag qfb-tag--error">{t('Needs fixing')}</span>}
                    </button>
                  </li>
                );
              })}
            </ul>
          )}
          <button type="button" class="btn qfb-n-add" onClick={() => setAdding(true)} disabled={locked || integrations.length >= config.integrationLimits.integrations}>+ {t('Add an integration')}</button>
          {locked && <p class="qfb-locked">{t('Only people who may change advanced form settings can change where the answers go.')}</p>}
        </nav>

        {current ? (
          <Editor key={current.uid} config={config} doc={doc} item={current} provider={providers[current.type]} errors={errors}
            locked={lockedItem(current)} state={config.states[current.uid]} onChange={change} onRemove={remove} />
        ) : (
          <section class="qfb-n-editor"><p class="qfb-hint">{t('Choose an integration, or add one.')}</p></section>
        )}
      </div>

      {config.canSeeCalls && (
        <section class="qfb-n-log" aria-labelledby="qfb-i-log-title">
          <div class="qfb-i-log__head">
            <h2 id="qfb-i-log-title" class="qfb-heading">{t('Recent calls')}</h2>
            <a href={config.statusUrl}>{t('Integration status')}</a>
          </div>
          {calls.length === 0 ? (
            <p class="qfb-hint">{t('None yet. Calls show here once the form is sent.')}</p>
          ) : (
            <table class="data fullwidth">
              <thead>
                <tr><th scope="col">{t('When')}</th><th scope="col">{t('Integration')}</th><th scope="col">{t('Submission')}</th><th scope="col">{t('Result')}</th><th scope="col"><span class="qfb-visually-hidden">{t('Actions')}</span></th></tr>
              </thead>
              <tbody>
                {calls.map((call) => {
                  const item = integrations.find((candidate) => candidate.uid === call.integrationUid);
                  return (
                    <tr key={call.id}>
                      <td>{call.date}</td>
                      <th scope="row">{item?.name ?? providers[call.provider]?.name ?? call.provider}</th>
                      <td>{call.submissionUrl ? <a href={call.submissionUrl}>#{call.submissionId}</a> : '—'}</td>
                      <td>
                        <span class={`qf-state qf-state--${call.state}`}>{states[call.state] ?? call.state}</span>
                        {call.summary && <span class="qfb-i-summary">{call.summary}</span>}
                      </td>
                      <td class="qfb-i-actions">
                        {config.canResend && call.state === 'retrying'
                          ? <button type="button" class="btn small" onClick={() => tryNow(call)}>{t('Try now')}</button>
                          : null}
                        <a class="btn small" href={call.url}>{t('Details')}<span class="qfb-visually-hidden"> ({t('Call {id}', { id: call.id })})</span></a>
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          )}
          {config.callsUrl && <p><a href={config.callsUrl}>{t('All of this form’s calls')}</a></p>}
        </section>
      )}

      {adding && <AddDialog config={config} integrations={integrations} onAdd={add} onClose={() => setAdding(false)} />}

      <div class="qfb-visually-hidden" aria-live="polite">{live}</div>
    </div>
  );
}

/** The services, by kind, to add one from. */
function AddDialog({ config, onAdd, onClose }) {
  const groups = Object.entries(config.providerGroups).map(([group, label]) => [label, config.providers.filter((provider) => provider.group === group)]);
  return (
    <Dialog title={t('Add an integration')} onClose={onClose} wide>
      <p class="qfb-hint">{t('Each uses your own account and key. There’s no WeDevStudios service in between.')}</p>
      {groups.map(([label, providers]) => (
        <section key={label} class="qfb-i-group" aria-label={label}>
          <h3 class="qfb-subheading">{label}</h3>
          <ul class="qfb-i-grid">
            {providers.map((provider) => {
              const adminOnly = provider.adminOnly && !config.admin;
              return (
                <li key={provider.handle}>
                  <button type="button" class="qfb-i-provider" disabled={adminOnly} onClick={() => onAdd(provider)}
                    aria-describedby={adminOnly ? 'qfb-i-admin-only' : undefined}>
                    <span class="qfb-i-provider__mark" aria-hidden="true">{provider.name.slice(0, 1)}</span>
                    <span class="qfb-i-provider__name">{provider.name}</span>
                    {provider.region && <span class="qfb-i-provider__meta">{provider.region}</span>}
                  </button>
                </li>
              );
            })}
          </ul>
        </section>
      ))}
      {!config.admin && <p class="qfb-hint" id="qfb-i-admin-only">{t('Only admins can add integrations that create entries or users.')}</p>}
    </Dialog>
  );
}

/** One integration's connection, mapping and conditions. */
function Editor({ config, doc, item, provider, errors, locked, state, onChange, onRemove }) {
  const id = 'qfb-i';
  const error = (key) => errors[`${item.uid}.${key}`];
  const conditions = conditionFields(doc, config);
  const [where, setWhere] = useState(null);

  // Where the answers go, in the server's words, from the unsaved form.
  useEffect(() => {
    let stale = false;
    const timer = setTimeout(async () => {
      const { ok, data } = await post(config, 'quick-forms/builder/integration-summary', { formId: String(config.formId), document: JSON.stringify(doc), integration: item.uid });
      if (!stale) {
        setWhere(ok ? data.text : false);
      }
    }, 500);
    return () => { stale = true; clearTimeout(timer); };
  }, [JSON.stringify(item), JSON.stringify(doc.pages)]);

  if (!provider) {
    return (
      <section class="qfb-n-editor">
        <h2 class="qfb-heading">{item.name}</h2>
        <p class="qfb-error">{t('This kind of integration doesn’t exist in this version of the plugin.')}</p>
        <button type="button" class="btn" disabled={locked} onClick={onRemove}>{t('Delete integration')}</button>
      </section>
    );
  }

  const setSetting = (key, value) => onChange({ settings: { ...item.settings, [key]: value } });

  return (
    <section class="qfb-n-editor" aria-labelledby={`${id}-title`}>
      <div class="qfb-n-editor__head">
        <h2 id={`${id}-title`} class="qfb-heading">{item.name || t('Untitled')}</h2>
        <label class="qfb-n-switch">
          <input type="checkbox" role="switch" checked={item.enabled} disabled={locked} onChange={(event) => onChange({ enabled: event.currentTarget.checked })} />
          {t('On')}
        </label>
      </div>
      {state?.health === 'stopped' && (
        <p class="qfb-notice qfb-notice--error">{t('Stopped: the receiver said it’s gone. Fix the address, then turn it on again on the integration status screen.')}</p>
      )}
      {state?.health === 'failing' && state.lastError && <p class="qfb-error">{t('The last call failed: {error}', { error: state.lastError })}</p>}
      {state?.lastOk && <p class="qfb-hint">{t('Last good call: {date}', { date: state.lastOk })}</p>}
      {locked && config.advanced && <p class="qfb-locked">{t('Only admins can change integrations that create entries or users.')}</p>}

      <div class="qfb-field">
        <label for={`${id}-name`}>{t('Name')}</label>
        <p class="qfb-instructions" id={`${id}-name-text`}>{t('For you: the list and the call log show it.')}</p>
        <input id={`${id}-name`} class="text fullwidth" value={item.name} maxLength={100} disabled={locked} aria-describedby={`${id}-name-text`}
          aria-invalid={error('name') ? 'true' : undefined} onInput={(event) => onChange({ name: event.currentTarget.value })} />
        {error('name') && <p class="qfb-error">{error('name')}</p>}
      </div>

      <fieldset class="qfb-n-section">
        <legend class="qfb-subheading">{t('Connection')}</legend>
        <p class="qfb-hint">
          {provider.name}
          {provider.apiVersion ? ` · ${provider.apiVersion}` : ''}
          {provider.region ? ` · ${provider.region}` : ''}
          {provider.docsUrl && <> · <a href={provider.docsUrl} target="_blank" rel="noopener noreferrer">{t('Their documentation')}<span class="qfb-visually-hidden"> ({t('opens in a new tab')})</span></a></>}
        </p>
        {provider.settings.length === 0 && <p class="qfb-hint">{t('Nothing to set up.')}</p>}
        {provider.settings.map((setting) => (
          <Setting key={setting.key} id={`${id}-s-${setting.key}`} config={config} doc={doc} item={item} setting={setting} value={item.settings[setting.key]}
            error={error(`settings.${setting.key}`)} disabled={locked} onChange={(value) => setSetting(setting.key, value)} />
        ))}
        {error('settings') && <p class="qfb-error">{error('settings')}</p>}
      </fieldset>

      <Mapping id={`${id}-map`} config={config} doc={doc} item={item} provider={provider} errors={errors} locked={locked} onChange={onChange} />

      <fieldset class="qfb-n-section">
        <legend class="qfb-subheading">{t('Send when')}</legend>
        <div class="qfb-radios" role="radiogroup" aria-label={t('Send when')}>
          <label class="qfb-radio">
            <input type="radio" name={`${id}-when`} checked={!item.when} disabled={locked} onChange={() => onChange({ when: null })} />
            {t('Every time the form is sent')}
          </label>
          <label class="qfb-radio">
            <input type="radio" name={`${id}-when`} checked={!!item.when} disabled={locked || conditions.length === 0}
              onChange={() => onChange({ when: { match: 'all', conditions: [newCondition(conditions[0], config)] } })} />
            {t('Only when…')}
          </label>
        </div>
        {conditions.length === 0 && <p class="qfb-hint">{t('Conditions look at other fields’ answers. Add a field with an answer first.')}</p>}
        {item.when && (
          <Group config={config} doc={doc} group={item.when} depth={1} fields={conditions} idPrefix={`${id}-when`} total={conditionCount(item.when)}
            errors={Object.fromEntries(Object.entries(errors).filter(([key]) => key.startsWith(`${item.uid}.when`)).map(([key, value]) => [key.slice(item.uid.length + 1), value]))}
            errorPrefix="when" onChange={(when) => onChange({ when: when.conditions.length > 0 ? when : null })} />
        )}
        <p class="qfb-hint">{t('Nothing is sent for answers caught as spam. If you mark one as not spam, it’s sent then.')}</p>
      </fieldset>

      <div class="qfb-i-where" role="status">
        <strong>{t('Where the data goes:')}</strong>{' '}
        {where === null ? t('Working…') : where === false ? t('It shows once the settings can be saved.') : where}
      </div>

      <div class="qfb-actions qfb-n-actions">
        <span class="qfb-toolbar__gap" />
        <button type="button" class="btn" disabled={locked} onClick={onRemove}>{t('Delete integration')}</button>
      </div>
    </section>
  );
}

/** One setting: a secret's environment variable, an address, a choice, a switch, or a message with placeholders. */
function Setting({ id, config, doc, item, setting, value, error, disabled, onChange }) {
  const hint = setting.kind === 'secret'
    ? [setting.help, t('An environment variable, such as {example}. Secrets never go in the form or the project config.', { example: setting.example ?? '$SECRET' })].filter(Boolean).join(' ')
    : setting.help;
  const describedBy = hint ? `${id}-text` : undefined;
  const label = <>{setting.label}{setting.required ? <span class="qfb-required" aria-hidden="true"> *</span> : null}</>;

  if (setting.kind === 'bool') {
    return (
      <div class="qfb-field">
        <Check id={id} label={setting.label} checked={!!value} disabled={disabled} onChange={onChange} />
        {hint && <p class="qfb-hint">{hint}</p>}
        {error && <p class="qfb-error">{error}</p>}
      </div>
    );
  }

  let control;
  if (setting.kind === 'select') {
    control = (
      <div class="select">
        <select id={id} value={value ?? ''} disabled={disabled} aria-describedby={describedBy} onChange={(event) => onChange(event.currentTarget.value)}>
          {Object.entries(setting.options ?? {}).map(([key, text]) => <option key={key} value={key}>{text}</option>)}
        </select>
      </div>
    );
  } else if (setting.kind === 'template') {
    control = (
      <>
        <textarea id={id} class="text fullwidth" rows={5} value={value ?? ''} disabled={disabled} maxLength={config.integrationLimits.template}
          aria-describedby={`${id}-text`} aria-invalid={error ? 'true' : undefined} onInput={(event) => onChange(event.currentTarget.value)} />
        <p class="qfb-instructions" id={`${id}-text`}>{t('{allAnswers} puts in every answer; {field:handle} puts in one.')}</p>
        <PlaceholderMenu config={config} doc={doc} label={t('Insert into “{label}”', { label: setting.label })} disabled={disabled}
          onPick={(token) => onChange(`${value ?? ''}${token}`)} />
      </>
    );
  } else if (setting.source && config.admin) {
    control = <SourcePicker id={id} config={config} item={item} setting={setting} value={value ?? ''} disabled={disabled} onChange={onChange} />;
  } else {
    control = (
      <input id={id} class={`text fullwidth${setting.kind === 'secret' ? ' code' : ''}`} value={value ?? ''} disabled={disabled}
        placeholder={setting.example ?? ''} autocomplete="off" spellcheck={false} aria-describedby={describedBy} aria-invalid={error ? 'true' : undefined}
        onInput={(event) => onChange(event.currentTarget.value)} />
    );
  }

  return (
    <div class="qfb-field">
      <label for={id}>{label}</label>
      {hint && setting.kind !== 'template' && <p class="qfb-instructions" id={`${id}-text`}>{hint}</p>}
      {control}
      {error && <p class="qfb-error">{error}</p>}
    </div>
  );
}

/** The site's sections, entry types and user groups, for an admin. */
function SourcePicker({ id, config, item, setting, value, disabled, onChange }) {
  const sources = config.sources ?? {};
  if (setting.source === 'userGroups') {
    const chosen = value.split(',').map((part) => part.trim()).filter(Boolean);
    const groups = sources.userGroups ?? [];
    if (groups.length === 0) {
      return <p class="qfb-hint" id={id}>{t('The site has no user groups. New users get none.')}</p>;
    }
    return (
      <div role="group" id={id} aria-label={setting.label}>
        {groups.map((group) => (
          <Check key={group.uid} id={`${id}-${group.uid}`} label={group.name} checked={chosen.includes(group.uid)} disabled={disabled}
            onChange={(checked) => onChange((checked ? [...chosen, group.uid] : chosen.filter((other) => other !== group.uid)).join(', '))} />
        ))}
      </div>
    );
  }
  const options = setting.source === 'sections'
    ? (sources.sections ?? []).map((section) => ({ uid: section.uid, name: section.name }))
    : ((sources.sections ?? []).find((section) => section.uid === item.settings.section)?.entryTypes ?? []);
  return (
    <div class="select">
      <select id={id} value={value} disabled={disabled} onChange={(event) => onChange(event.currentTarget.value)}>
        <option value="">{t('Choose…')}</option>
        {options.map((option) => <option key={option.uid} value={option.uid}>{option.name}</option>)}
        {value && !options.some((option) => option.uid === value) && <option value={value}>{t('One that’s gone')}</option>}
      </select>
    </div>
  );
}

/** Which of the service's fields each answer fills. */
function Mapping({ id, config, doc, item, provider, errors, locked, onChange }) {
  const error = (key) => errors[`${item.uid}.${key}`];
  const fields = answerFields(doc, config);
  const lines = item.mapping ?? [];
  const known = Object.fromEntries(provider.targets.map((target) => [target.key, target]));
  const custom = customFields(config, item, provider);
  const set = (index, patch) => onChange({ mapping: lines.map((line, i) => (i === index ? { ...line, ...patch } : line)) });
  const remove = (index) => onChange({ mapping: lines.filter((_, i) => i !== index) });
  const addLine = () => {
    const free = provider.targets.find((target) => !lines.some((line) => line.to === target.key));
    onChange({ mapping: [...lines, { to: free?.key ?? '', from: '' }] });
  };
  const canAdd = !locked && lines.length < config.integrationLimits.mapping && (provider.customTargets || provider.targets.some((target) => !lines.some((line) => line.to === target.key)));

  if (provider.targets.length === 0 && !provider.customTargets) {
    return null;
  }

  return (
    <fieldset class="qfb-n-section">
      <legend class="qfb-subheading">{t('Fields')}</legend>
      {provider.sendsEverything && (
        <p class="qfb-hint">{lines.length === 0
          ? t('Every answer is sent, by its field’s handle. Add lines to send only some, or to name them differently.')
          : t('Only these lines are sent.')}</p>
      )}
      {error('mapping') && <p class="qfb-error">{error('mapping')}</p>}
      {lines.length > 0 && (
        <table class="qfb-n-map qfb-i-map">
          <thead>
            <tr>
              <th scope="col">{t('{name} field', { name: provider.name })}</th>
              <th scope="col"><span class="qfb-visually-hidden">{t('filled from')}</span></th>
              <th scope="col">{t('From')}</th>
              <th scope="col"><span class="qfb-visually-hidden">{t('Actions')}</span></th>
            </tr>
          </thead>
          <tbody>
            {lines.map((line, index) => {
              const source = sourceOf(line.from, fields, config.placeholders);
              const isKnown = line.to in known;
              const toId = `${id}-${index}-to`;
              const targetLabel = known[line.to]?.label ?? line.to;
              return (
                <tr key={index}>
                  <td>
                    {provider.targets.length > 0 && (
                      <div class="select">
                        <select id={toId} aria-label={t('Field to fill, line {num}', { num: index + 1 })} value={isKnown ? line.to : (provider.customTargets ? '*' : line.to)} disabled={locked}
                          onChange={(event) => set(index, { to: event.currentTarget.value === '*' ? '' : event.currentTarget.value })}>
                          {provider.targets.map((target) => (
                            <option key={target.key} value={target.key} disabled={target.key !== line.to && lines.some((other) => other.to === target.key)}>
                              {target.label}{target.required ? ` (${t('required')})` : ''}
                            </option>
                          ))}
                          {provider.customTargets && <option value="*">{t('Another field…')}</option>}
                          {!provider.customTargets && !isKnown && <option value={line.to}>{line.to || t('Choose…')}</option>}
                        </select>
                      </div>
                    )}
                    {provider.customTargets && !isKnown && (
                      <input class="text fullwidth code" aria-label={provider.targets.length > 0 ? t('Name or ID of the other field, line {num}', { num: index + 1 }) : t('Field to fill, line {num}', { num: index + 1 })}
                        list={custom.length > 0 ? `${id}-custom` : undefined} value={line.to} maxLength={100} disabled={locked}
                        placeholder={t('Name or ID')} aria-invalid={error(`mapping.${index}.to`) ? 'true' : undefined}
                        onInput={(event) => set(index, { to: event.currentTarget.value })} />
                    )}
                    {error(`mapping.${index}.to`) && <p class="qfb-error">{error(`mapping.${index}.to`)}</p>}
                  </td>
                  <td aria-hidden="true">←</td>
                  <td>
                    <div class="select">
                      <select aria-label={t('What fills “{field}”', { field: targetLabel || t('line {num}', { num: index + 1 }) })} value={source} disabled={locked}
                        onChange={(event) => set(index, { from: event.currentTarget.value === 'text' ? (source === 'text' ? line.from : '') : event.currentTarget.value })}>
                        <option value="text">{t('Text, or a mix…')}</option>
                        <optgroup label={t('Answers')}>
                          {fields.map((field) => <option key={field.uid} value={`{field:${field.handle}}`}>{field.label || field.handle}</option>)}
                        </optgroup>
                        <optgroup label={t('Details')}>
                          {config.placeholders.map((placeholder) => <option key={placeholder.token} value={placeholder.token}>{placeholder.label}</option>)}
                          <option value="{allAnswers}">{t('All the answers')}</option>
                        </optgroup>
                      </select>
                    </div>
                    {source === 'text' && (
                      <input class="text fullwidth" aria-label={t('Text for “{field}”', { field: targetLabel || t('line {num}', { num: index + 1 }) })} value={line.from}
                        maxLength={config.integrationLimits.template} disabled={locked} placeholder={t('Such as “lead”, or {example}', { example: '{field:first_name} {field:last_name}' })}
                        aria-invalid={error(`mapping.${index}.from`) ? 'true' : undefined} onInput={(event) => set(index, { from: event.currentTarget.value })} />
                    )}
                    {error(`mapping.${index}.from`) && <p class="qfb-error">{error(`mapping.${index}.from`)}</p>}
                    {error(`mapping.${index}`) && <p class="qfb-error">{error(`mapping.${index}`)}</p>}
                  </td>
                  <td>
                    <button type="button" class="btn small" disabled={locked || (known[line.to]?.required && !provider.sendsEverything)} onClick={() => remove(index)}
                      aria-label={t('Remove the line for “{field}”', { field: targetLabel || t('line {num}', { num: index + 1 }) })}>×</button>
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      )}
      {custom.length > 0 && (
        <datalist id={`${id}-custom`}>
          {custom.map((field) => <option key={field.handle} value={field.handle}>{field.name}</option>)}
        </datalist>
      )}
      <button type="button" class="btn small" disabled={!canAdd} onClick={addLine}>+ {t('Add a line')}</button>
    </fieldset>
  );
}

/** The custom fields an entry or user integration can fill, for suggestions. */
function customFields(config, item, provider) {
  if (!config.admin || !provider.adminOnly) {
    return [];
  }
  if (provider.handle === 'user') {
    return config.sources?.userFields ?? [];
  }
  const section = (config.sources?.sections ?? []).find((candidate) => candidate.uid === item.settings.section);
  return section?.entryTypes.find((type) => type.uid === item.settings.entryType)?.fields ?? [];
}

/** A menu that adds a placeholder at the end of a message. */
function PlaceholderMenu({ config, doc, label, disabled, onPick }) {
  const fields = answerFields(doc, config);
  return (
    <div class="select qfb-i-insert">
      <select aria-label={label} value="" disabled={disabled}
        onChange={(event) => { const token = event.currentTarget.value; event.currentTarget.value = ''; if (token) { onPick(token); } }}>
        <option value="">{t('Insert…')}</option>
        <option value="{allAnswers}">{t('All the answers')}</option>
        <optgroup label={t('Answers')}>
          {fields.map((field) => <option key={field.uid} value={`{field:${field.handle}}`}>{field.label || field.handle}</option>)}
        </optgroup>
        <optgroup label={t('Details')}>
          {config.placeholders.map((placeholder) => <option key={placeholder.token} value={placeholder.token}>{placeholder.label}</option>)}
        </optgroup>
      </select>
    </div>
  );
}
