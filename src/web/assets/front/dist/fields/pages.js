/*!
 * Quick Forms: pages, the review step, and saving answers for later. The core loads this only for a form that
 * has more than one page, lets visitors carry on later, or shows one question at a time (conversation.js, which
 * this module drives inside each page).
 *
 * One page shows at a time. Next asks the server to check the page's answers first; Back doesn't. Pages a rule
 * skips are left out, and the progress counts only the pages left. Focus moves to each page's title. With a review
 * step, the last step lists every answer, each with a button to change it.
 *
 * "Save and continue later" keeps the answers on the server and gives the visitor a link with a token after `#`,
 * so it never reaches the site's cache or logs. Opening the link fills the answers in again. A link to change
 * answers sent before (`#qf-edit=`, from a notification) works the same way; files and signatures can't be changed
 * by it, so their fields are hidden.
 */
import { setField } from './prefill.js';
import { conversation } from './conversation.js';

/** What a resume link's fragment looks like: the start of the form's UID, then the token. */
const RESUME = /^#qf-resume=([0-9a-f]{8})\.([A-Za-z0-9_-]{22,64})$/;

/** What a link to change answers looks like: the start of the form's UID, then the signed token. */
const EDIT = /^#qf-edit=([0-9a-f]{8})\.([A-Za-z0-9_-]{32})$/;

/**
 * A random key for this visit's partial entry.
 *
 * @returns {string}
 */
