/*!
 * Quick Forms: answers from the page's address. The core loads this only for a form that uses it.
 *
 * Fields with a pre-fill parameter take their answer from the page's URL (`?topic=billing`), and the form keeps the
 * URL parameters it's set to capture (the utm_ ones, and any it lists) with the submission. Both happen in the
 * browser, so pages can still be cached for everyone. Nothing is stored in the browser.
 */

/**
 * Sets a field's inputs to answers. Text goes in as it is; choices are checked or chosen when they match.
 *
 * @param {Element} wrapper The field's element
 * @param {string[]} values
 */
export function setField(wrapper, values) {
  const controls = [...wrapper.querySelectorAll('input, select, textarea')];
  for (const control of controls) {
    if (control instanceof HTMLInputElement && (control.type === 'checkbox' || control.type === 'radio')) {
      // A consent box (no list of choices) is checked by a yes.
      const single = control.type === 'checkbox' && !control.name.endsWith('[]');
      control.checked = single ? ['1', 'true', 'yes', 'on'].includes(String(values[0] ?? '').toLowerCase()) : values.includes(control.value);
    } else if (control instanceof HTMLSelectElement) {
      for (const option of control.options) {
        option.selected = control.multiple ? values.includes(option.value) : option.value === values[0];
      }
    } else if (control instanceof HTMLInputElement && control.type === 'file') {
      continue;
    } else if ('value' in control) {
      control.value = values[0] ?? '';
    }
  }
}

/**
 * @param {HTMLFormElement} form
 */
export function init(form) {
  const params = new URLSearchParams(window.location.search);
  // After a post without JavaScript, the form shows what was sent: leave it.
  const summary = form.querySelector('[data-qf-summary]');
  const posted = summary instanceof HTMLElement && !summary.hidden;
  let filled = false;
  if (!posted) {
    for (const wrapper of form.querySelectorAll('[data-qf-prefill]')) {
      const name = wrapper.getAttribute('data-qf-prefill') ?? '';
      if (!params.has(name)) {
        continue;
      }
      const values = params.getAll(name).flatMap((value) => (wrapper.querySelector('[name$="[]"]') ? value.split(',') : [value])).map((value) => value.trim().slice(0, 5000));
      setField(wrapper, values);
      filled = true;
    }
  }
  for (const name of (form.getAttribute('data-qf-capture') ?? '').split(',').filter(Boolean)) {
    const value = params.get(name);
    if (value === null || value.trim() === '') {
      continue;
    }
    const input = document.createElement('input');
    input.type = 'hidden';
    input.name = `qf[params][${name}]`;
    input.value = value.slice(0, 500);
    form.append(input);
  }
  if (filled) {
    form.dispatchEvent(new Event('input', { bubbles: true }));
  }
}
