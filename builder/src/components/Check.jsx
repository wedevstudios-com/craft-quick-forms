/**
 * A checkbox with Craft's look: Craft hides `input.checkbox` and draws the box on the `<label>` that follows it, so the
 * label can't wrap the input.
 */
export function Check({ id, label, checked, disabled, onChange }) {
  return (
    <div class="qfb-checkline">
      <input id={id} type="checkbox" class="checkbox" checked={checked} disabled={disabled} onChange={(event) => onChange(event.currentTarget.checked)} />
      <label for={id}>{label}</label>
    </div>
  );
}
