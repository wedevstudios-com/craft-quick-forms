import { useEffect, useLayoutEffect, useRef, useState } from 'preact/hooks';
import { post } from '../api.js';
import { t } from '../i18n.js';
import { fieldsOf } from '../model.js';

/** A modal dialog, with the browser's own focus trap and Escape. Focus goes back where it was when it closes. */
export function Dialog({ title, onClose, children, wide }) {
  const dialog = useRef(null);
  useLayoutEffect(() => {
    const opener = document.activeElement;
    const element = dialog.current;
    element?.showModal();
    return () => {
      // While it's open, everything else is inert: close it first, or focus can't go back.
      if (element?.open) {
        element.close();
      }
      opener?.focus?.();
    };
  }, []);
  return (
    <dialog class={`qfb-dialog${wide ? ' qfb-dialog--wide' : ''}`} ref={dialog} aria-labelledby="qfb-dialog-title" onClose={onClose} onCancel={(event) => { event.preventDefault(); onClose(); }}>
      <div class="qfb-dialog__head">
        <h2 id="qfb-dialog-title" class="qfb-heading">{title}</h2>
        <button type="button" class="btn small" onClick={onClose}>{t('Close')}</button>
      </div>
      {children}
    </dialog>
  );
}

const SIZES = [
  ['desktop', 1200],
  ['tablet', 768],
  ['phone', 375],
];

/**
 * The form as a visitor sees it, in the plain theme, at three widths. The page comes from the server and is shown
 * in a frame that runs no scripts and sends nothing.
 */
export function PreviewDialog({ config, doc, onClose }) {
  const [size, setSize] = useState('desktop');
  const [html, setHtml] = useState(null);
  const [error, setError] = useState(null);
  const [answers, setAnswers] = useState({});
  const [applied, setApplied] = useState({});
  const names = { desktop: t('Desktop'), tablet: t('Tablet'), phone: t('Phone') };
  const hasRules = (doc.rules ?? []).length > 0 || fieldsOf(doc).some(({ field }) => config.types[field.type]?.computed);
  // Test answers for the fields that rules and calculations can look at.
  const testable = fieldsOf(doc).map(({ field }) => field)
    .filter((field) => ['text', 'number', 'date', 'choice', 'list', 'bool'].includes(config.types[field.type]?.kind) && !config.types[field.type]?.computed && field.type !== 'hidden');

  useEffect(() => {
    let current = true;
    setHtml(null);
    post(config, 'quick-forms/builder/preview', { formId: String(config.formId), document: JSON.stringify(doc), answers: JSON.stringify(applied) }).then(({ ok, data }) => {
      if (!current) {
        return;
      }
      if (ok) {
        setHtml(data.html);
      } else {
        setError(data.errors ? t('Fix the settings the save would refuse, then preview again.') : (data.message ?? t('The preview couldn’t be made.')));
      }
    });
    return () => {
      current = false;
    };
  }, [applied]);

  const answer = (field) => {
    const kind = config.types[field.type].kind;
    const id = `qfb-test-${field.uid}`;
    const set = (value) => setAnswers({ ...answers, [field.handle]: value });
    const value = answers[field.handle];
    const options = field.settings?.options ?? [];
    if (kind === 'bool') {
      return (
        <div class="qfb-field qfb-field--check" key={field.uid}>
          <input id={id} type="checkbox" class="checkbox" checked={value === '1'} onChange={(event) => set(event.currentTarget.checked ? '1' : '')} />
          <label for={id}>{field.label || field.handle}</label>
        </div>
      );
    }
    if (kind === 'list') {
      const chosen = Array.isArray(value) ? value : [];
      return (
        <fieldset class="qfb-field" key={field.uid}>
          <legend class="qfb-label">{field.label || field.handle}</legend>
          {options.map((option, i) => (
            <label key={i} class="qfb-radio">
              <input type="checkbox" class="checkbox" checked={chosen.includes(option.value)}
                onChange={(event) => set(event.currentTarget.checked ? [...chosen, option.value] : chosen.filter((item) => item !== option.value))} />
              {option.label}
            </label>
          ))}
        </fieldset>
      );
    }
    return (
      <div class="qfb-field" key={field.uid}>
        <label for={id}>{field.label || field.handle}</label>
        {kind === 'choice' ? (
          <div class="select fullwidth">
            <select id={id} value={value ?? ''} onChange={(event) => set(event.currentTarget.value)}>
              <option value="">{t('No answer')}</option>
              {options.map((option, i) => <option key={i} value={option.value}>{option.label}</option>)}
            </select>
          </div>
        ) : (
          <input id={id} class="text fullwidth" type={kind === 'date' ? 'date' : kind === 'number' ? 'number' : 'text'} step={kind === 'number' ? 'any' : undefined}
            value={value ?? ''} onInput={(event) => set(event.currentTarget.value)} />
        )}
      </div>
    );
  };

  return (
    <Dialog title={t('Preview')} onClose={onClose} wide>
      <div class="qfb-sizes" role="group" aria-label={t('Width')}>
        {SIZES.map(([name, width]) => (
          <button key={name} type="button" class={`btn small${size === name ? ' active' : ''}`} aria-pressed={size === name ? 'true' : 'false'} onClick={() => setSize(name)}>
            {names[name]} · {t('{width} px', { width })}
          </button>
        ))}
      </div>
      <p class="qfb-hint">{t('Shown in the plain theme. Your site’s own styles may change how it looks. Nothing is sent from the preview.')}</p>
      {hasRules && testable.length > 0 && (
        <details class="qfb-details qfb-test">
          <summary>{t('Try answers')}</summary>
          <p class="qfb-hint">{t('See what shows, and what calculations come to, for some answers. Every page shows at once here.')}</p>
          <form class="qfb-test__form" onSubmit={(event) => { event.preventDefault(); setApplied({ ...answers }); }}>
            {testable.map(answer)}
            <div class="qfb-actions">
              <button type="submit" class="btn small submit">{t('Show with these answers')}</button>
              <button type="button" class="btn small" onClick={() => { setAnswers({}); setApplied({}); }}>{t('Clear the answers')}</button>
            </div>
          </form>
        </details>
      )}
      {error && <p class="qfb-error" role="alert">{error}</p>}
      {!error && html === null && <p role="status">{t('Loading the preview…')}</p>}
      {html !== null && (
        <div class="qfb-preview">
          <iframe
            title={t('Preview of the form')}
            sandbox=""
            srcdoc={html}
            style={{ width: `${SIZES.find(([name]) => name === size)[1]}px` }}
          />
        </div>
      )}
    </Dialog>
  );
}

