/*!
 * Quick Forms: the front-end core. No dependencies.
 *
 * Enhances every form that Quick Forms rendered (`form[data-qf]`): it asks for the form's context when the
 * visitor starts it, solves the form's proof of work while the visitor fills it in, sends the form without a page
 * load, shows errors next to fields and in a summary, moves focus to what changed, and loads a module only when the
 * form needs it: pages, rules and calculations, repeaters, pre-filling, a captcha. Without it, forms still work:
 * they post to their page, which shows the result.
 */

const enhanced = new WeakSet();

/** Each form's settings and its context request, for the modules. */
const forms = new WeakMap();

/** Whether the site said visitors agreed to third-party scripts, for captchas that wait for it. */
let consented = false;

/**
 * Tells forms that the visitor agreed to third-party scripts, for example from a cookie banner. Captchas set to
 * wait for consent load after this.
 */
export function consent() {
  consented = true;
  document.dispatchEvent(new CustomEvent('qf:consent'));
}

/** Whether {@see consent()} was called. */
export function hasConsent() {
  return consented;
}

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

/** SHA-256's round constants and first hash: the fractions of the cube and square roots of the first primes. */
const K = new Int32Array(64);
const H = new Int32Array(8);
for (let n = 2, count = 0; count < 64; n++) {
  let prime = true;
  for (let d = 2; d * d <= n; d++) {
    if (n % d === 0) {
      prime = false;
      break;
    }
  }
  if (prime) {
    if (count < 8) {
      H[count] = (Math.sqrt(n) * 2 ** 32) | 0;
    }
    K[count++] = (Math.cbrt(n) * 2 ** 32) | 0;
  }
}
const W = new Int32Array(64);
const encoder = new TextEncoder();

/**
 * SHA-256 of a text, as hex. In plain JavaScript, because `crypto.subtle` needs HTTPS and is slow for many
 * small inputs.
 *
 * @param {string} text
 * @returns {string}
 */
export function sha256(text) {
  const bytes = encoder.encode(text);
  const length = bytes.length;
  const words = new Int32Array(((length + 72) >> 6) * 16);
  for (let i = 0; i < length; i++) {
    words[i >> 2] |= bytes[i] << (24 - (i & 3) * 8);
  }
  words[length >> 2] |= 0x80 << (24 - (length & 3) * 8);
  words[words.length - 1] = length * 8;
  const hash = H.slice();
  for (let block = 0; block < words.length; block += 16) {
    for (let i = 0; i < 64; i++) {
      if (i < 16) {
        W[i] = words[block + i];
      } else {
        const x = W[i - 15];
        const y = W[i - 2];
        W[i] = (((x >>> 7) | (x << 25)) ^ ((x >>> 18) | (x << 14)) ^ (x >>> 3)) + W[i - 7]
          + (((y >>> 17) | (y << 15)) ^ ((y >>> 19) | (y << 13)) ^ (y >>> 10)) + W[i - 16];
      }
    }
    let [a, b, c, d, e, f, g, h] = hash;
    for (let i = 0; i < 64; i++) {
      const t1 = (h + (((e >>> 6) | (e << 26)) ^ ((e >>> 11) | (e << 21)) ^ ((e >>> 25) | (e << 7)))
        + ((e & f) ^ (~e & g)) + K[i] + W[i]) | 0;
      const t2 = ((((a >>> 2) | (a << 30)) ^ ((a >>> 13) | (a << 19)) ^ ((a >>> 22) | (a << 10)))
        + ((a & b) ^ (a & c) ^ (b & c))) | 0;
      h = g;
      g = f;
      f = e;
      e = (d + t1) | 0;
      d = c;
      c = b;
      b = a;
      a = (t1 + t2) | 0;
    }
    [a, b, c, d, e, f, g, h].forEach((value, i) => {
      hash[i] = (hash[i] + value) | 0;
    });
  }
  return Array.from(hash, (value) => (value >>> 0).toString(16).padStart(8, '0')).join('');
}

