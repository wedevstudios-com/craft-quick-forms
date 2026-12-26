/*!
 * Quick Forms: rules and calculations. The core loads this only for a form that has them.
 *
 * It works the rules out again whenever an answer changes, with the same evaluator the server uses: fields, pages
 * and the submit button show or hide, and calculations show their result. The server works it all out again when
 * the form is sent, whatever the page says.
 */
import { resolve } from '../logic.js';

/**
 * A post's names as PHP reads them: `a[b][0][c]` is `['a', 'b', '0', 'c']`, and `a[]` adds to a list.
 *
 * @param {string} name
 * @returns {string[]}
 */
export function nameParts(name) {
  const match = /^([^[]+)((?:\[[^\]]*\])*)$/.exec(name);
  if (!match) {
    return [name];
  }
  return [match[1], ...[...match[2].matchAll(/\[([^\]]*)\]/g)].map((part) => part[1])];
}

/**
 * Turns a form's entries into answers by name, nested as PHP would: lists for `[]`, and lists for keys that are
 * all numbers (repeater and table items), in order. A file is its name.
 *
 * @param {Iterable<[string, FormDataEntryValue]>} entries
 * @returns {Record<string, unknown>}
 */
export function nest(entries) {
  const root = {};
  for (const [name, raw] of entries) {
    const value = typeof raw === 'string' ? raw : (raw?.name || null);
    const parts = nameParts(name);
    let node = root;
    parts.forEach((part, index) => {
      const last = index === parts.length - 1;
      const key = part === '' ? String(Object.keys(node).length) : part;
      if (last) {
        node[key] = value;
      } else {
        if (!node[key] || typeof node[key] !== 'object') {
          node[key] = {};
        }
        node = node[key];
      }
    });
  }
  return lists(root);
}

/** @param {unknown} node */
function lists(node) {
  if (!node || typeof node !== 'object') {
    return node;
  }
  const keys = Object.keys(node);
  const numeric = keys.length > 0 && keys.every((key) => /^\d+$/.test(key));
  if (numeric) {
    return keys.map(Number).sort((a, b) => a - b).map((key) => lists(node[key]));
  }
  return Object.fromEntries(keys.map((key) => [key, lists(node[key])]));
}

/**
 * The answers the rules need, by field handle, from what a form holds.
 *
 * @param {{fields: Array<{handle: string, kind: string}>}} spec
 * @param {Record<string, unknown>} posted
 * @returns {Record<string, unknown>}
 */
export function answers(spec, posted) {
  const values = {};
  for (const field of spec.fields) {
    let value = posted[field.handle];
    switch (field.kind) {
      case 'none':
      case 'calc':
        continue;
      case 'bool':
        // A signature posts its parts: it's given when one of them is.
        value = value && typeof value === 'object'
          ? Object.values(value).some((part) => part !== undefined && part !== null && part !== '')
          : value !== undefined && value !== null && value !== '' && value !== '0';
        break;
      case 'list':
        value = Array.isArray(value) ? value.filter((item) => item !== '') : (value ? [value] : []);
        break;
      case 'items':
        value = Array.isArray(value) ? value : [];
        break;
      case 'group':
        value = value && typeof value === 'object' && !Array.isArray(value) ? value : {};
        break;
      default:
        value = typeof value === 'string' ? value : null;
    }
    values[field.handle] = value;
  }
  return values;
}

/**
 * A calculation's result as the server shows it, in the site's language.
 *
 * @param {{format?: string, decimals?: number, currency?: string, prefix?: string, suffix?: string}} field
 * @param {unknown} value
 * @param {string} language
 * @returns {string}
 */
export function display(field, value, language) {
  if (value === null || value === undefined || value === '') {
    return '';
  }
  if (typeof value !== 'number') {
    return typeof value === 'string' ? value : '';
  }
  const decimals = Number(field.decimals ?? 2);
  const options = { minimumFractionDigits: decimals, maximumFractionDigits: decimals };
  let text;
  try {
    switch (field.format) {
      case 'currency':
        text = new Intl.NumberFormat(language, { ...options, style: 'currency', currency: field.currency || 'USD' }).format(value);
        break;
      case 'percent':
        text = new Intl.NumberFormat(language, { ...options, style: 'percent' }).format(value);
        break;
      case 'text':
        text = String(value);
        break;
      default:
        text = new Intl.NumberFormat(language, options).format(value);
    }
  } catch {
    text = String(value);
  }
  return `${field.prefix ?? ''}${text}${field.suffix ?? ''}`.trim();
}

/** Today in the visitor's own time, until the server says what day it is for the site. */
function localToday() {
  const now = new Date();
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
}

/**
 * @param {HTMLFormElement} form
 * @param {{json: (value: string|undefined) => object}} api
 */
export function init(form, api) {
  const spec = api.json(form.dataset.qfLogic);
  if (!Array.isArray(spec.fields)) {
    return;
  }
  const paged = form.hasAttribute('data-qf-paged');
  const language = spec.language || document.documentElement.lang || undefined;
  let today = localToday();
  let queued = false;

  const toggle = (element, on) => {
    if (!(element instanceof HTMLElement)) {
      return;
    }
    if (on) {
      delete element.dataset.qfOff;
    } else {
      element.dataset.qfOff = '';
    }
    // With pages, the pages module shows and hides pages and the submit button.
    if (!paged || !element.matches('[data-qf-page], [data-qf-submit]')) {
      element.hidden = !on;
    }
  };

  const update = () => {
    queued = false;
    const state = resolve(spec, answers(spec, nest(new FormData(form))), today);
    for (const field of spec.fields) {
      const wrapper = form.querySelector(`[data-qf-field="${CSS.escape(field.handle)}"]`);
      if (wrapper instanceof HTMLElement) {
        wrapper.hidden = state.fields[field.handle] === false;
      }
      if (field.kind === 'calc') {
        const output = form.querySelector(`[data-qf-calc="${CSS.escape(field.handle)}"]`);
        if (output) {
          output.textContent = display(field, state.values[field.handle], language);
        }
      }
    }
    for (const page of form.querySelectorAll('[data-qf-page]')) {
      toggle(page, state.pages[page.dataset.qfPage] !== false);
    }
    toggle(form.querySelector('[data-qf-submit]'), state.submit !== false);
    form.dispatchEvent(new CustomEvent('qf:rules', { detail: state }));
  };
  const queue = () => {
    if (!queued) {
      queued = true;
      requestAnimationFrame(update);
    }
  };

  form.addEventListener('input', queue);
  form.addEventListener('change', queue);
  form.addEventListener('qf:items', queue);
  form.addEventListener('qf:context', (event) => {
    if (typeof event.detail?.today === 'string') {
      today = event.detail.today;
      queue();
    }
  });
  update();
}