/** Every saved version of the form, with who saved it, and a way back to any of them. */
export function HistoryDialog({ config, dirty, onClose, onRestored }) {
  const [versions, setVersions] = useState(null);
  const [current, setCurrent] = useState(null);
  const [message, setMessage] = useState(null);

  useEffect(() => {
    post(config, 'quick-forms/builder/versions', { formId: String(config.formId) }).then(({ ok, data }) => {
      if (ok) {
        setVersions(data.versions);
        setCurrent(data.current);
      } else {
        setMessage(data.message ?? t('The versions couldn’t be loaded.'));
      }
    });
  }, []);

  const restore = async (num) => {
    if (dirty && !window.confirm(t('Restoring a version loses your unsaved changes. Restore version {num}?', { num }))) {
      return;
    }
    setMessage(t('Restoring…'));
    const { ok, data } = await post(config, 'quick-forms/forms/restore-version', { formId: String(config.formId), num: String(num) });
    if (ok) {
      onRestored();
    } else {
      setMessage(data.message ?? t('The version couldn’t be restored.'));
    }
  };

  return (
    <Dialog title={t('History')} onClose={onClose}>
      <p class="qfb-hint">{t('Each save keeps a version. Restoring one saves a copy of it as the newest, so nothing is lost.')}</p>
      {message && <p role="status">{message}</p>}
      {versions === null && !message && <p role="status">{t('Loading the versions…')}</p>}
      {versions && (
        <table class="data fullwidth qfb-versions">
          <caption class="qfb-visually-hidden">{t('Versions')}</caption>
          <thead>
            <tr>
              <th scope="col">{t('Version')}</th>
              <th scope="col">{t('Saved')}</th>
              <th scope="col">{t('By')}</th>
              <th scope="col">{t('Note')}</th>
              <th scope="col"><span class="qfb-visually-hidden">{t('Actions')}</span></th>
            </tr>
          </thead>
          <tbody>
            {versions.map((version) => (
              <tr key={version.num}>
                <th scope="row">{version.num}</th>
                <td>{version.date}</td>
                <td>{version.by}</td>
                <td>{version.note}</td>
                <td>
                  {version.num === current
                    ? <span class="qfb-light">{t('Current')}</span>
                    : <button type="button" class="btn small" onClick={() => restore(version.num)}>{t('Restore')}<span class="qfb-visually-hidden"> {t('version {num}', { num: version.num })}</span></button>}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </Dialog>
  );
}
