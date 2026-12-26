/*
 * Checks the front-end core's captcha module in a real browser, with each captcha's script replaced by a fake and
 * the server by recorded answers, so nothing leaves this machine: the script loads only when the visitor moves
 * into the form (or after consent, when the form waits for it), and the captcha's answer goes with the post.
 *
 *   node tests/browser/captcha-check.mjs
 *
 * Set CHROME to use another browser than Playwright's own. Exits 1 if any check fails.
 */
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const dist = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../src/web/assets/front/dist');
const origin = 'https://qf.test';

/** Stand-ins for the captchas' scripts: each shows its widget and answers with a known token. */
const fakes = {
  'challenges.cloudflare.com': `window.turnstile = { render(element, options) { element.dataset.rendered = 'turnstile:' + options.sitekey; setTimeout(() => options.callback('turnstile-token'), 50); return 'w1'; } };`,
  'js.hcaptcha.com': `window.hcaptcha = { render(element, options) { element.dataset.rendered = 'hcaptcha:' + options.sitekey; return 'h1'; }, execute() { return Promise.resolve({ response: 'hcaptcha-token' }); } };`,
  'www.google.com': `window.grecaptcha = { ready(callback) { callback(); }, execute(key, options) { window.recaptchaCall = key + ':' + options.action; return Promise.resolve('recaptcha-token'); } };`,
  'cdn.jsdelivr.net': `window.frcaptcha = { createWidget({ element, sitekey }) { element.dataset.rendered = 'friendlycaptcha:' + sitekey; setTimeout(() => element.dispatchEvent(new CustomEvent('frc:widget.complete', { detail: { response: 'friendlycaptcha-token' } })), 50); } };`,
};
const fields = {
  turnstile: 'cf-turnstile-response',
  hcaptcha: 'h-captcha-response',
  recaptcha: 'g-recaptcha-response',
  friendlycaptcha: 'frc-captcha-response',
};

const browser = await chromium.launch({ executablePath: process.env.CHROME });
let failed = 0;

function report(name, ok, detail = '') {
  failed += ok ? 0 : 1;
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}${detail ? `: ${detail}` : ''}`);
}

const consentMessage = 'Allow the spam check first.';

function page(provider, consent) {
  return `<!doctype html><html lang="en"><head><title>Captcha</title></head><body>
    <div data-qf-root><form method="post" data-qf data-qf-context="${origin}/context" data-qf-classes="{}" data-qf-text="{}">
      <label for="name">Name</label><input id="name" name="name">
      <div data-qf-captcha="${provider}" data-qf-sitekey="site-key"${consent ? ` data-qf-consent data-qf-consent-message="${consentMessage}"` : ''}></div>
      <div data-qf-summary hidden tabindex="-1"><h2 data-qf-summary-title></h2><ul data-qf-summary-list></ul></div>
      <div role="status" data-qf-status></div>
      <button type="submit">Send</button>
    </form></div>
    <script type="module" src="${origin}/dist/quick-forms.js"></script>
  </body></html>`;
}

async function run(provider, consent = false) {
  const context = await browser.newContext();
  const tab = await context.newPage();
  const loaded = [];
  let posted = null;
  await context.route('**/*', async (route) => {
    const request = route.request();
    const url = new URL(request.url());
    if (url.origin === origin) {
      // The form posts to its own page. The funnel's counts post there too, and aren't the form being sent.
      if (request.method() === 'POST') {
        const body = request.postData() ?? '';
        if (/qf(\[|%5B)step(\]|%5D)/.test(body)) {
          return route.fulfill({ contentType: 'application/json', body: '{}' });
        }
        posted = body;
        return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ success: true, message: 'Thanks.' }) });
      }
      if (url.pathname === '/form') {
        return route.fulfill({ contentType: 'text/html', body: page(provider, consent) });
      }
      if (url.pathname === '/context') {
        return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ stamp: '1.a.b', wait: 0 }) });
      }
      if (url.pathname.startsWith('/dist/')) {
        return route.fulfill({ contentType: 'text/javascript', body: readFileSync(path.join(dist, url.pathname.slice(6))) });
      }
    }
    if (fakes[url.host]) {
      loaded.push(url.href);
      return route.fulfill({ contentType: 'text/javascript', body: fakes[url.host] });
    }
    return route.abort();
  });

  await tab.goto(`${origin}/form`);
  await tab.waitForFunction(() => globalThis.QuickForms);
  await tab.waitForTimeout(200);
  report(`${provider}: nothing loads with the page`, loaded.length === 0, loaded.join(', '));

  await tab.focus('#name');
  if (consent) {
    await tab.waitForTimeout(300);
    report(`${provider}: nothing loads before consent`, loaded.length === 0, loaded.join(', '));
    await tab.fill('#name', 'Ada');
    await tab.click('[type="submit"]');
    await tab.waitForSelector('[data-qf-summary]:not([hidden])', { timeout: 5000 }).catch(() => {});
    const title = await tab.locator('[data-qf-summary-title]').textContent();
    report(`${provider}: without consent, the form isn't sent and says why`, posted === null && title === consentMessage, String(title));
    await tab.evaluate(() => globalThis.QuickForms.consent());
  }
  await tab.waitForFunction(() => document.querySelector('[data-qf-captcha]').dataset.rendered || window.grecaptcha, null, { timeout: 5000 }).catch(() => {});
  report(`${provider}: the script loads when the visitor starts the form`, loaded.length === 1, loaded.join(', '));

  await tab.fill('#name', 'Ada');
  await tab.click('[type="submit"]');
  await tab.waitForSelector('[data-qf-success]', { timeout: 10000 }).catch(() => {});
  const field = fields[provider];
  report(`${provider}: the answer goes with the post`, posted !== null && posted.includes(`name="${field}"`) && posted.includes(`${provider}-token`));
  if (provider === 'recaptcha') {
    report('recaptcha: scores the post as it\'s sent', (await tab.evaluate(() => window.recaptchaCall)) === 'site-key:submit');
  }
  await context.close();
}

for (const provider of Object.keys(fields)) {
  await run(provider);
}
await run('turnstile', true);

await browser.close();
process.exit(failed > 0 ? 1 : 0);
