/**
 * The form builder. Phase 0 only proves the build: the real canvas, field list and settings panel come with
 * phase 4.
 */
export function App({ config }) {
  const t = config.messages || {};

  return (
    <div class="qf-builder">
      <p class="qf-builder__note">{t.loading || 'The builder is ready.'}</p>
    </div>
  );
}
