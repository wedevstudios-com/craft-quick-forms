/*!
 * Quick Forms: the front-end core. No dependencies.
 *
 * Enhances every form that Quick Forms rendered (`form[data-qf]`): it asks for the form's context when the
 * visitor starts it, sends the form without a page load, shows errors next to fields and in a summary, moves
 * focus to what changed, and loads a field type's own module only when the form has that type. Without it,
 * forms still work: they post to their page, which shows the result.
 */

const enhanced = new WeakSet();

/**
 * Enhances the forms in a part of the page. Safe to call again, for example after loading content by Ajax.
 *
 * @param {ParentNode} [root]
 */
export function init(root = document) {
  for (const form of root.querySelectorAll('form[data-qf]')) {
    if (!enhanced.has(form)) {
      enhanced.add(form);
      enhance(form);
    }
  }
}

/**
 * A success message as paragraphs of lines: a blank line starts a paragraph.
 *
 * @param {string} text
 * @returns {string[][]}
 */
export function paragraphs(text) {
  return String(text ?? '')
    .replace(/\r\n?/g, '\n')
    .trim()
    .split(/\n\s*\n/)
    .map((paragraph) => paragraph.trim())
    .filter((paragraph) => paragraph !== '')
    .map((paragraph) => paragraph.split('\n').map((line) => line.trim()));
}

/**
 * The names of the field modules a form asks for, without anything that isn't a plain name.
 *
 * @param {string|undefined} list
 * @returns {string[]}
 */
export function moduleNames(list) {
  return [...new Set(String(list ?? '').split(',').map((name) => name.trim()))].filter((name) => /^[a-z0-9-]+$/.test(name));
}

/**
 * Reads JSON from a data attribute, or an empty object.
 *
 * @param {string|undefined} value
 */
function json(value) {
  try {
    const parsed = JSON.parse(value ?? '{}');
    return parsed && typeof parsed === 'object' ? parsed : {};
  } catch {
    return {};
  }
}

/**
 * @param {HTMLFormElement} form
 */