/**
 * Solves a proof of work (ALTCHA's format): finds the number that, after the salt, hashes to the challenge. It
 * pauses now and then so the page stays responsive. The answer is what the server expects in `qf[pow]`.
 *
 * @param {{algorithm: string, challenge: string, maxnumber: number, salt: string, signature: string}} proof
 * @returns {Promise<string|null>}
 */
export async function solve(proof) {
  if (proof?.algorithm !== 'SHA-256') {
    return null;
  }
  for (let number = 0; number <= proof.maxnumber; number++) {
    if (sha256(proof.salt + number) === proof.challenge) {
      const { algorithm, challenge, salt, signature } = proof;
      return btoa(JSON.stringify({ algorithm, challenge, number, salt, signature }));
    }
    if (number % 2000 === 1999) {
      await new Promise((resolve) => setTimeout(resolve));
    }
  }
  return null;
}

/**
 * The modules a form needs, from what it has.
 *
 * @param {HTMLFormElement} form
 * @returns {string[]}
 */
export function modulesOf(form) {
  const names = moduleNames(form.dataset.qfModules);
  const has = (selector) => form.matches(selector) || form.querySelector(selector) !== null;
  for (const [name, selector] of [
    ['captcha', '[data-qf-captcha]'],
    ['prefill', '[data-qf-prefill], [data-qf-capture]'],
    ['items', '[data-qf-items]'],
    ['rules', '[data-qf-logic]'],
    ['pages', '[data-qf-paged], [data-qf-resume], [data-qf-edit], [data-qf-conversation]'],
    ['uploads', '[data-qf-upload]'],
    ['signature', '[data-qf-signature]'],
  ]) {
    if (has(selector) && !names.includes(name)) {
      names.push(name);
    }
  }
  return names;
}

/**
 * Sends one of the script's other requests for a form (`qf[do]`: validate, save, resume, partial, count, upload,
 * discard), with
 * the form's answers or without, and returns the JSON answer, or null. With `beacon`, it's sent as the page goes
 * on and nothing comes back.
 *
 * @param {HTMLFormElement} form
 * @param {string} action
 * @param {Record<string, string|Blob>} [extra]
 * @param {{answers?: boolean, beacon?: boolean}} [options]
 * @returns {Promise<object|null>}
 */
