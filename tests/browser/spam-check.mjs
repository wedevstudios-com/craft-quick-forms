/*
 * Sends a form with spam checks from a real browser: a person who types gets through, a person who fills the
 * form in at once gets through after a short wait, and a bot that fills in the honeypot, one that runs no scripts
 * and one that replays a post are caught. Also checks that the page asks nothing of any other host, and that the
 * tab key never reaches the honeypot. Works on Craft 5 and Craft 6.
 *
 *   node tests/browser/spam-check.mjs <siteUrl> [formHandle]
 *
 * The site needs the test site's form page and the `fixtureSpam` form, which `php tests/dev-site update` adds:
 * the default spam checks, with a message for caught posts so they can be told from good ones.
 * Set CHROME to use another browser than Playwright's own. Exits 1 if any check fails.
 */
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const [base, handle = 'fixtureSpam'] = process.argv.slice(2);
const root = base.replace(/\/$/, '');
const url = `${root}/qf/form?form=${encodeURIComponent(handle)}`;
const caught = 'The spam checks caught this post.';

const browser = await chromium.launch({ executablePath: process.env.CHROME });
let failed = 0;

function report(name, ok, detail = '') {
  failed += ok ? 0 : 1;
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}${detail ? `: ${detail}` : ''}`);
}

/**
 * A page of the form in a new browser context, with every request's host noted.
 */
async function open(options = {}) {
  const context = await browser.newContext(options);
  const page = await context.newPage();
  const hosts = new Set();
  const posts = [];
  page.on('request', (request) => {
    hosts.add(new URL(request.url()).host);
    if (request.method() === 'POST') {
      posts.push({ body: request.postData() ?? '', type: request.headers()['content-type'] ?? '' });
    }
  });
  await page.goto(url);
  return { context, page, hosts, posts };
}

/** What the page shows after a post: `success`, `caught`, `errors` or `nothing`. */
async function outcome(page) {
  await page.waitForSelector('[data-qf-success], [data-qf-summary]:not([hidden])', { timeout: 15000 }).catch(() => {});
  if (await page.locator('[data-qf-success]').count()) {
    return 'success';
  }
  const summary = await page.locator('[data-qf-summary]:not([hidden])').textContent().catch(() => null);
  if (summary === null) {
    return 'nothing';
  }
  return summary.includes(caught) ? 'caught' : 'errors';
}

async function typeGood(page, delay) {
  for (const [name, text] of [['firstName', 'Ada'], ['email', 'ada@example.com'], ['message', 'Could you call me back, please?']]) {
    if (delay > 0) {
      await page.click(`[name="${name}"]`);
      await page.keyboard.type(text, { delay });
    } else {
      await page.fill(`[name="${name}"]`, text);
    }
  }
  await page.check('[name="privacy"]');
}

// A person who types.
{
  const { context, page, hosts, posts } = await open();
  await typeGood(page, 40);
  await page.click('[data-qf] [type="submit"]');
  const result = await outcome(page);
  report('a person who types gets through', result === 'success', result);
  const post = posts.at(-1)?.body ?? '';
  report('the post carries a start stamp and a proof of work', post.includes('qf[stamp]') && post.includes('qf[pow]'));
  const others = [...hosts].filter((host) => host !== new URL(root).host);
  report('the page asks nothing of other hosts', others.length === 0, others.join(', '));
  await context.close();
}

// A person whose browser fills the form in at once, and who sends it straight away.
{
  const { context, page } = await open();
  const started = Date.now();
  await page.focus('[name="firstName"]');
  await typeGood(page, 0);
  await page.click('[data-qf] [type="submit"]');
  const result = await outcome(page);
  const seconds = (Date.now() - started) / 1000;
  report('a person who sends at once waits, and gets through', result === 'success' && seconds >= 2.5, `${result} after ${seconds.toFixed(1)} s`);
  await context.close();
}

// The tab key goes through the fields and the button, never to the honeypot.
{
  const { context, page } = await open();
  await page.focus('[name="firstName"]');
  const reached = [];
  for (let i = 0; i < 30; i++) {
    reached.push(await page.evaluate(() => document.activeElement?.getAttribute('name') ?? document.activeElement?.tagName));
    await page.keyboard.press('Tab');
  }
  report('the tab key never reaches the honeypot', !reached.includes('qf[url]'));
  await context.close();
}

// A bot that fills in every field it finds.
{
  const { context, page } = await open();
  await typeGood(page, 0);
  await page.evaluate(() => { document.querySelector('[name="qf[url]"]').value = 'https://spam.example'; });
  await page.waitForTimeout(3500);
  await page.click('[data-qf] [type="submit"]');
  const result = await outcome(page);
  report('a bot that fills in the honeypot is caught', result === 'caught', result);
  await context.close();
}

// A bot that runs no scripts.
{
  const { context, page } = await open({ javaScriptEnabled: false });
  await typeGood(page, 0);
  await Promise.all([page.waitForNavigation(), page.click('[data-qf] [type="submit"]')]);
  const result = await outcome(page);
  report('a bot without scripts is caught', result === 'caught', result);
  await context.close();
}

// A bot that sends a person's post again.
{
  const { context, page, posts } = await open();
  await typeGood(page, 0);
  await page.click('[data-qf] [type="submit"]');
  const first = await outcome(page);
  // The same body, byte for byte, as the browser sent it.
  const { body, type } = posts.at(-1) ?? { body: '', type: '' };
  const replay = await page.evaluate(async ([target, body, type]) => {
    const response = await fetch(target, {
      method: 'POST',
      body,
      headers: { Accept: 'application/json', 'Content-Type': type },
      credentials: 'same-origin',
    });
    return response.json();
  }, [url, body, type]);
  report('a post sent again is caught', first === 'success' && replay.success === false && replay.message === caught, JSON.stringify(replay));
  await context.close();
}

await browser.close();
process.exit(failed > 0 ? 1 : 0);