function enhance(form) {
  const config = {
    context: form.dataset.qfContext ?? '',
    classes: json(form.dataset.qfClasses),
    text: json(form.dataset.qfText),
  };
  /** @type {Promise<object|null>|null} */
  let context = null;
  const start = () => {
    context ??= fetch(config.context, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then((response) => (response.ok ? response.json() : null))
      .catch(() => null)
      .then((result) => {
        if (!result) {
          // Ask again next time.
          context = null;
        }
        return result;
      });
    return context;
  };

  form.noValidate = true;
  form.addEventListener('focusin', start, { once: true });
  form.addEventListener('submit', (event) => {
    event.preventDefault();
    send(form, config, start);
  });

  for (const name of moduleNames(form.dataset.qfModules)) {
    import(new URL(`./fields/${name}.js`, import.meta.url).href)
      .then((module) => module.init?.(form))
      .catch(() => {});
  }

  // After a post without JavaScript, the page shows the errors: start there.
  const summary = form.querySelector('[data-qf-summary]');
  if (summary instanceof HTMLElement && !summary.hidden) {
    summary.focus();
  }
}

/**
 * @param {HTMLFormElement} form
 * @param {{context: string, classes: Record<string, string>, text: Record<string, string>}} config
 * @param {() => Promise<object|null>} start
 */
async function send(form, config, start) {
  if (form.dataset.qfBusy) {
    return;
  }
  form.dataset.qfBusy = '1';
  const button = form.querySelector('[type="submit"]');
  button?.setAttribute('aria-disabled', 'true');
  announce(form, config.text.sending ?? '');

  try {
    const context = await start();
    const data = new FormData(form);
    if (context?.stamp) {
      data.set('qf[stamp]', context.stamp);
    }
    if (context?.csrf?.name) {
      data.set(context.csrf.name, context.csrf.value);
    }
    // Not `form.action`: the form has an input named `action`, which that property would return.
    const response = await fetch(form.getAttribute('action') || window.location.href, {
      method: 'POST',
      body: data,
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
    });
    const result = await response.json().catch(() => null);
    if (!result || typeof result !== 'object') {
      throw new Error(`Unexpected response ${response.status}`);
    }
    if (result.success) {
      if (typeof result.redirect === 'string' && result.redirect !== '') {
        window.location.assign(result.redirect);
        return;
      }
      showSuccess(form, config, result.message ?? '');
      return;
    }
    showErrors(form, config, result.message ?? config.text.failed ?? '', result.errors ?? {});
  } catch {
    showErrors(form, config, config.text.failed ?? '', {});
  } finally {
    delete form.dataset.qfBusy;
    button?.removeAttribute('aria-disabled');
    announce(form, '');
  }
}

/**
 * @param {HTMLFormElement} form
 * @param {string} message
 */
function announce(form, message) {
  const status = form.querySelector('[data-qf-status]');
  if (status) {
    status.textContent = message;
  }
}

/**
 * @param {Element} element
 * @param {string|undefined} classes
 * @param {boolean} on
 */
function toggleClasses(element, classes, on) {
  for (const name of String(classes ?? '').split(/\s+/).filter(Boolean)) {
    element.classList.toggle(name, on);
  }
}

/**
 * Adds or removes an ID from an element's `aria-describedby`.
 *
 * @param {Element} element
 * @param {string} id
 * @param {boolean} on
 */
function describedBy(element, id, on) {
  const ids = (element.getAttribute('aria-describedby') ?? '').split(/\s+/).filter((item) => item !== '' && item !== id);
  if (on) {
    ids.push(id);
  }
  if (ids.length) {
    element.setAttribute('aria-describedby', ids.join(' '));
  } else {
    element.removeAttribute('aria-describedby');
  }
}

/**
 * @param {HTMLFormElement} form
 * @param {{classes: Record<string, string>, text: Record<string, string>}} config
 * @param {string} title
 * @param {Record<string, string[]>} errors Messages by field handle
 */
function showErrors(form, config, title, errors) {
  const { classes, text } = config;
  const links = [];
  for (const field of form.querySelectorAll('[data-qf-field]')) {
    const messages = Array.isArray(errors[field.dataset.qfField]) ? errors[field.dataset.qfField] : [];
    const invalid = messages.length > 0;
    const error = field.querySelector('[data-qf-error]');
    const group = field.querySelector('fieldset');
    toggleClasses(field, classes.fieldInvalid, invalid);
    for (const control of field.querySelectorAll('[data-qf-control]')) {
      toggleClasses(control, classes.inputInvalid, invalid);
      if (invalid) {
        control.setAttribute('aria-invalid', 'true');
      } else {
        control.removeAttribute('aria-invalid');
      }
      if (error && !group) {
        describedBy(control, error.id, invalid);
      }
    }
    if (error) {
      error.replaceChildren();
      for (const message of messages) {
        const prefix = document.createElement('span');
        prefix.className = classes.visuallyHidden ?? '';
        prefix.textContent = text.error ?? '';
        error.append(prefix, ` ${message} `);
      }
      error.hidden = !invalid;
      if (group) {
        describedBy(group, error.id, invalid);
      }
    }
    if (invalid) {
      for (const message of messages) {
        links.push({ href: `#${field.dataset.qfFocus ?? ''}`, message });
      }
    }
  }

  const summary = form.querySelector('[data-qf-summary]');
  if (!(summary instanceof HTMLElement)) {
    return;
  }
  const heading = summary.querySelector('[data-qf-summary-title]');
  if (heading && title) {
    heading.textContent = title;
  }
  const list = summary.querySelector('[data-qf-summary-list]');
  if (list) {
    list.replaceChildren(
      ...links.map(({ href, message }) => {
        const item = document.createElement('li');
        const link = document.createElement('a');
        if (config.classes.summaryLink) {
          link.className = config.classes.summaryLink;
        }
        link.href = href;
        link.textContent = message;
        item.append(link);
        return item;
      }),
    );
  }
  summary.hidden = false;
  summary.focus();
}

/**
 * Replaces the form with its success message, and moves focus to it.
 *
 * @param {HTMLFormElement} form
 * @param {{classes: Record<string, string>}} config
 * @param {string} message
 */
function showSuccess(form, config, message) {
  const success = document.createElement('div');
  success.className = config.classes.success ?? '';
  success.tabIndex = -1;
  success.dataset.qfSuccess = '';
  for (const lines of paragraphs(message)) {
    const paragraph = document.createElement('p');
    lines.forEach((line, index) => {
      if (index > 0) {
        paragraph.append(document.createElement('br'));
      }
      paragraph.append(line);
    });
    success.append(paragraph);
  }
  const root = form.closest('[data-qf-root]') ?? form.parentElement;
  if (root && root !== form) {
    root.replaceChildren(success);
  } else {
    form.replaceWith(success);
  }
  success.focus();
}

if (typeof document !== 'undefined') {
  globalThis.QuickForms = { init };
  init();
}
