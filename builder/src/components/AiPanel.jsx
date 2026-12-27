import { useEffect, useRef, useState } from 'preact/hooks';
import { post } from '../api.js';
import { t } from '../i18n.js';

/**
 * Asks AI to change the form. What comes back is shown as a list of changes; nothing changes until "Apply", which
 * is one step that Undo takes back. A form changed while AI was answering is asked about again.
 */
export function AiPanel({ config, doc, onApply, onClose }) {
  const [request, setRequest] = useState('');
  const [busy, setBusy] = useState(false);
  const [result, setResult] = useState(null);
  const [error, setError] = useState('');
  const title = useRef(null);
  const asked = useRef(null);
  useEffect(() => title.current?.focus(), []);

  const ask = async (event) => {
    event.preventDefault();
    setBusy(true);
    setError('');
    setResult(null);
    asked.current = doc;
    const { ok, data } = await post(config, 'quick-forms/ai/change', { formId: String(config.formId), document: doc, request });
    setBusy(false);
    if (ok && data.success) {
      setResult(data);
    } else {
      setError(data.message || t('AI gave no answer. Try again in a moment.'));
    }
  };
  const apply = () => {
    if (asked.current !== doc) {
      setResult(null);
      setError(t('The form changed while AI was answering. Ask again.'));
      return;
    }
    onApply(result.document);
    setResult(null);
    setRequest('');
  };

  return (
    <section id="qfb-ai" class="qfb-ai" aria-labelledby="qfb-ai-title">
      <h2 id="qfb-ai-title" tabIndex={-1} ref={title}>{t('Ask AI to change the form')}</h2>
      <form onSubmit={ask}>
        <label for="qfb-ai-request">{t('What should change?')}</label>
        <textarea id="qfb-ai-request" class="text fullwidth" rows={3} maxLength={4000} value={request} aria-describedby="qfb-ai-help" onInput={(event) => setRequest(event.currentTarget.value)} />
        <p id="qfb-ai-help" class="light">{t('Such as “Add a phone number after the email, and make the message optional.” Nothing changes until you apply it, and Undo takes it back.')}</p>
        <button type="submit" class="btn" disabled={busy || request.trim() === ''}>{t('Ask')}</button>
      </form>
      <p role="status" class="light">{busy ? t('Asking AI. This can take up to a minute.') : ''}</p>
      {error && <p class="error" role="alert">{error}</p>}
      {result && (
        <div class="qfb-ai__result">
          {result.note && <p>{result.note}</p>}
          {result.changes.length > 0 ? <ul>{result.changes.map((change) => <li key={change}>{change}</li>)}</ul> : <p>{t('Nothing would change.')}</p>}
          <button type="button" class="btn submit" disabled={result.changes.length === 0} onClick={apply}>{t('Apply')}</button>
          <button type="button" class="btn" onClick={() => setResult(null)}>{t('Discard')}</button>
        </div>
      )}
      <button type="button" class="qfb-notice__close" onClick={onClose} aria-label={t('Close')}>×</button>
    </section>
  );
}
