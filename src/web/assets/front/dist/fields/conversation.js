/*!
 * Quick Forms: one question at a time. Each row that asks something is a question, shown with the rows of headings
 * and text just before it. Next checks the question's answers on the server before moving on, as a page's Next
 * does; at a page's last question, the page's own buttons take over. Without the script the whole form shows.
 * The pages module drives this one, so the two never fight over the Back and Next buttons.
 */

/** What can be answered: anything but hidden inputs. */
const ASKS = 'input:not([type="hidden"]), select, textarea';

/**
 * The questions of a form: each row that asks something, with the rows of headings and text before it. Rows of
 * text after a page's last question go with that question.
 *
 * @param {Element[]} rows In the order of the form
 * @returns {Array<{page: Element|null, rows: Element[]}>}
 */
export function group(rows) {
  const steps = [];
  let waiting = [];
  let page = null;
  const flush = () => {
    if (waiting.length === 0) {
      return;
    }
    const last = steps.at(-1);
    if (last && last.page === page) {
      last.rows.push(...waiting);
    } else {
      steps.push({ page, rows: waiting });
    }
    waiting = [];
  };
  for (const row of rows) {
    const rowPage = row.closest('[data-qf-page]');
    if (rowPage !== page) {
      flush();
      page = rowPage;
    }
    waiting.push(row);
    if (row.querySelector(ASKS)) {
      steps.push({ page, rows: waiting });
      waiting = [];
    }
  }
  flush();
  return steps;
}

/**
 * Whether an error's field is one of the question's: the field itself, or one inside it.
 *
 * @param {string} key An error's handle
 * @param {string[]} handles
 * @returns {boolean}
 */
export function belongs(key, handles) {
  return handles.some((handle) => key === handle || key.startsWith(`${handle}.`) || key.startsWith(`${handle}[`));
}

/**
 * Sets up a form's questions, or returns null for a form that isn't shown one question at a time, or whose template
 * has no rows to show.
 *
 * @param {HTMLFormElement} form
 * @param {{request: Function, showFormErrors: Function, clearErrors: Function, announce: Function, config: {text: Record<string, string>}}} api
 * @param {boolean} paged Whether the form has pages, whose buttons the pages module looks after
 * @param {() => void} refresh Draws the whole form again: the pages module's buttons, then this module's
 */
export function conversation(form, api, paged, refresh) {
  const rows = [...form.querySelectorAll('[data-qf-row]')];
  const back = form.querySelector('[data-qf-back]');
  const next = form.querySelector('[data-qf-next]');
  if (!form.hasAttribute('data-qf-conversation') || rows.length === 0 || !back || !next) {
    return null;
  }
  const submit = form.querySelector('[data-qf-submit]');
  const count = form.querySelector('[data-qf-question-count]');
  const { text } = api.config;
  const steps = group(rows);

  const shown = (step) => !step.page?.hasAttribute('data-qf-off')
    && step.rows.some((row) => [...row.querySelectorAll('[data-qf-field]')].some((field) => !field.hidden));
  const visible = () => steps.filter(shown);
  const onPage = (page) => visible().filter((step) => step.page === page);
  const handles = (step) => step.rows.flatMap((row) => [...row.querySelectorAll(':scope > [data-qf-field]')].map((field) => field.dataset.qfField ?? ''));
  let current = visible()[0] ?? steps[0];

  const render = () => {
    if (!shown(current)) {
      // A rule hid this question: the next one on its page, else the page's last.
      const later = steps.slice(steps.indexOf(current) + 1).find((step) => shown(step) && step.page === current.page);
      current = later ?? onPage(current.page).at(-1) ?? visible()[0] ?? current;
    }
    for (const step of steps) {
      for (const row of step.rows) {
        row.hidden = step !== current;
      }
    }
    const list = onPage(current.page);
    const at = list.indexOf(current);
    if (at < list.length - 1) {
      next.hidden = false;
      if (submit) {
        submit.hidden = true;
      }
    } else if (!paged) {
      next.hidden = true;
      if (submit) {
        submit.hidden = submit.hasAttribute('data-qf-off');
      }
    }
    if (at > 0) {
      back.hidden = false;
    } else if (!paged) {
      back.hidden = true;
    }
    if (count) {
      const all = visible();
      count.hidden = false;
      count.textContent = (text.question ?? '').replace('{number}', String(all.indexOf(current) + 1)).replace('{total}', String(all.length));
    }
  };

  /** Focus on the question: its text when it starts with some, else its first input. */
  const focus = (step) => {
    const first = step.rows[0];
    if (!first.querySelector(ASKS)) {
      const wrapper = first.querySelector('[data-qf-field]') ?? first;
      wrapper.tabIndex = -1;
      wrapper.focus();
      return;
    }
    const controls = step.rows.flatMap((row) => [...row.querySelectorAll(ASKS)]).filter((control) => !control.disabled && !control.closest('[hidden]'));
    const checked = controls.find((control) => control.type === 'radio' && control.checked);
    (checked ?? controls[0])?.focus();
  };

  const go = (step) => {
    current = step;
    refresh();
    focus(step);
  };

  return {
    render,

    /** Moves to the next question on the page once this one's answers pass; false at the page's last question. */
    async forward() {
      const list = onPage(current.page);
      const at = list.indexOf(current);
      if (at === -1 || at >= list.length - 1) {
        return false;
      }
      api.announce(form, text.checking ?? '');
      const result = await api.request(form, 'validate', { 'qf[page]': current.page?.dataset.qfPage ?? '' }, { answers: true });
      api.announce(form, '');
      const mine = handles(current);
      const errors = Object.fromEntries(Object.entries(result?.errors ?? {}).filter(([key]) => belongs(key, mine)));
      if (Object.keys(errors).length > 0) {
        api.showFormErrors(form, result.message ?? '', errors);
        return true;
      }
      api.clearErrors(form);
      go(list[at + 1]);
      return true;
    },

    /** Moves to the question before on the page; false at the page's first question. */
    backward() {
      const list = onPage(current.page);
      const at = list.indexOf(current);
      if (at <= 0) {
        return false;
      }
      api.clearErrors(form);
      go(list[at - 1]);
      return true;
    },

    /** Picks a page's first question, or its last when coming back to it, for the pages module to draw. */
    enterPage(page, atEnd = false) {
      const list = onPage(page);
      current = (atEnd ? list.at(-1) : list[0]) ?? current;
    },

    /** Shows the question a field is in, for an error or a Change button. */
    showField(wrapper) {
      const step = wrapper ? steps.find((item) => item.rows.some((row) => row.contains(wrapper))) : null;
      if (step) {
        current = step;
        refresh();
      }
    },
  };
}
