import { useLayoutEffect, useRef } from 'preact/hooks';
import { t } from '../i18n.js';

/** What the accessibility check found, with a way to each field and a one-click fix where there is one. */
export function CheckPanel({ findings, onClose, onGo, onFix }) {
  const heading = useRef(null);
  useLayoutEffect(() => heading.current?.focus(), []);

  return (
    <section class="qfb-check" id="qfb-check" aria-labelledby="qfb-check-title" onKeyDown={(event) => { if (event.key === 'Escape') { onClose(); } }}>
      <h2 id="qfb-check-title" class="qfb-heading" tabIndex={-1} ref={heading}>
        {t('Accessibility check')}
      </h2>
      {findings.length === 0 ? (
        <p>{t('Nothing found. The check looks for missing labels, placeholders used as labels, missing autocomplete, colour used alone, headings that skip a level and captchas with puzzles.')}</p>
      ) : (
        <>
          <p>{findings.length === 1 ? t('One thing to look at. It doesn’t stop you saving.') : t('{count} things to look at. They don’t stop you saving.', { count: findings.length })}</p>
          <ul class="qfb-check__list">
            {findings.map((finding) => (
              <li key={finding.id}>
                <p>{t(finding.message, finding.params)}</p>
                <p class="qfb-actions">
                  {finding.fix && finding.fix.settings?.autocomplete && (
                    <button type="button" class="btn small" onClick={() => onFix(finding)}>{t('Set autocomplete to “{value}”', { value: finding.fix.settings.autocomplete })}</button>
                  )}
                  {finding.fix && finding.fix.hideLabel === false && (
                    <button type="button" class="btn small" onClick={() => onFix(finding)}>{t('Show the label')}</button>
                  )}
                  {finding.fix && finding.fix.settings?.level && (
                    <button type="button" class="btn small" onClick={() => onFix(finding)}>{t('Use level {level}', { level: finding.fix.settings.level })}</button>
                  )}
                  {finding.uid && <button type="button" class="btn small" onClick={() => onGo(finding.uid)}>{t('Go to the field')}</button>}
                </p>
              </li>
            ))}
          </ul>
        </>
      )}
      <button type="button" class="btn small" onClick={onClose}>{t('Close the check')}</button>
    </section>
  );
}
