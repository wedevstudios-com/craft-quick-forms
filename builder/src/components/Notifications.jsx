import { useEffect, useLayoutEffect, useRef, useState } from 'preact/hooks';
import { post } from '../api.js';
import { t, setMessages } from '../i18n.js';
import { Check } from './Check.jsx';
import { fieldByUid } from '../model.js';
import {
  ADVANCED_KEYS, answerFields, emailFields, insertText, newNotification, notificationErrorKeys, recipientsText, routeFields,
  toggleList, updateNotification, wrapText,
} from '../notifications.js';
import { conditionCount, conditionFields, newCondition } from '../rules.js';
import { Group } from './Conditions.jsx';

/**
 * A form's notifications: the list beside the one being edited, its preview, and the form's recent emails. It saves
 * the whole form, like the builder, so the server checks everything again.
 */
export function NotificationsApp({ config }) {
  setMessages(config.messages);
  const [doc, setDoc] = useState(config.document);
  const [saved, setSaved] = useState(config.document);
  const [version, setVersion] = useState(config.version);
  const [selected, setSelected] = useState(config.document.notifications?.[0]?.uid ?? null);
  const [errors, setErrors] = useState({});
  const [notice, setNotice] = useState(null);
  const [saving, setSaving] = useState(false);
  const [live, setLive] = useState('');
  const [focus, setFocus] = useState(null);
  const root = useRef(null);
  const leaving = useRef(false);
  const dirty = JSON.stringify(doc) !== JSON.stringify(saved);
  const notifications = doc.notifications ?? [];
  const current = notifications.find((item) => item.uid === selected) ?? null;
  const locked = !config.advanced;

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
    setDoc((before) => updateNotification(before, selected, patch));
    const keys = Object.keys(patch);
    if (keys.some((key) => errors[`${selected}.${key}`])) {
      const next = { ...errors };
      keys.forEach((key) => delete next[`${selected}.${key}`]);
      setErrors(next);
    }
  };

  const add = () => {
    if (notifications.length >= config.emailLimits.notifications || locked) {
      return;
    }
    const item = newNotification(config, notifications.length === 0 ? null : t('Notification {num}', { num: notifications.length + 1 }));
    setDoc({ ...doc, notifications: [...notifications, item] });
    setSelected(item.uid);
    setFocus('#qfb-n-name');
    announce(t('Added “{label}”.', { label: item.name }));
  };

  const remove = () => {
    if (!current || locked || !window.confirm(t('Delete the notification “{name}”?', { name: current.name }))) {
      return;
    }
    const index = notifications.indexOf(current);
    const rest = notifications.filter((item) => item.uid !== current.uid);
    setDoc({ ...doc, notifications: rest });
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
      const keyed = notificationErrorKeys(sent, data.errors);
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

  return (
    <div class="qfb qfb-n" ref={root}>
      <div class="qfb-toolbar" role="toolbar" aria-label={t('Notifications')}>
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
                const item = notifications.find((candidate) => key.startsWith(`${candidate.uid}.`));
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
        <nav class="qfb-n-list" aria-label={t('Notifications')}>
          {notifications.length === 0 ? (
            <p class="qfb-hint">{t('No notifications yet. Add one to email the team, or the person who filled the form in, when it’s sent.')}</p>
          ) : (
            <ul>
              {notifications.map((item) => (
                <li key={item.uid} class={item.uid === selected ? 'is-selected' : ''}>
                  <button type="button" class="qfb-n-item" aria-current={item.uid === selected ? 'true' : undefined} onClick={() => setSelected(item.uid)}>
                    <span class="qfb-n-item__name">{item.name || t('Untitled')}</span>
                    <span class="qfb-n-item__to">{recipientsText(item, doc) || (item.routes ? t('Chosen by an answer') : '—')}</span>
                    {!item.enabled && <span class="qfb-tag">{t('Off')}</span>}
                    {Object.keys(errors).some((key) => key.startsWith(`${item.uid}.`)) && <span class="qfb-tag qfb-tag--error">{t('Needs fixing')}</span>}
                  </button>
                </li>
              ))}
            </ul>
          )}
          <button type="button" class="btn qfb-n-add" onClick={add} disabled={locked || notifications.length >= config.emailLimits.notifications}>+ {t('Add notification')}</button>
          {locked && <p class="qfb-locked">{t('Only people who may change advanced form settings can change who gets emails.')}</p>}
        </nav>

        {current ? (
          <Editor key={current.uid} config={config} doc={doc} item={current} errors={errors} locked={locked} onChange={change} onRemove={remove} announce={announce} />
        ) : (
          <section class="qfb-n-editor"><p class="qfb-hint">{t('Choose a notification, or add one.')}</p></section>
        )}
      </div>

      {config.recentEmails && config.logUrl && (
        <section class="qfb-n-log" aria-labelledby="qfb-n-log-title">
          <h2 id="qfb-n-log-title" class="qfb-heading">{t('Recent emails')}</h2>
          {config.recentEmails.length === 0 ? (
            <p class="qfb-hint">{t('None yet. Emails show here once the form is sent.')}</p>
          ) : (
            <table class="data fullwidth">
              <thead>
                <tr><th scope="col">{t('Sent')}</th><th scope="col">{t('Subject')}</th><th scope="col">{t('To')}</th><th scope="col">{t('Status')}</th></tr>
              </thead>
              <tbody>
                {config.recentEmails.map((email) => (
                  <tr key={email.id}>
                    <td>{email.date}</td>
                    <th scope="row"><a href={email.url}>{email.subject || t('Email {id}', { id: email.id })}</a></th>
                    <td>{email.to.join(', ')}</td>
                    <td><span class={`qf-state qf-state--${email.state}`}>{stateLabel(email.state)}</span></td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
          <p><a href={config.logUrl}>{t('All of this form’s emails')}</a></p>
        </section>
      )}

      <div class="qfb-visually-hidden" aria-live="polite">{live}</div>
    </div>
  );
}

function stateLabel(state) {
  return { queued: t('Waiting'), sending: t('Sending'), sent: t('Sent'), failed: t('Failed'), skipped: t('Not sent') }[state] ?? state;
}

/** One notification's settings, with its preview and test. */
function Editor({ config, doc, item, errors, locked, onChange, onRemove, announce }) {
  const id = 'qfb-n';
  const error = (key) => errors[`${item.uid}.${key}`];
  const fields = answerFields(doc, config);
  const addresses = emailFields(doc, config);
  const routes = routeFields(doc, config);
  const conditions = conditionFields(doc, config);
  const lockedKey = (key) => locked && ADVANCED_KEYS.includes(key);
  const [preview, setPreview] = useState(null);
  const [sender, setSender] = useState(null);
  const body = useRef(null);

  // The sender check, for the address mail goes from: the notification's, or the site's.
  const from = item.fromEmail.trim() || config.defaultFrom.email;
  useEffect(() => {
    let stale = false;
    const timer = setTimeout(async () => {
      if (!from) {
        setSender(null);
        return;
      }
      setSender({ loading: true });
      const { ok, data } = await post(config, 'quick-forms/builder/sender-check', { formId: String(config.formId), email: from });
      if (!stale) {
        setSender(ok ? data : null);
      }
    }, 600);
    return () => { stale = true; clearTimeout(timer); };
  }, [from]);

  const ask = async (action) => {
    setPreview({ loading: true, action });
    const { ok, data } = await post(config, action, { formId: String(config.formId), document: JSON.stringify(doc), notification: item.uid });
    if (action === 'quick-forms/builder/test-email') {
      setPreview(null);
      announce(data.message ?? t('The test couldn’t be sent.'));
      setPreview({ message: data.message ?? t('The test couldn’t be sent.'), failed: !ok });
      return;
    }
    if (!ok) {
      setPreview({ message: data.message ?? t('The preview couldn’t be made.'), failed: true, errors: data.errors });
      return;
    }
    setPreview({ data });
  };

  /** Puts a placeholder in a text box at its caret. */
  const insertInto = (key, token, element) => {
    const value = item[key] ?? '';
    const start = element?.selectionStart ?? value.length;
    const end = element?.selectionEnd ?? value.length;
    const separator = key === 'to' && value.trim() !== '' && start === value.length && !/[\s,;]$/.test(value) ? ', ' : '';
    const next = insertText(value, start, end, separator + token);
    onChange({ [key]: next.value });
    requestAnimationFrame(() => {
      if (element) {
        element.focus();
        element.setSelectionRange(next.caret, next.caret);
      }
    });
  };

  const format = (kind) => {
    const element = body.current;
    const value = item.body;
    const start = element?.selectionStart ?? value.length;
    const end = element?.selectionEnd ?? value.length;
    let next;
    if (kind === 'list') {
      next = toggleList(value, start, end);
    } else if (kind === 'link') {
      const text = value.slice(start, end) || t('link text');
      const markup = `[${text}](https://)`;
      next = { value: value.slice(0, start) + markup + value.slice(end), selection: [start + text.length + 3, start + markup.length - 1] };
    } else {
      next = wrapText(value, start, end, kind === 'bold' ? '**' : '_', kind === 'bold' ? t('bold text') : t('italic text'));
    }
    onChange({ body: next.value });
    requestAnimationFrame(() => {
      element?.focus();
      element?.setSelectionRange(next.selection[0], next.selection[1]);
    });
  };

  const routeField = item.routes ? fieldByUid(doc, item.routes.field) : null;
  const setRouteField = (fieldUid) => {
    const field = fieldByUid(doc, fieldUid);
    const known = new Map((item.routes?.map ?? []).map((route) => [route.value, route.to]));
    onChange({ routes: field ? { field: field.uid, map: (field.settings.options ?? []).map((option) => ({ value: option.value, to: known.get(option.value) ?? '' })) } : null });
  };

  return (
    <section class="qfb-n-editor" aria-labelledby={`${id}-title`}>
      <div class="qfb-n-editor__head">
        <h2 id={`${id}-title`} class="qfb-heading">{item.name || t('Untitled')}</h2>
        <label class="qfb-n-switch">
          <input type="checkbox" role="switch" checked={item.enabled} onChange={(event) => onChange({ enabled: event.currentTarget.checked })} />
          {t('On')}
        </label>
      </div>

      <TextField id={`${id}-name`} label={t('Name')} value={item.name} error={error('name')} maxLength={100}
        hint={t('For you: the list and the delivery log show it.')} onInput={(value) => onChange({ name: value })} />

      <fieldset class="qfb-n-section">
        <legend class="qfb-subheading">{t('Who gets it')}</legend>
        <AddressField id={`${id}-to`} label={t('Send to')} value={item.to} error={error('to')} disabled={lockedKey('to')} maxLength={1000}
          hint={t('Addresses, separated by commas, or an environment variable such as {example}. Add the answer to an email field to send it to the person who filled the form in.', { example: '$TEAM_EMAIL' })}
          fields={addresses} onInput={(value) => onChange({ to: value })} onInsert={(token, element) => insertInto('to', token, element)} />
        {addresses.some((field) => item.to.includes(`{field:${field.handle}}`)) && (
          <p class="qfb-hint">{t('Emails to a visitor’s address: at most {max} an hour to one address.', { max: config.confirmationCap })}</p>
        )}

        <div class="qfb-field">
          <Check id={`${id}-routed`} label={t('Also send it to people chosen by an answer')} checked={!!item.routes} disabled={lockedKey('routes') || routes.length === 0}
            onChange={(checked) => (checked ? setRouteField(routes[0]?.uid) : onChange({ routes: null }))} />
          {routes.length === 0 && <p class="qfb-hint">{t('Add a dropdown or radio buttons field first, such as “Department”.')}</p>}
          {item.routes && (
            <div class="qfb-n-routes">
              <label for={`${id}-route-field`}>{t('By the answer to')}</label>
              <div class="select">
                <select id={`${id}-route-field`} value={item.routes.field} disabled={lockedKey('routes')} onChange={(event) => setRouteField(event.currentTarget.value)}>
                  {!routeField && <option value={item.routes.field}>{t('A field that’s gone')}</option>}
                  {routes.map((field) => <option key={field.uid} value={field.uid}>{field.label || field.handle}</option>)}
                </select>
              </div>
              {error('routes.field') && <p class="qfb-error">{error('routes.field')}</p>}
              {error('routes.map') && <p class="qfb-error">{error('routes.map')}</p>}
              <table class="qfb-n-map">
                <thead><tr><th scope="col">{t('Answer')}</th><th scope="col">{t('Send to')}</th></tr></thead>
                <tbody>
                  {item.routes.map.map((route, index) => {
                    const option = (routeField?.settings?.options ?? []).find((candidate) => candidate.value === route.value);
                    const routeError = error(`routes.map.${index}.to`) ?? error(`routes.map.${index}`);
                    return (
                      <tr key={index}>
                        <th scope="row">{option?.label ?? route.value}</th>
                        <td>
                          <input class="text fullwidth" aria-label={t('Addresses for “{answer}”', { answer: option?.label ?? route.value })} value={route.to}
                            disabled={lockedKey('routes')} maxLength={1000} aria-invalid={routeError ? 'true' : undefined}
                            onInput={(event) => onChange({ routes: { ...item.routes, map: item.routes.map.map((other, i) => (i === index ? { ...other, to: event.currentTarget.value } : other)) } })} />
                          {routeError && <p class="qfb-error">{routeError}</p>}
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          )}
        </div>

        <AddressField id={`${id}-reply`} label={t('Reply-To')} value={item.replyTo} error={error('replyTo')} disabled={lockedKey('replyTo')} maxLength={255}
          hint={t('Optional. Where replies go: an address, or the answer to an email field.')}
          fields={addresses} onInput={(value) => onChange({ replyTo: value })} onInsert={(token, element) => onChange({ replyTo: token }) || element?.focus()} />

        <div class="qfb-n-from">
          <TextField id={`${id}-from-name`} label={t('From name')} value={item.fromName} error={error('fromName')} disabled={lockedKey('fromName')} maxLength={255}
            placeholder={config.defaultFrom.name} onInput={(value) => onChange({ fromName: value })} />
          <TextField id={`${id}-from-email`} label={t('From address')} value={item.fromEmail} error={error('fromEmail')} disabled={lockedKey('fromEmail')} maxLength={255}
            placeholder={config.defaultFrom.email} onInput={(value) => onChange({ fromEmail: value })} />
        </div>
        <p class="qfb-hint">{t('The From address is always yours. A visitor’s address can only go in Reply-To.')} {t('Empty, it’s the sender in Craft’s email settings.')}</p>
        <SenderCheck result={sender} />
      </fieldset>

      <fieldset class="qfb-n-section">
        <legend class="qfb-subheading">{t('What it says')}</legend>
        <div class="qfb-field">
          <label for={`${id}-subject`}>{t('Subject')}</label>
          <div class="qfb-n-inline">
            <input id={`${id}-subject`} class="text fullwidth" value={item.subject} maxLength={255} aria-invalid={error('subject') ? 'true' : undefined}
              onInput={(event) => onChange({ subject: event.currentTarget.value })} />
            <InsertMenu label={t('Insert an answer into the subject')} fields={fields} config={config}
              onPick={(token) => insertInto('subject', token, document.getElementById(`${id}-subject`))} />
          </div>
          {error('subject') && <p class="qfb-error">{error('subject')}</p>}
        </div>

        <div class="qfb-field">
          <label for={`${id}-body`}>{t('Message')}</label>
          <div class="qfb-n-format" role="toolbar" aria-label={t('Formatting')} aria-controls={`${id}-body`}>
            <button type="button" class="btn small" onClick={() => format('bold')} aria-label={t('Bold')}><strong>B</strong></button>
            <button type="button" class="btn small" onClick={() => format('italic')} aria-label={t('Italic')}><em>I</em></button>
            <button type="button" class="btn small" onClick={() => format('link')}>{t('Link')}</button>
            <button type="button" class="btn small" onClick={() => format('list')}>{t('List')}</button>
            <InsertMenu label={t('Insert an answer into the message')} fields={fields} config={config} all
              onPick={(token) => insertInto('body', token, body.current)} />
          </div>
          <textarea id={`${id}-body`} ref={body} class="text fullwidth qfb-n-body" rows={12} value={item.body} maxLength={config.emailLimits.body}
            aria-describedby={`${id}-body-text`} aria-invalid={error('body') ? 'true' : undefined} onInput={(event) => onChange({ body: event.currentTarget.value })} />
          <p class="qfb-instructions" id={`${id}-body-text`}>
            {t('{allAnswers} puts in every answer. **Bold**, _italic_, [a link](https://…) and lines that start with “- ” become formatting; answers are never read as formatting.')}
          </p>
          {error('body') && <p class="qfb-error">{error('body')}</p>}
        </div>

        <div class="qfb-field">
          <label for={`${id}-layout`}>{t('Email layout')}</label>
          <div class="select">
            <select id={`${id}-layout`} value={item.layout} onChange={(event) => onChange({ layout: event.currentTarget.value })}>
              <option value="">{t('The standard layout')}</option>
              {config.layouts.map((layout) => <option key={layout.handle} value={layout.handle}>{layout.name}</option>)}
              {item.layout && !config.layouts.some((layout) => layout.handle === item.layout) && <option value={item.layout}>{t('A layout that’s gone')}</option>}
            </select>
          </div>
          {error('layout') && <p class="qfb-error">{error('layout')}</p>}
        </div>

        <fieldset class="qfb-field">
          <legend class="qfb-label">{t('Attach')}</legend>
          <Check id={`${id}-pdf`} label={t('A PDF of the answers')} checked={item.attachPdf} disabled={lockedKey('attachPdf') || !doc.settings.storeData}
            onChange={(checked) => onChange({ attachPdf: checked })} />
          <Check id={`${id}-files`} label={t('Uploaded files')} checked={item.attachFiles} disabled={lockedKey('attachFiles') || !doc.settings.storeData}
            onChange={(checked) => onChange({ attachFiles: checked })} />
          <p class="qfb-hint">{doc.settings.storeData ? t('Up to {max} in all. Files past it are left out.', { max: config.attachmentLimit }) : t('A form that keeps no answers can’t attach them.')}</p>
          {(error('attachPdf') || error('attachFiles')) && <p class="qfb-error">{error('attachPdf') ?? error('attachFiles')}</p>}
        </fieldset>
      </fieldset>

      <fieldset class="qfb-n-section">
        <legend class="qfb-subheading">{t('When it’s sent')}</legend>
        <div class="qfb-radios" role="radiogroup" aria-label={t('When it’s sent')}>
          <label class="qfb-radio">
            <input type="radio" name={`${id}-when`} checked={!item.when} onChange={() => onChange({ when: null })} />
            {t('Every time the form is sent')}
          </label>
          <label class="qfb-radio">
            <input type="radio" name={`${id}-when`} checked={!!item.when} disabled={conditions.length === 0}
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
        <p class="qfb-hint">{t('Nothing is sent for answers caught as spam. If you mark one as not spam, its emails go then.')}</p>
      </fieldset>

      <div class="qfb-actions qfb-n-actions">
        <button type="button" class="btn" onClick={() => ask('quick-forms/builder/notification-preview')}>
          {config.canSeeAnswers ? t('Preview with a recent submission') : t('Preview')}
        </button>
        <button type="button" class="btn" disabled={!config.myEmail} onClick={() => ask('quick-forms/builder/test-email')}>{t('Send a test to me')}</button>
        <span class="qfb-toolbar__gap" />
        <button type="button" class="btn" disabled={locked} onClick={onRemove}>{t('Delete notification')}</button>
      </div>
      {!config.myEmail && <p class="qfb-hint">{t('Your account has no email address to send a test to.')}</p>}

      <Preview preview={preview} onClose={() => setPreview(null)} />
    </section>
  );
}

function TextField({ id, label, value, error, hint, disabled, maxLength, placeholder, onInput }) {
  return (
    <div class="qfb-field">
      <label for={id}>{label}</label>
      {hint && <p class="qfb-instructions" id={`${id}-text`}>{hint}</p>}
      <input id={id} class="text fullwidth" value={value} maxLength={maxLength} disabled={disabled} placeholder={placeholder}
        aria-describedby={hint ? `${id}-text` : undefined} aria-invalid={error ? 'true' : undefined} onInput={(event) => onInput(event.currentTarget.value)} />
      {error && <p class="qfb-error">{error}</p>}
    </div>
  );
}

/** A list of addresses, with a menu that adds the answer to an email field. */
function AddressField({ id, label, value, error, hint, disabled, maxLength, fields, onInput, onInsert }) {
  const input = useRef(null);
  return (
    <div class="qfb-field">
      <label for={id}>{label}</label>
      <p class="qfb-instructions" id={`${id}-text`}>{hint}</p>
      <div class="qfb-n-inline">
        <input id={id} ref={input} class="text fullwidth" value={value} maxLength={maxLength} disabled={disabled} aria-describedby={`${id}-text`}
          aria-invalid={error ? 'true' : undefined} onInput={(event) => onInput(event.currentTarget.value)} />
        {fields.length > 0 && (
          <div class="select">
            <select aria-label={t('Add the answer to an email field to “{label}”', { label })} value="" disabled={disabled}
              onChange={(event) => { const token = event.currentTarget.value; event.currentTarget.value = ''; if (token) { onInsert(token, input.current); } }}>
              <option value="">{t('Add an answer…')}</option>
              {fields.map((field) => <option key={field.uid} value={`{field:${field.handle}}`}>{field.label || field.handle}</option>)}
            </select>
          </div>
        )}
      </div>
      {error && <p class="qfb-error">{error}</p>}
    </div>
  );
}

/** A menu of placeholders: the answers, and the form's, site's and submission's details. */
function InsertMenu({ label, fields, config, all = false, onPick }) {
  return (
    <div class="select">
      <select aria-label={label} value="" onChange={(event) => { const token = event.currentTarget.value; event.currentTarget.value = ''; if (token) { onPick(token); } }}>
        <option value="">{t('Insert…')}</option>
        {all && <option value="{allAnswers}">{t('All the answers')}</option>}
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

function SenderCheck({ result }) {
  if (!result) {
    return null;
  }
  if (result.loading) {
    return <p class="qfb-hint" role="status">{t('Checking the sender’s domain…')}</p>;
  }
  if (!result.verdict) {
    return null;
  }
  return (
    <div class={`qfb-n-sender qfb-n-sender--${result.verdict}`} role="status">
      <p><strong>{result.summary}</strong></p>
      {result.notes.length > 0 && <ul>{result.notes.map((note, i) => <li key={i}>{note}</li>)}</ul>}
      <p class="qfb-hint">SPF {result.spf ? '✓' : '✗'} · DKIM {result.dkim.length > 0 ? '✓' : '?'} · DMARC {result.dmarc ? `✓ (${result.dmarcPolicy ?? '?'})` : '✗'}</p>
    </div>
  );
}

function Preview({ preview, onClose }) {
  if (!preview) {
    return null;
  }
  if (preview.loading) {
    return <p class="qfb-hint" role="status">{t('Working…')}</p>;
  }
  if (preview.message) {
    return (
      <div class={`qfb-notice qfb-notice--${preview.failed ? 'error' : 'success'}`} role={preview.failed ? 'alert' : 'status'}>
        <p>{preview.message}</p>
        {preview.errors && <ul class="qfb-notice__list">{Object.values(preview.errors).map((message, i) => <li key={i}>{message}</li>)}</ul>}
        <button type="button" class="qfb-notice__close" onClick={onClose} aria-label={t('Close')}>×</button>
      </div>
    );
  }
  const { data } = preview;
  return (
    <section class="qfb-n-preview" aria-labelledby="qfb-n-preview-title">
      <div class="qfb-n-preview__head">
        <h3 id="qfb-n-preview-title" class="qfb-subheading">{t('Preview')}</h3>
        <button type="button" class="btn small" onClick={onClose}>{t('Close')}</button>
      </div>
      <p class="qfb-hint">{data.source}</p>
      <dl class="qfb-n-preview__meta">
        <dt>{t('From')}</dt><dd>{data.from}</dd>
        <dt>{t('To')}</dt><dd>{data.to.join(', ') || t('No one: the answers gave no address.')}</dd>
        {data.replyTo && <><dt>{t('Reply-To')}</dt><dd>{data.replyTo}</dd></>}
        <dt>{t('Subject')}</dt><dd>{data.subject}</dd>
      </dl>
      <iframe class="qfb-n-preview__frame" title={t('The email’s message')} sandbox="" srcdoc={data.html} />
    </section>
  );
}
