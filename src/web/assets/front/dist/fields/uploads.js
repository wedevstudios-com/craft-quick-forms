/*!
 * Quick Forms: upload fields. The core loads this only for a form that has one.
 *
 * Each file is sent on its own as the visitor picks it, with the form's stamp, and the server checks it and keeps
 * it until the form is sent. The page keeps only a token for each, in a hidden input, which the form's post holds:
 * files that are checked once needn't go again with each page, and a resume link can bring them back. Each file
 * shows with a Remove button. Without this script, files go with the form's post.
 */

/**
 * @param {string} template
 * @param {Record<string, string>} values
 */
function fill(template, values) {
  return String(template ?? '').replace(/\{(\w+)\}/g, (match, name) => (name in values ? values[name] : match));
}

/**
 * Shows a message as the field's error, or takes it away, without touching the rest of the form.
 *
 * @param {Element} wrapper
 * @param {HTMLInputElement} input
 * @param {{classes: Record<string, string>, text: Record<string, string>}} config
 * @param {string} message
 */
function fieldError(wrapper, input, config, message) {
  const error = wrapper.querySelector('[data-qf-error]');
  if (!error) {
    return;
  }
  error.replaceChildren();
  if (message) {
    const prefix = document.createElement('span');
    prefix.className = config.classes.visuallyHidden ?? '';
    prefix.textContent = config.text.error ?? '';
    error.append(prefix, ` ${message}`);
  }
  error.hidden = !message;
  const ids = (input.getAttribute('aria-describedby') ?? '').split(/\s+/).filter((id) => id !== '' && id !== error.id);
  if (message) {
    ids.push(error.id);
    input.setAttribute('aria-invalid', 'true');
  } else {
    input.removeAttribute('aria-invalid');
  }
  input.setAttribute('aria-describedby', ids.join(' '));
  for (const name of String(config.classes.inputInvalid ?? '').split(/\s+/).filter(Boolean)) {
    input.classList.toggle(name, Boolean(message));
  }
}

/**
 * @param {HTMLFormElement} form
 * @param {{request: Function, announce: Function, json: Function, context: () => Promise<object|null>, config: {classes: Record<string, string>, text: Record<string, string>}}} api
 * @param {HTMLInputElement} input
 */
function enhance(form, api, input) {
  const wrapper = input.closest('[data-qf-field]');
  const list = wrapper?.querySelector('[data-qf-files]');
  if (!wrapper || !list) {
    return;
  }
  const options = api.json(input.dataset.qfUpload);
  const text = options.text ?? {};
  const { classes } = api.config;
  const handle = wrapper.dataset.qfField ?? '';
  // The input's files no longer go with the post: the tokens do.
  const name = (input.getAttribute('name') ?? `${handle}[]`).replace(/\[\]$/, '');
  input.removeAttribute('name');
  input.required = false;

  const count = () => list.querySelectorAll('[data-qf-file]').length;
  const update = () => {
    list.hidden = count() === 0;
    form.dispatchEvent(new Event('input', { bubbles: true }));
  };

  /**
   * @param {{token: string, name: string, size: string}} file
   */
  const add = (file) => {
    const item = document.createElement('li');
    item.className = classes.fileItem ?? '';
    item.dataset.qfFile = '';
    item.dataset.qfName = file.name;
    const label = document.createElement('span');
    const fileName = document.createElement('span');
    fileName.className = classes.fileName ?? '';
    fileName.textContent = file.name;
    label.append(fileName, ` (${file.size})`);
    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = classes.secondaryButton ?? '';
    const hidden = document.createElement('span');
    hidden.className = classes.visuallyHidden ?? '';
    hidden.textContent = ` ${file.name}`;
    remove.append(text.remove ?? 'Remove', hidden);
    const token = document.createElement('input');
    token.type = 'hidden';
    token.name = `${name}[]`;
    token.value = file.token;
    remove.addEventListener('click', () => {
      const next = item.nextElementSibling?.querySelector('button') ?? item.previousElementSibling?.querySelector('button') ?? input;
      item.remove();
      api.request(form, 'discard', { 'qf[field]': handle, 'qf[token]': file.token });
      update();
      api.announce(form, fill(text.removed, { name: file.name }));
      next.focus();
    });
    item.append(label, remove, token);
    list.append(item);
    update();
  };

  // Files kept after a post without the script come as ticked boxes: show them like the others.
  for (const item of [...list.querySelectorAll('[data-qf-file]')]) {
    const box = item.querySelector('input[type="checkbox"]');
    item.remove();
    if (!box || box.checked) {
      add({ token: item.dataset.qfToken ?? '', name: item.dataset.qfName ?? '', size: item.dataset.qfSize ?? '' });
    }
  }
  update();

  /**
   * @param {File} file
   * @returns {Promise<string>} An error, or nothing
   */
  const send = async (file) => {
    const extension = file.name.includes('.') ? file.name.split('.').pop().toLowerCase() : '';
    if (!(options.extensions ?? []).includes(extension)) {
      return fill(text.wrongType, { name: file.name });
    }
    if (file.size > Number(options.bytes ?? Infinity)) {
      return fill(text.tooBig, { name: file.name });
    }
    api.announce(form, fill(text.sending, { name: file.name }));
    input.setAttribute('aria-busy', 'true');
    try {
      const context = await api.context();
      const result = context?.stamp
        ? await api.request(form, 'upload', { 'qf[field]': handle, 'qf[stamp]': context.stamp, file })
        : null;
      if (!result?.success) {
        return typeof result?.message === 'string' && result.message !== '' ? result.message : fill(text.failed, { name: file.name });
      }
      add({ token: result.token, name: result.name, size: result.size });
      api.announce(form, fill(text.sent, { name: result.name }));
      return '';
    } finally {
      input.removeAttribute('aria-busy');
    }
  };

  input.addEventListener('change', async () => {
    const files = [...(input.files ?? [])];
    input.value = '';
    if (!files.length) {
      return;
    }
    if (count() + files.length > Number(options.max ?? 1)) {
      fieldError(wrapper, input, api.config, text.tooMany ?? '');
      return;
    }
    const errors = [];
    for (const file of files) {
      const error = await send(file);
      if (error) {
        errors.push(error);
      }
    }
    fieldError(wrapper, input, api.config, errors.join(' '));
    if (errors.length) {
      api.announce(form, errors.join(' '));
    }
  });

  // Answers brought back by a resume link.
  wrapper.addEventListener('qf:setfiles', (event) => {
    list.replaceChildren();
    for (const file of event.detail?.files ?? []) {
      if (file && typeof file.token === 'string') {
        add(file);
      }
    }
    update();
  });

  // Files chosen before this script took the field over, on a slow connection: send them now, or they're lost.
  if (input.files?.length) {
    input.dispatchEvent(new Event('change'));
  }
}

/**
 * @param {HTMLFormElement} form
 * @param {object} api
 */
export function init(form, api) {
  for (const input of form.querySelectorAll('input[type="file"][data-qf-upload]')) {
    enhance(form, api, input);
  }
}
