/*
 * Quick Forms: the inbox's slide-out. On the submissions index, a plain click on a submission's title, or a
 * double-click on its row, opens the submission in a panel beside the list instead of Craft's own editor. The
 * panel's forms (status, notes, replies, approval) are sent in the background and the panel shows the submission
 * again. Ctrl/Cmd/Shift-click and middle-click open the full page as links always do.
 */
(function () {
  'use strict';

  const PATH = /\/quick-forms\/submissions\/(\d+)\/?$/;
  /** The submission whose link gets the focus when the index loads again after a change in the slide-out. */
  const FOCUS_KEY = 'quickForms.inboxFocus';

  function submissionUrl(href) {
    try {
      const url = new URL(href, window.location.href);
      return url.origin === window.location.origin && PATH.test(url.pathname) ? url : null;
    } catch (error) {
      return null;
    }
  }

  /**
   * Focuses a submission's link in the index once it's there: the index draws its rows a moment later.
   */
  function focusSubmission(id) {
    let waited = 0;
    const look = () => {
      const link = Array.from(document.querySelectorAll('a[href]')).find((a) => !a.closest('.qf-panel') && submissionId(a.href) === id);
      if (link) {
        link.focus();
      } else if ((waited += 200) <= 10000) {
        window.setTimeout(look, 200);
      }
    };
    look();
  }

  /** The ID in a link to a submission's page, or null. */
  function submissionId(href) {
    const url = submissionUrl(String(href));
    const match = url ? PATH.exec(url.pathname) : null;
    return match ? match[1] : null;
  }

  /** Until the server's words arrive: Craft 6 draws its index without the template's script, which sends them. */
  const DEFAULTS = {
    title: 'Submission',
    close: 'Close',
    loading: 'Loading…',
    loadError: 'The submission couldn’t be opened here.',
    openPage: 'Open it on its own page',
    saveError: 'That didn’t work. Try again, or open the submission on its own page.',
    formIds: {},
  };
  let started = null;

  function inbox(given) {
    // Once only: later calls (the template's, after the script started itself) bring their words.
    if (started) {
      Object.assign(started, given || {});
      return;
    }
    const strings = started = Object.assign({}, DEFAULTS, given || {});
    let dialog = null;
    let body = null;
    let opener = null;
    let openedId = null;
    let stale = false;
    let current = null;

    function build() {
      dialog = document.createElement('dialog');
      dialog.className = 'qf-panel';
      dialog.setAttribute('aria-label', strings.title);
      const close = document.createElement('button');
      close.type = 'button';
      close.className = 'qf-panel__close btn';
      close.textContent = strings.close;
      close.addEventListener('click', () => dialog.close());
      body = document.createElement('div');
      body.className = 'qf-panel__body';
      dialog.append(close, body);
      dialog.addEventListener('click', (event) => {
        if (event.target === dialog) {
          dialog.close();
        }
      });
      dialog.addEventListener('close', () => {
        document.documentElement.classList.remove('qf-panel-open');
        if (stale) {
          // Back on the same submission's link once the page is back.
          try {
            window.sessionStorage.setItem(FOCUS_KEY, openedId || '');
          } catch (error) {
            // Private browsing: the page still loads again.
          }
          window.location.reload();
          return;
        }
        if (opener && opener.isConnected) {
          opener.focus();
        } else if (openedId) {
          // The index draws its rows again after a change: the same submission's link in the new ones.
          focusSubmission(openedId);
        }
      });
      body.addEventListener('submit', send);
      document.body.append(dialog);
    }

    async function load(url, message) {
      current = url;
      body.setAttribute('aria-busy', 'true');
      const panelUrl = new URL(url);
      panelUrl.searchParams.set('panel', '1');
      try {
        const response = await fetch(panelUrl, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
        if (!response.ok) {
          throw new Error(String(response.status));
        }
        const data = await response.json();
        if (data.strings) {
          Object.assign(strings, data.strings);
          dialog.querySelector('.qf-panel__close').textContent = strings.close;
        }
        body.innerHTML = data.html;
        const heading = body.querySelector('.qf-sub__title');
        if (heading) {
          dialog.setAttribute('aria-labelledby', heading.id);
          dialog.removeAttribute('aria-label');
        }
        if (message) {
          say(message.text, message.error);
        }
      } catch (error) {
        body.textContent = '';
        const p = document.createElement('p');
        p.className = 'error';
        p.textContent = strings.loadError;
        const link = document.createElement('a');
        link.href = url.href;
        link.textContent = strings.openPage;
        body.append(p, link);
      } finally {
        body.removeAttribute('aria-busy');
      }
    }

    function say(text, error) {
      const region = body.querySelector('[data-qf-panel-message]');
      if (region) {
        region.textContent = text;
        region.classList.toggle('error', Boolean(error));
      }
    }

    async function send(event) {
      const form = event.target;
      if (!(form instanceof HTMLFormElement) || form.method.toLowerCase() !== 'post') {
        return;
      }
      event.preventDefault();
      const data = new FormData(form);
      if (event.submitter && event.submitter.name) {
        data.append(event.submitter.name, event.submitter.value);
      }
      const buttons = form.querySelectorAll('button');
      buttons.forEach((button) => { button.disabled = true; });
      let text = strings.saveError;
      let failed = true;
      try {
        const response = await fetch(window.location.href, { method: 'POST', body: data, headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
        const result = await response.json().catch(() => ({}));
        text = result.message || result.error || (response.ok ? '' : strings.saveError);
        failed = !response.ok;
      } catch (error) {
        failed = true;
      }
      if (failed) {
        buttons.forEach((button) => { button.disabled = false; });
        say(text, true);
        return;
      }
      await load(current, { text, error: false });
      refreshIndex();
    }

    function refreshIndex() {
      const index = window.Craft && window.Craft.elementIndex;
      if (index && typeof index.updateElements === 'function') {
        index.updateElements(true);
      } else {
        // Craft 6's index has no way to be told: the page loads again when the slide-out closes.
        stale = true;
      }
    }

    function open(url, from) {
      if (!dialog) {
        build();
      }
      opener = from;
      openedId = submissionId(url);
      body.textContent = strings.loading;
      if (!dialog.open) {
        dialog.showModal();
        document.documentElement.classList.add('qf-panel-open');
      }
      load(url);
    }

    function inIndex(target) {
      return target.closest('#main, #content, .elementindex, main') !== null && target.closest('.qf-panel') === null;
    }

    // On the window, as it's captured, and before Craft 6's own listener there, which follows links itself.
    window.addEventListener('click', (event) => {
      if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
      }
      const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
      const url = link ? submissionUrl(link.getAttribute('href')) : null;
      if (!url || !inIndex(link)) {
        return;
      }
      event.preventDefault();
      event.stopImmediatePropagation();
      open(url, link);
    }, true);

    // The Export button takes the form the index shows and the submissions chosen in it.
    window.addEventListener('click', (event) => {
      const link = event.target instanceof Element ? event.target.closest('[data-qf-export-link]') : null;
      const index = window.Craft && window.Craft.elementIndex;
      if (!link || !index) {
        return;
      }
      const url = new URL(link.href, window.location.href);
      const source = typeof index.sourceKey === 'string' ? index.sourceKey : '';
      const formUid = source.startsWith('form:') ? source.slice(5) : null;
      if (formUid && strings.formIds && strings.formIds[formUid]) {
        url.searchParams.set('formId', String(strings.formIds[formUid]));
      }
      const ids = typeof index.getSelectedElementIds === 'function' ? index.getSelectedElementIds() : [];
      if (ids.length > 0) {
        url.searchParams.set('ids', ids.join(','));
      }
      link.href = url.href;
    }, true);

    // Craft 6 follows a link as the button is pressed and let go, before the click: a press on a submission's link
    // is kept from it, and the click opens the slide-out.
    for (const type of ['pointerdown', 'mousedown', 'pointerup', 'mouseup']) {
      window.addEventListener(type, (event) => {
        if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
          return;
        }
        const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
        if (link && submissionUrl(link.getAttribute('href')) && inIndex(link)) {
          event.stopImmediatePropagation();
        }
      }, true);
    }

    // Enter on a submission's link opens it here too. Craft 6's index acts on Enter itself, before the link's click.
    window.addEventListener('keydown', (event) => {
      if (event.key !== 'Enter' || event.defaultPrevented || event.isComposing || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
      }
      const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
      const url = link ? submissionUrl(link.getAttribute('href')) : null;
      if (!url || !inIndex(link)) {
        return;
      }
      event.preventDefault();
      event.stopImmediatePropagation();
      open(url, link);
    }, true);

    // Craft opens its own editor on a double-click; submissions open here instead.
    window.addEventListener('dblclick', (event) => {
      const target = event.target instanceof Element ? event.target : null;
      if (!target || !inIndex(target)) {
        return;
      }
      // A double-click on the link itself: its clicks opened the slide-out, and Craft 6 would go to the page now.
      const own = target.closest('a[href]');
      if (own && submissionUrl(own.getAttribute('href'))) {
        event.preventDefault();
        event.stopImmediatePropagation();
        return;
      }
      if (target.closest('a[href], button, input, select, textarea, [role=button]')) {
        return;
      }
      const row = target.closest('tr, li, .element, [data-id]');
      const link = row ? Array.from(row.querySelectorAll('a[href]')).find((a) => submissionUrl(a.getAttribute('href'))) : null;
      if (!link) {
        return;
      }
      event.preventDefault();
      event.stopImmediatePropagation();
      open(submissionUrl(link.getAttribute('href')), link);
    }, true);
  }

  window.QuickForms = window.QuickForms || {};
  window.QuickForms.inbox = inbox;

  // The submissions index starts the inbox itself, as Craft 6 runs no script of the template's there.
  const start = () => {
    if (!/\/quick-forms\/submissions\/?$/.test(window.location.pathname)) {
      return;
    }
    inbox({});
    let id = null;
    try {
      id = window.sessionStorage.getItem(FOCUS_KEY);
      window.sessionStorage.removeItem(FOCUS_KEY);
    } catch (error) {
      return;
    }
    if (id) {
      focusSubmission(id);
    }
  };
  // At once, not when the page is ready: Craft 6 follows links from a listener of its own, added after this script.
  start();
})();

/*
 * Quick Forms: the exports list shows how far each running export got, and reloads once one is ready.
 */
(function () {
  'use strict';

  function exportProgress(strings) {
    const cells = Array.from(document.querySelectorAll('[data-qf-export-status]'));
    if (cells.length === 0) {
      return;
    }
    let left = cells.length;
    const poll = async (cell) => {
      try {
        const response = await fetch(cell.dataset.qfExportStatus, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const data = await response.json();
        const text = cell.querySelector('[data-qf-export-text]');
        if (data.state === 'queued' || data.state === 'running') {
          if (text) {
            text.textContent = `${strings.states[data.state] || data.state} · ${strings.of.replace('{done}', data.done.toLocaleString()).replace('{total}', data.total.toLocaleString())}`;
          }
          window.setTimeout(() => poll(cell), 2000);
          return;
        }
      } catch (error) {
        return;
      }
      left -= 1;
      if (left === 0) {
        window.location.reload();
      }
    };
    cells.forEach((cell) => window.setTimeout(() => poll(cell), 1500));
  }

  window.QuickForms = window.QuickForms || {};
  window.QuickForms.exportProgress = exportProgress;
})();
