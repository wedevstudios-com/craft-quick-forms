/*!
 * Quick Forms: the optional captchas. The core loads this only for a form that has one.
 *
 * The captcha's script loads when the visitor first moves into the form, not with the page, or after the site
 * calls `QuickForms.consent()` when the captcha waits for consent. Its answer is added to the post before it's
 * sent. Without consent, nothing loads, and the form isn't sent: it says why.
 */

/** Where each captcha's script comes from. */
const SCRIPTS = {
  turnstile: () => 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit',
  hcaptcha: () => 'https://js.hcaptcha.com/1/api.js?render=explicit&recaptchacompat=off',
  recaptcha: (siteKey) => `https://www.google.com/recaptcha/api.js?render=${encodeURIComponent(siteKey)}`,
  friendlycaptcha: () => 'https://cdn.jsdelivr.net/npm/@friendlycaptcha/sdk@0.1/site.min.js',
};

/** The field each captcha's answer is posted in. */
const FIELDS = {
  turnstile: 'cf-turnstile-response',
  hcaptcha: 'h-captcha-response',
  recaptcha: 'g-recaptcha-response',
  friendlycaptcha: 'frc-captcha-response',
};

/** How long to wait for a captcha's answer before sending without it, in milliseconds. */
const TIMEOUT = 30000;

/** @type {Map<string, Promise<void>>} */
const loaded = new Map();

/**
 * @param {HTMLFormElement} form
 */
export function init(form) {
  const box = form.querySelector('[data-qf-captcha]');
  const provider = box?.dataset.qfCaptcha ?? '';
  const siteKey = box?.dataset.qfSitekey ?? '';
  if (!box || !SCRIPTS[provider] || siteKey === '') {
    return;
  }
  const allowed = () => box.dataset.qfConsent === undefined || globalThis.QuickForms?.hasConsent?.();
  /** @type {Promise<() => Promise<string>>|null} */
  let widget = null;
  const load = () => {
    widget ??= script(provider, siteKey).then(() => render(provider, box, siteKey));
    return widget;
  };
  const start = () => {
    if (allowed()) {
      load();
    } else {
      document.addEventListener('qf:consent', () => load(), { once: true });
    }
  };
  form.addEventListener('focusin', start, { once: true });
  form.addEventListener('qf:beforesend', (event) => {
    if (!allowed()) {
      // The server wouldn't accept the post without the captcha's answer: say why instead.
      event.detail.cancel(box.dataset.qfConsentMessage ?? '');
      return;
    }
    const { data, waitFor } = event.detail;
    waitFor(
      load()
        .then((respond) => withTimeout(respond()))
        .then((answer) => {
          if (answer) {
            data.set(FIELDS[provider], answer);
          }
        })
        .catch(() => {}),
    );
  });
}

/**
 * Loads a captcha's script once per page.
 *
 * @param {string} provider
 * @param {string} siteKey
 * @returns {Promise<void>}
 */
function script(provider, siteKey) {
  if (!loaded.has(provider)) {
    loaded.set(
      provider,
      new Promise((resolve, reject) => {
        const element = document.createElement('script');
        element.src = SCRIPTS[provider](siteKey);
        element.async = true;
        if (provider === 'friendlycaptcha') {
          element.type = 'module';
        }
        element.addEventListener('load', () => resolve());
        element.addEventListener('error', () => reject(new Error(`The ${provider} script didn't load.`)));
        document.head.append(element);
      }),
    );
  }
  return loaded.get(provider);
}

/**
 * Waits until a global the captcha's script defines is there.
 *
 * @param {() => any} find
 * @returns {Promise<any>}
 */
function ready(find) {
  return new Promise((resolve, reject) => {
    const started = Date.now();
    const check = () => {
      const found = find();
      if (found) {
        resolve(found);
      } else if (Date.now() - started > TIMEOUT) {
        reject(new Error('The captcha didn’t start.'));
      } else {
        setTimeout(check, 50);
      }
    };
    check();
  });
}

/**
 * Shows the captcha in its box and returns what gets its answer.
 *
 * @param {string} provider
 * @param {HTMLElement} box
 * @param {string} siteKey
 * @returns {Promise<() => Promise<string>>}
 */
async function render(provider, box, siteKey) {
  if (provider === 'recaptcha') {
    // Version 3 shows nothing: it scores the visitor when the form is sent.
    const api = await ready(() => globalThis.grecaptcha?.execute && globalThis.grecaptcha);
    return () => new Promise((resolve) => api.ready(resolve)).then(() => api.execute(siteKey, { action: 'submit' }));
  }

  let answer = '';
  /** @type {((value: string) => void)[]} */
  const waiting = [];
  const answered = (value) => {
    answer = String(value ?? '');
    waiting.splice(0).forEach((resolve) => resolve(answer));
  };
  const next = () => (answer !== '' ? Promise.resolve(answer) : new Promise((resolve) => waiting.push(resolve)));

  if (provider === 'turnstile') {
    const api = await ready(() => globalThis.turnstile);
    api.render(box, { sitekey: siteKey, callback: answered, 'expired-callback': () => answered(''), 'response-field': false });
    return next;
  }
  if (provider === 'hcaptcha') {
    const api = await ready(() => globalThis.hcaptcha);
    const id = api.render(box, { sitekey: siteKey, callback: answered, 'expired-callback': () => answered('') });
    return () => {
      if (answer === '') {
        // Shows the challenge, if hCaptcha wants one.
        Promise.resolve(api.execute(id, { async: true })).then((result) => answered(result?.response ?? '')).catch(() => {});
      }
      return next();
    };
  }
  // Friendly Captcha.
  const api = await ready(() => globalThis.frcaptcha);
  box.addEventListener('frc:widget.complete', (event) => answered(event.detail?.response ?? ''));
  box.addEventListener('frc:widget.expire', () => answered(''));
  api.createWidget({ element: box, sitekey: siteKey, startMode: 'auto' });
  return next;
}

/**
 * @param {Promise<string>} promise
 * @returns {Promise<string>}
 */
function withTimeout(promise) {
  return Promise.race([promise, new Promise((resolve) => setTimeout(() => resolve(''), TIMEOUT))]);
}