export async function request(form, action, extra = {}, { answers = false, beacon = false } = {}) {
  const data = answers ? new FormData(form) : new FormData();
  if (!answers) {
    for (const input of form.querySelectorAll('input[name="action"], input[name="qf[form]"]')) {
      data.set(input.name, input.value);
    }
  }
  data.set('qf[do]', action);
  for (const [name, value] of Object.entries(extra)) {
    data.set(name, value);
  }
  const csrf = forms.get(form)?.csrf;
  if (csrf?.name) {
    data.set(csrf.name, csrf.value);
  }
  const url = form.getAttribute('action') || window.location.href;
  if (beacon && navigator.sendBeacon?.(url, data)) {
    return null;
  }
  try {
    const response = await fetch(url, { method: 'POST', body: data, headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    const result = await response.json();
    return result && typeof result === 'object' ? result : null;
  } catch {
    return null;
  }
}

/**
 * Shows errors on a form, as after sending it: next to fields (by handle) and in the summary, which gets focus.
 *
 * @param {HTMLFormElement} form
 * @param {string} title
 * @param {Record<string, string[]>} errors
 */
export function showFormErrors(form, title, errors) {
  const config = forms.get(form);
  if (config) {
    showErrors(form, config, title, errors);
  }
}

/**
 * Takes the errors off a form, and hides the summary.
 *
 * @param {HTMLFormElement} form
 */
export function clearErrors(form) {
  const config = forms.get(form);
  if (!config) {
    return;
  }
  showErrors(form, config, '', {}, false);
  const summary = form.querySelector('[data-qf-summary]');
  if (summary instanceof HTMLElement) {
    summary.hidden = true;
  }
}

/**
 * Says something to screen readers, in the form's status region.
 *
 * @param {HTMLFormElement} form
 * @param {string} message
 */
export function announce(form, message) {
  const status = form.querySelector('[data-qf-status]');
  if (status) {
    status.textContent = message;
  }
}

/**
 * Reads JSON from a data attribute, or an empty object.
 *
 * @param {string|undefined} value
 */
export function json(value) {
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
    csrf: null,
  };
  forms.set(form, config);
  /** @type {Promise<object|null>|null} */
  let context = null;
  const start = () => {
    context ??= fetch(config.context, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then((response) => (response.ok ? response.json() : null))
      .catch(() => null)
      .then((result) => {
        if (!result || typeof result !== 'object') {
          // Ask again next time.
          context = null;
          return null;
        }
        // The time trap counts from when the server made the stamp, which is before this.
        result.ready = Date.now() + Number(result.wait ?? 0) * 1000;
        // The proof of work runs while the visitor fills in the form.
        result.solution = result.proof ? solve(result.proof) : Promise.resolve(null);
        config.csrf = result.csrf ?? null;
        form.dispatchEvent(new CustomEvent('qf:context', { detail: result }));
        return result;
      });
    return context;
  };

  form.noValidate = true;
  form.addEventListener('focusin', start, { once: true });
  form.addEventListener('submit', (event) => {
    event.preventDefault();
    // A module can take the post over: the pages of a form go on to the next one instead.
    if (form.dispatchEvent(new CustomEvent('qf:submit', { cancelable: true }))) {
      // The browser says when an AI agent sent the form for someone (WebMCP), and takes the outcome back for it.
      const agent = event.agentInvoked === true;
      const sent = send(form, config, start, agent);
      if (agent && typeof event.respondWith === 'function') {
        event.respondWith(sent);
      }
    }
  });
  // Counted without cookies, for the form's funnel.
  request(form, 'count', { 'qf[step]': 'view' }, { beacon: true });

  // Modules get the core's helpers with the form, not by importing this file: a query string on its URL would
  // make that a second copy.
  // `context` gives the form's stamp, which a module's own posts (an upload) need.
  const api = { request, showFormErrors, clearErrors, announce, json, config, context: start };
  // A form with pages shows its first page only, at once; if the pages module can't load, all of them again.
  const pages = form.hasAttribute('data-qf-paged') ? [...form.querySelectorAll('[data-qf-page]:not([data-qf-off])')] : [];
  pages.forEach((page, i) => {
    page.hidden = i > 0;
  });
  for (const name of modulesOf(form)) {
    import(new URL(`./fields/${name}.js`, import.meta.url).href)
      .then((module) => module.init?.(form, api))
      .catch(() => name === 'pages' && pages.forEach((page) => {
        page.hidden = false;
      }));
  }

  // After a post without JavaScript, the page shows the errors: start there.
  const summary = form.querySelector('[data-qf-summary]');
  if (summary instanceof HTMLElement && !summary.hidden) {
    summary.focus();
  }
}

/**
 * Sends the form, and says how it went: what the page shows, for an agent that sent it.
 *
 * @param {HTMLFormElement} form
 * @param {{context: string, classes: Record<string, string>, text: Record<string, string>}} config
 * @param {() => Promise<object|null>} start
 * @param {boolean} agent
 * @returns {Promise<{success: boolean, message: string, errors?: object}>}
 */
async function send(form, config, start, agent = false) {
  if (form.dataset.qfBusy) {
    return { success: false, message: config.text.sending ?? '' };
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
      const solution = await context.solution;
      if (solution) {
        data.set('qf[pow]', solution);
      }
      // Someone who fills the form in faster than the form allows waits a moment, rather than being caught.
      const wait = context.ready - Date.now();
      if (wait > 0) {
        await new Promise((resolve) => setTimeout(resolve, wait));
      }
    }
    if (context?.csrf?.name) {
      data.set(context.csrf.name, context.csrf.value);
    }
    if (agent) {
      data.set('qf[agent]', '1');
    }
    // Modules (a captcha, for one) can add to the post, make it wait for them, or stop it with a message.
    const pending = [];
    let stopped = null;
    form.dispatchEvent(new CustomEvent('qf:beforesend', {
      detail: { data, waitFor: (promise) => pending.push(promise), cancel: (message) => { stopped = String(message ?? ''); } },
    }));
    if (stopped !== null) {
      showErrors(form, config, stopped, {});
      return { success: false, message: stopped };
    }
    await Promise.all(pending);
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
        return { success: true, message: result.message ?? '' };
      }
      showSuccess(form, config, result.message ?? '', result.results ?? null);
      return { success: true, message: result.message ?? '' };
    }
    showErrors(form, config, result.message ?? config.text.failed ?? '', result.errors ?? {});
    return { success: false, message: result.message ?? config.text.failed ?? '', errors: result.errors ?? {} };
  } catch {
    showErrors(form, config, config.text.failed ?? '', {});
    return { success: false, message: config.text.failed ?? '' };
  } finally {
    delete form.dataset.qfBusy;
    button?.removeAttribute('aria-disabled');
    announce(form, '');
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
 * @param {boolean} [focus] Whether to show the summary and move focus to it
 */
function showErrors(form, config, title, errors, focus = true) {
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
  if (!focus) {
    return;
  }
  // Modules show the page with the first error before the summary takes focus.
  form.dispatchEvent(new CustomEvent('qf:errors', { detail: { errors } }));
  summary.hidden = false;
  summary.focus();
}

/**
 * A poll's results so far, as the server's `_quick-forms/results` template draws them: a table for each question.
 *
 * @param {string} id The form's ID, for the heading's
 * @param {{classes: Record<string, string>}} config
 * @param {{title: string, choice: string, share: string, fields: Array<{label: string, answered: string, rows: Array<{label: string, percent: number, share: string}>}>}} results
 * @returns {HTMLElement}
 */
export function resultsSection(id, config, results) {
  const { classes } = config;
  const make = (tag, className, text) => {
    const element = document.createElement(tag);
    if (className) {
      element.className = className;
    }
    if (text !== undefined) {
      element.textContent = text;
    }
    return element;
  };
  const section = make('section', classes.results);
  section.dataset.qfResults = '';
  const title = make('h2', classes.resultsTitle, results.title);
  title.id = `${id}-results`;
  section.setAttribute('aria-labelledby', title.id);
  section.append(title);
  for (const field of results.fields ?? []) {
    const wrapper = make('div', classes.resultsField);
    const table = make('table', classes.resultsTable);
    const caption = make('caption', '', `${field.label} `);
    caption.append(make('span', classes.questionCount, `(${field.answered})`));
    const head = make('thead');
    const headRow = make('tr');
    for (const text of [results.choice, results.share]) {
      const cell = make('th', '', text);
      cell.scope = 'col';
      headRow.append(cell);
    }
    head.append(headRow);
    const body = make('tbody');
    for (const row of field.rows ?? []) {
      const line = make('tr');
      const label = make('th', '', row.label);
      label.scope = 'row';
      const share = make('td', '', row.share);
      const bar = make('progress', classes.resultsBar);
      bar.max = 100;
      bar.value = Number(row.percent) || 0;
      bar.setAttribute('aria-hidden', 'true');
      share.append(bar);
      line.append(label, share);
      body.append(line);
    }
    table.append(caption, head, body);
    wrapper.append(table);
    section.append(wrapper);
  }
  return section;
}

/**
 * Replaces the form with its success message, and a poll's results if it shows them, and moves focus to the
 * message.
 *
 * @param {HTMLFormElement} form
 * @param {{classes: Record<string, string>}} config
 * @param {string} message
 * @param {object|null} results
 */
function showSuccess(form, config, message, results = null) {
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
  const shown = results ? [success, resultsSection(root?.id || form.id || 'qf', config, results)] : [success];
  if (root && root !== form) {
    root.replaceChildren(...shown);
  } else {
    form.replaceWith(...shown);
  }
  success.focus();
}

if (typeof document !== 'undefined') {
  globalThis.QuickForms = { init, consent, hasConsent };
  init();
}