function randomKey() {
  const bytes = crypto.getRandomValues(new Uint8Array(24));
  return btoa(String.fromCharCode(...bytes)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

/**
 * A label's text without its required mark.
 *
 * @param {Element|null} element
 */
function labelText(element) {
  if (!element) {
    return '';
  }
  const copy = element.cloneNode(true);
  copy.querySelectorAll('[aria-hidden="true"]').forEach((hidden) => hidden.remove());
  return copy.textContent.trim();
}

/**
 * What a field's inputs hold, as text for the review step.
 *
 * @param {Element} wrapper
 * @returns {string[]}
 */
export function describe(wrapper) {
  const output = wrapper.querySelector('[data-qf-calc]');
  if (output) {
    return [output.textContent.trim()].filter(Boolean);
  }
  const files = wrapper.querySelector('[data-qf-files]');
  if (files) {
    return [...files.querySelectorAll('[data-qf-file]')]
      .filter((item) => !item.querySelector('input[type="checkbox"]:not(:checked)'))
      .map((item) => item.dataset.qfName ?? '')
      .filter(Boolean);
  }
  const pad = wrapper.querySelector('[data-qf-signature]');
  if (pad && pad.querySelector('[data-qf-drawing]')?.value) {
    return [String(JSON.parse(pad.dataset.qfSignature || '{}').drawn ?? '')].filter(Boolean);
  }
  const items = [...wrapper.querySelectorAll('[data-qf-item]')].filter((item) => !item.closest('template'));
  if (items.length) {
    return items.map((item) => {
      const title = labelText(item.querySelector('[data-qf-item-title]'));
      const parts = [...item.querySelectorAll('[data-qf-sub]')].map((sub) => describe(sub).join(', ')).filter(Boolean);
      return parts.length ? `${title ? `${title}: ` : ''}${parts.join('; ')}` : '';
    }).filter(Boolean);
  }
  const subs = [...wrapper.querySelectorAll('[data-qf-sub]')];
  if (subs.length) {
    return subs.map((sub) => {
      const answer = describe(sub).join(', ');
      return answer ? `${labelText(sub.querySelector('label, legend'))}: ${answer}` : '';
    }).filter(Boolean);
  }
  const answers = [];
  for (const control of wrapper.querySelectorAll('input, select, textarea')) {
    if (control instanceof HTMLInputElement && (control.type === 'checkbox' || control.type === 'radio')) {
      if (control.checked) {
        answers.push(labelText(wrapper.querySelector(`label[for="${CSS.escape(control.id)}"]`)) || control.value);
      }
    } else if (control instanceof HTMLSelectElement) {
      answers.push(...[...control.selectedOptions].filter((option) => option.value !== '').map((option) => option.text.trim()));
    } else if (control instanceof HTMLInputElement && control.type === 'file') {
      answers.push(...[...(control.files ?? [])].map((file) => file.name));
    } else if (control.type !== 'hidden' && control.value.trim() !== '') {
      answers.push(control.value.trim());
    }
  }
  return answers;
}

/**
 * Puts saved answers (by field handle, as the rules read them) back into a form.
 *
 * @param {HTMLFormElement} form
 * @param {Record<string, unknown>} values
 */
export function restore(form, values) {
  const list = (value) => {
    if (Array.isArray(value)) {
      return value.map(String);
    }
    if (typeof value === 'boolean') {
      return [value ? '1' : ''];
    }
    return [value === null || value === undefined ? '' : String(value)];
  };
  const fillSubs = (root, answers) => {
    for (const [handle, value] of Object.entries(answers ?? {})) {
      const sub = root.querySelector(`[data-qf-sub="${CSS.escape(handle)}"]`);
      if (sub) {
        setField(sub, list(value));
      }
    }
  };
  for (const [handle, value] of Object.entries(values)) {
    const wrapper = form.querySelector(`[data-qf-field="${CSS.escape(handle)}"]`);
    if (!wrapper) {
      continue;
    }
    if (wrapper.querySelector('[data-qf-items]')) {
      const answers = Array.isArray(value) ? value : [];
      wrapper.dispatchEvent(new CustomEvent('qf:setitems', { detail: { count: answers.length } }));
      const items = [...wrapper.querySelectorAll('[data-qf-item]')].filter((item) => !item.closest('template'));
      answers.forEach((answer, i) => items[i] && fillSubs(items[i], answer));
    } else if (wrapper.querySelector('[data-qf-files]')) {
      // Files sent before the answers were saved: the uploads module shows them again.
      wrapper.dispatchEvent(new CustomEvent('qf:setfiles', { detail: { files: Array.isArray(value) ? value : [] } }));
    } else if (wrapper.querySelector('[data-qf-typed]')) {
      // A signature: only a typed name is kept.
      const typed = wrapper.querySelector('[data-qf-typed]');
      typed.value = value && typeof value === 'object' && typeof value.typed === 'string' ? value.typed : '';
    } else if (wrapper.querySelector('[data-qf-sub]')) {
      fillSubs(wrapper, value && typeof value === 'object' ? value : {});
    } else {
      setField(wrapper, list(value));
    }
  }
  form.dispatchEvent(new Event('input', { bubbles: true }));
}

/**
 * @param {HTMLFormElement} form
 * @param {{request: Function, showFormErrors: Function, clearErrors: Function, announce: Function, json: Function, config: {classes: Record<string, string>, text: Record<string, string>}}} api
 */
export function init(form, api) {
  const { classes, text } = api.config;
  const paged = form.hasAttribute('data-qf-paged');
  const options = api.json(form.dataset.qfPaged);
  const canSave = paged ? Boolean(options.resume) : form.hasAttribute('data-qf-resume');
  const formUid = form.querySelector('input[name="qf[form]"]')?.value ?? '';
  const pages = [...form.querySelectorAll('[data-qf-page]')];
  const review = form.querySelector('[data-qf-review]');
  const back = form.querySelector('[data-qf-back]');
  const next = form.querySelector('[data-qf-next]');
  const submit = form.querySelector('[data-qf-submit]');
  const save = form.querySelector('[data-qf-save]');
  const saved = form.querySelector('[data-qf-saved]');
  const progress = form.querySelector('[data-qf-progress]');
  const counted = new Set();
  let current = pages.find((page) => !page.hasAttribute('data-qf-off')) ?? pages[0];
  let reviewing = false;
  let busy = false;
  // One question at a time, inside each page.
  const talk = conversation(form, api, paged, () => render());

  const hidden = (name, value) => {
    let input = form.querySelector(`input[type="hidden"][name="${name}"]`);
    if (!input) {
      input = document.createElement('input');
      input.type = 'hidden';
      input.name = name;
      form.append(input);
    }
    input.value = value;
  };
  const steps = () => pages.filter((page) => !page.hasAttribute('data-qf-off'));

  const render = () => {
    if (!paged) {
      talk?.render();
      return;
    }
    if (current.hasAttribute('data-qf-off')) {
      current = steps().find((page) => pages.indexOf(page) > pages.indexOf(current)) ?? steps().at(-1) ?? current;
    }
    const visible = steps();
    for (const page of pages) {
      page.hidden = reviewing || page !== current;
    }
    if (review) {
      review.hidden = !reviewing;
    }
    const position = reviewing ? visible.length : visible.indexOf(current);
    const total = visible.length + (review ? 1 : 0);
    const last = position >= total - 1;
    back.hidden = position <= 0;
    next.hidden = last;
    if (submit) {
      submit.hidden = !last || submit.hasAttribute('data-qf-off');
    }
    if (progress) {
      progress.hidden = false;
      progress.querySelector('[data-qf-progress-text]').textContent = (text.progress ?? '')
        .replace('{page}', String(position + 1)).replace('{pages}', String(total));
      progress.querySelector('[data-qf-progress-bar]').value = (position + 1) / total;
    }
    if (!reviewing) {
      talk?.render();
    }
  };

  const show = (page, focus = true, atEnd = false) => {
    reviewing = page === 'review';
    if (!reviewing) {
      current = page;
      talk?.enterPage(page, atEnd);
    }
    if (reviewing) {
      buildReview();
    }
    render();
    if (!reviewing && page !== steps()[0] && !counted.has(page.dataset.qfPage)) {
      counted.add(page.dataset.qfPage);
      api.request(form, 'count', { 'qf[step]': `page:${page.dataset.qfPage}` }, { beacon: true });
    }
    if (focus) {
      const title = reviewing ? review.querySelector('[data-qf-review-title]') : page.querySelector('[data-qf-page-title]');
      title?.focus();
      (title ?? form).scrollIntoView({ block: 'start', behavior: 'smooth' });
    }
  };

  const buildReview = () => {
    const list = document.createElement('dl');
    list.className = classes.reviewList ?? '';
    for (const page of steps()) {
      for (const wrapper of page.querySelectorAll('[data-qf-field]')) {
        if (wrapper.hidden || !wrapper.querySelector('input, select, textarea, output')) {
          continue;
        }
        const label = labelText(wrapper.querySelector(':scope > label, :scope > fieldset > legend'));
        const term = document.createElement('dt');
        term.className = classes.reviewTerm ?? '';
        term.textContent = label;
        const answer = document.createElement('dd');
        answer.className = classes.reviewAnswer ?? '';
        const lines = describe(wrapper);
        (lines.length ? lines : [text.notAnswered ?? '']).forEach((line, i) => {
          if (i > 0) {
            answer.append(document.createElement('br'));
          }
          answer.append(line);
        });
        const change = document.createElement('button');
        change.type = 'button';
        change.className = classes.secondaryButton ?? '';
        const name = document.createElement('span');
        name.className = classes.visuallyHidden ?? '';
        name.textContent = ` ${label}`;
        change.append(text.change ?? '', name);
        change.addEventListener('click', () => {
          show(page, false);
          talk?.showField(wrapper);
          const target = form.querySelector(`#${CSS.escape(wrapper.dataset.qfFocus ?? '')}`) ?? wrapper.querySelector('input, select, textarea');
          target?.focus();
        });
        answer.append(' ', change);
        list.append(term, answer);
      }
    }
    review.querySelector('[data-qf-review-list]').replaceChildren(list);
  };

  const goNext = async () => {
    if (busy) {
      return;
    }
    // The next question on this page, if there is one.
    if (talk && !reviewing) {
      busy = true;
      const moved = await talk.forward();
      busy = false;
      if (moved || !paged) {
        return;
      }
    }
    if (current && !reviewing) {
      busy = true;
      api.announce(form, text.checking ?? '');
      const result = await api.request(form, 'validate', { 'qf[page]': current.dataset.qfPage }, { answers: true });
      busy = false;
      api.announce(form, '');
      if (result && result.success === false) {
        api.showFormErrors(form, result.message ?? '', result.errors ?? {});
        return;
      }
    }
    api.clearErrors(form);
    const visible = steps();
    const after = visible[visible.indexOf(current) + 1];
    if (options.partials && partialKey) {
      api.request(form, 'partial', { 'qf[partial]': partialKey, 'qf[page]': (after ?? current).dataset.qfPage }, { answers: true });
    }
    show(after ?? 'review');
  };

  // Partial entries: a key for this visit, which the final post sends too, so the partial entry goes.
  const partialKey = paged && options.partials ? randomKey() : null;
  if (partialKey) {
    hidden('qf[partial]', partialKey);
  }

  if (paged || talk) {
    next.addEventListener('click', goNext);
    back.addEventListener('click', () => {
      if (talk && !reviewing && talk.backward()) {
        return;
      }
      if (!paged) {
        return;
      }
      api.clearErrors(form);
      const visible = steps();
      // Back to the page before: at its last question.
      show(reviewing ? visible.at(-1) : (visible[visible.indexOf(current) - 1] ?? visible[0]), true, true);
    });
    form.addEventListener('qf:submit', (event) => {
      if (!next.hidden) {
        event.preventDefault();
        goNext();
      }
    });
    form.addEventListener('qf:rules', render);
    // After a failed post, show the page with the first error before the summary takes focus.
    form.addEventListener('qf:errors', (event) => {
      const errors = event.detail?.errors ?? {};
      const wrapper = [...form.querySelectorAll('[data-qf-field]')].find((field) => errors[field.dataset.qfField]);
      const page = wrapper?.closest('[data-qf-page]');
      if (paged && page && (page !== current || reviewing)) {
        show(page, false);
      }
      talk?.showField(wrapper);
    });
    form.querySelector('[data-qf-summary]')?.addEventListener('click', (event) => {
      const link = event.target instanceof Element ? event.target.closest('a[href^="#"]') : null;
      const target = link ? form.querySelector(link.getAttribute('href')) : null;
      const page = target?.closest('[data-qf-page]');
      if (paged && page && page.hidden) {
        show(page, false);
      }
      talk?.showField(target?.closest('[data-qf-field]'));
    });
    // After a post without JavaScript, start on the page, and the question, with the first error.
    const error = form.querySelector('[data-qf-error]:not([hidden])');
    current = error?.closest('[data-qf-page]') ?? current;
    if (paged) {
      talk?.enterPage(current);
    }
    render();
    talk?.showField(error?.closest('[data-qf-field]'));
  }

  // Opening a link to change answers: fill them in, hide the fields it can't change, and send the token along.
  const tell = (message) => {
    if (saved) {
      const element = document.createElement('p');
      element.textContent = message;
      saved.replaceChildren(element);
      saved.hidden = false;
      saved.focus();
    }
  };
  const edit = EDIT.exec(window.location.hash);
  if (edit && edit[1] === formUid.slice(0, 8) && form.hasAttribute('data-qf-edit')) {
    history.replaceState(history.state, '', `${window.location.pathname}${window.location.search}`);
    api.request(form, 'edit', { 'qf[edit]': edit[2] }).then((result) => {
      if (!result?.success) {
        tell(text.editFailed ?? '');
        return;
      }
      hidden('qf[edit]', edit[2]);
      for (const handle of result.kept ?? []) {
        const wrapper = form.querySelector(`[data-qf-field="${CSS.escape(handle)}"]`);
        if (wrapper) {
          wrapper.hidden = true;
          wrapper.setAttribute('data-qf-kept', '');
          wrapper.querySelectorAll('input, select, textarea, button').forEach((control) => { control.disabled = true; });
        }
      }
      if (save) {
        save.hidden = true;
      }
      restore(form, result.values ?? {});
      tell(text.editing ?? '');
    });
    return;
  }

  if (!canSave || !save || !saved) {
    return;
  }
  save.hidden = false;
  const link = (token) => `${window.location.origin}${window.location.pathname}${window.location.search}#qf-resume=${formUid.slice(0, 8)}.${token}`;
  const say = (...parts) => {
    saved.replaceChildren(...parts);
    saved.hidden = false;
    saved.focus();
  };
  const paragraph = (...content) => {
    const element = document.createElement('p');
    element.append(...content);
    return element;
  };

  save.addEventListener('click', async () => {
    if (busy) {
      return;
    }
    busy = true;
    api.announce(form, text.saving ?? '');
    const token = form.querySelector('input[name="qf[resume]"]')?.value;
    const result = await api.request(form, 'save', { 'qf[page]': current?.dataset.qfPage ?? '', ...(token ? { 'qf[resume]': token } : {}) }, { answers: true });
    busy = false;
    api.announce(form, '');
    if (!result?.success || typeof result.token !== 'string') {
      api.showFormErrors(form, result?.message ?? text.failed ?? '', {});
      return;
    }
    hidden('qf[resume]', result.token);
    const url = link(result.token);
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.className = classes.savedLink ?? '';
    anchor.textContent = url;
    const copy = document.createElement('button');
    copy.type = 'button';
    copy.className = classes.secondaryButton ?? '';
    copy.textContent = text.copy ?? '';
    copy.addEventListener('click', () => {
      navigator.clipboard?.writeText(url).then(() => api.announce(form, text.copied ?? ''), () => {});
    });
    say(paragraph((text.saved ?? '').replace('{date}', result.expires ?? '')), paragraph(anchor), copy);
  });

  // Opening a resume link: fill the answers in again, then take the token out of the address bar.
  const match = RESUME.exec(window.location.hash);
  if (!match || match[1] !== formUid.slice(0, 8)) {
    return;
  }
  history.replaceState(history.state, '', `${window.location.pathname}${window.location.search}`);
  api.request(form, 'resume', { 'qf[resume]': match[2] }).then((result) => {
    if (!result?.success) {
      say(paragraph(text.resumeFailed ?? ''));
      return;
    }
    hidden('qf[resume]', match[2]);
    restore(form, result.values ?? {});
    const page = pages.find((item) => item.dataset.qfPage === result.page && !item.hasAttribute('data-qf-off'));
    if (paged && page) {
      show(page, false);
    } else {
      talk?.render();
    }
    say(paragraph(text.resumed ?? ''));
  });
}
