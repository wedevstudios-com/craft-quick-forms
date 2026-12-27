/*
 * Fills in a form of three pages in a real browser: one page at a time, Next checks the page on the server, a rule
 * shows a field and another a page, a calculation follows the answers, a repeater adds and removes items, "Save and
 * continue later" gives a link that fills the answers in again in another browser, the review step lists the
 * answers, and the form is sent. Checks focus, the progress, that the page asks nothing of other hosts, and runs
 * axe on each step. Works on Craft 5 and Craft 6.
 *
 *   node tests/browser/pages-check.mjs <siteUrl> [pageUrl]
 *
 * The site needs the test site's form page and the `fixtureOrder` form, which `php tests/dev-site update` adds.
 * `pageUrl` replaces the form page, for a copy of it served by another site (such as one cached by Blitz). With
 * SAVED_COPY set to an HTML file, the browser gets that file for `pageUrl` instead of asking the site, as a static
 * copy of the page on a CDN would be served: `curl -s '<siteUrl>/qf/form?form=fixtureOrder' > copy.html`.
 * With FUNNEL_DB set to the site's PostgreSQL database, it also checks that the form's funnel counted this run and
 * nothing else: three views and starts, the second page reached twice, the third once, and one post sent.
 * Set CHROME to use another browser than Playwright's own. Exits 1 if any check fails.
 */
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const axePath = require.resolve('axe-core/axe.min.js');
const [base, pageUrl] = process.argv.slice(2);
const root = base.replace(/\/$/, '');
const url = pageUrl ?? `${root}/qf/form?form=fixtureOrder&utm_source=check&ref=pages`;

const savedCopy = process.env.SAVED_COPY ? readFileSync(process.env.SAVED_COPY) : null;
const pageAddress = url.split('#')[0];

/**
 * The form's funnel counts, by step, read straight from the site's database. All days together: the plugin counts
 * by the day in the site's time zone, which needn't be the database's, and a run may cross midnight.
 */
const funnel = () => Object.fromEntries(execFileSync('psql', ['-d', process.env.FUNNEL_DB, '-At', '-F', ' ', '-c',
  `select f.step, sum(f.hits) from quickforms_funnel f join quickforms_forms q on q.id = f."formId"
   where q.handle = 'fixtureOrder' group by f.step`], { encoding: 'utf8' })
  .trim().split('\n').filter(Boolean).map((line) => line.split(' ')).map(([step, hits]) => [step, Number(hits)]));
const counted = process.env.FUNNEL_DB ? funnel() : null;

const browser = await chromium.launch({ executablePath: process.env.CHROME });
let failed = 0;

function report(name, ok, detail = '') {
  failed += ok ? 0 : 1;
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}${detail ? `: ${detail}` : ''}`);
}

async function open(address) {
  const context = await browser.newContext({ locale: 'en-GB' });
  if (savedCopy) {
    // Only the page itself: on Craft 6 a form posts to its own page, and those posts go on to the site.
    await context.route((address) => address.href.split('#')[0] === pageAddress, (route) => (route.request().method() === 'GET'
      ? route.fulfill({ body: savedCopy, contentType: 'text/html; charset=utf-8' })
      : route.continue()));
  }
  const page = await context.newPage();
  const hosts = new Set();
  const errors = [];
  page.on('request', (request) => hosts.add(new URL(request.url()).host));
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto(address);
  await page.waitForFunction(() => document.querySelector('[data-qf-next]') && !document.querySelector('[data-qf-next]').hidden);
  return { context, page, hosts, errors };
}

const visiblePages = (page) => page.$$eval('[data-qf-page]', (pages) => pages.filter((item) => !item.hidden).map((item) => item.querySelector('[data-qf-page-title]')?.textContent.trim()));
const progress = (page) => page.$eval('[data-qf-progress-text]', (element) => element.textContent.trim()).catch(() => '');
const focused = (page) => page.evaluate(() => document.activeElement?.textContent?.trim() || document.activeElement?.id || '');

async function axe(page, step) {
  await page.addScriptTag({ path: axePath });
  const result = await page.evaluate(async () => {
    const { violations } = await window.axe.run(document.querySelector('[data-qf-root]'), { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] });
    return violations.map((violation) => `${violation.id} (${violation.nodes.length})`);
  });
  report(`axe finds nothing on ${step}`, result.length === 0, result.join(', '));
}

const { context, page, hosts, errors } = await open(url);
const origin = new URL(url).host;
const orderPages = await page.$$eval('[data-qf-page]', (pages) => pages.map((item) => item.dataset.qfPage));

// Page 1.
report('shows the first page only', JSON.stringify(await visiblePages(page)) === JSON.stringify(['You']), JSON.stringify(await visiblePages(page)));
report('counts the pages the rules leave, and the review', await progress(page) === 'Page 1 of 3', await progress(page));
report('hides the company field until a business orders', await page.locator('[data-qf-field="company"]').isHidden());
report('hides Send until the last step', await page.locator('[data-qf-submit]').isHidden());
await axe(page, 'the first page');

await page.click('[data-qf-next]');
await page.waitForSelector('[data-qf-summary]:not([hidden])');
const firstErrors = await page.$$eval('[data-qf-summary-list] a', (links) => links.map((link) => link.getAttribute('href')));
report('Next checks the page on the server and stays', firstErrors.length === 2 && JSON.stringify(await visiblePages(page)) === '["You"]', JSON.stringify(firstErrors));
report('the summary takes focus', await page.evaluate(() => document.activeElement?.hasAttribute('data-qf-summary')));

await page.check('input[name="customer"][value="business"]');
await page.waitForSelector('[data-qf-field="company"]:not([hidden])');
report('a rule shows the company field for a business', true);
await page.fill('input[name="company"]', 'Acme');
await page.fill('input[name="email"]', 'buyer@example.com');
await page.press('input[name="email"]', 'Enter');
await page.waitForFunction(() => [...document.querySelectorAll('[data-qf-page]')][1].hidden === false);
report('Enter in a field goes to the next page', JSON.stringify(await visiblePages(page)) === '["Your order"]', JSON.stringify(await visiblePages(page)));
report('focus moves to the page’s title', await focused(page) === 'Your order', await focused(page));
report('the errors went with the page', await page.locator('[data-qf-summary]').isHidden());

// Page 2: a calculation and a repeater.
await page.fill('input[name="quantity"]', '30');
await page.fill('input[name="price"]', '4');
await page.waitForFunction(() => document.querySelector('[data-qf-calc="total"]').textContent.includes('120'));
report('the calculation follows the answers', (await page.textContent('[data-qf-calc="total"]')).trim() === '€120.00', await page.textContent('[data-qf-calc="total"]'));
await page.waitForFunction(() => document.querySelector('[data-qf-progress-text]').textContent.includes('of 4'));
report('a big order adds the delivery page to the progress', await progress(page) === 'Page 2 of 4', await progress(page));

report('a repeater with no least starts with one item', await page.locator('[data-qf-field="people"] [data-qf-item]:not(template [data-qf-item])').count() === 1);
await page.fill('input[name="people[0][name]"]', 'Ada');
await page.click('[data-qf-field="people"] [data-qf-add]');
report('Add puts in an item and focuses its first input', await page.evaluate(() => document.activeElement?.name) === 'people[1][name]', await page.evaluate(() => document.activeElement?.name));
await page.fill('input[name="people[1][name]"]', 'Bo');
await page.click('[data-qf-field="people"] [data-qf-add]');
report('the most items hides Add', await page.locator('[data-qf-field="people"] [data-qf-add]').isHidden());
const titles = await page.$$eval('[data-qf-field="people"] [data-qf-item-title]', (items) => items.filter((item) => !item.closest('template')).map((item) => item.textContent.trim()));
report('items are numbered', JSON.stringify(titles) === '["Person 1","Person 2","Person 3"]', JSON.stringify(titles));
await page.click('[data-qf-field="people"] [data-qf-item]:nth-child(3) [data-qf-remove]');
report('Remove takes an item out and shows Add again', await page.locator('[data-qf-field="people"] [data-qf-add]').isVisible());
await axe(page, 'the second page');

// Save, and carry on in another browser.
await page.click('[data-qf-save]');
await page.waitForSelector('[data-qf-saved]:not([hidden]) a');
const link = await page.getAttribute('[data-qf-saved] a', 'href');
report('Save gives a link with the token after #', /#qf-resume=[0-9a-f]{8}\.[A-Za-z0-9_-]{40,}$/.test(link ?? ''), link);
report('the saved message takes focus', await page.evaluate(() => document.activeElement?.hasAttribute('data-qf-saved')));

const other = await open(link);
await other.page.waitForSelector('[data-qf-saved]:not([hidden])');
await other.page.waitForFunction(() => document.querySelector('input[name="people[1][name]"]'));
report('the link fills the answers in again', await other.page.inputValue('input[name="company"]') === 'Acme'
  && await other.page.inputValue('input[name="people[1][name]"]') === 'Bo'
  && await other.page.isChecked('input[name="customer"][value="business"]'));
report('…and opens the page it was saved on', JSON.stringify(await visiblePages(other.page)) === '["Your order"]', JSON.stringify(await visiblePages(other.page)));
report('…and takes the token out of the address bar', !other.page.url().includes('qf-resume'), other.page.url());
report('…and works the calculation out again', (await other.page.textContent('[data-qf-calc="total"]')).trim() === '€120.00');

// Page 3 and the review, in the second browser.
await other.page.click('[data-qf-next]');
await other.page.waitForFunction(() => [...document.querySelectorAll('[data-qf-page]')][2].hidden === false);
report('a rule’s page shows for a big order', JSON.stringify(await visiblePages(other.page)) === '["Delivery"]');
await other.page.fill('textarea[name="delivery"]', 'Back door');
await other.page.click('[data-qf-next]');
await other.page.waitForSelector('[data-qf-review]:not([hidden])');
const review = await other.page.$$eval('[data-qf-review] dt', (terms) => terms.map((term) => term.textContent.trim()));
report('the review lists what shows', JSON.stringify(review) === JSON.stringify(['Who is ordering?', 'Company name', 'Email', 'How many boxes', 'Price per box', 'Total', 'Who should we tell when it ships?', 'Delivery notes']), JSON.stringify(review));
report('the review step has Send', await other.page.locator('[data-qf-submit]').isVisible() && await other.page.locator('[data-qf-next]').isHidden());
await axe(other.page, 'the review');
await other.page.click('[data-qf-review] dd button >> nth=3');
report('Change goes back to the field', await other.page.evaluate(() => document.activeElement?.name) === 'quantity', await other.page.evaluate(() => document.activeElement?.name));
await other.page.fill('input[name="quantity"]', '2');
await other.page.waitForFunction(() => document.querySelector('[data-qf-progress-text]').textContent.includes('of 3'));
report('a small order skips the delivery page again', await progress(other.page) === 'Page 2 of 3', await progress(other.page));
await other.page.click('[data-qf-next]');
await other.page.waitForSelector('[data-qf-review]:not([hidden])');
await other.page.click('[data-qf-submit]');
await other.page.waitForSelector('[data-qf-success]', { timeout: 20000 }).catch(() => {});
report('the form is sent', await other.page.locator('[data-qf-success]').count() === 1);

// The link is used up.
const used = await open(link);
await used.page.waitForSelector('[data-qf-saved]:not([hidden])');
report('a used link says so', (await used.page.textContent('[data-qf-saved]')).includes('expired or was already used'));

if (counted) {
  // The beacons go as each page closes: give the last ones a moment.
  await Promise.all([context.close(), other.context.close(), used.context.close()]);
  await new Promise((resolve) => setTimeout(resolve, 1000));
  const now = funnel();
  const added = Object.fromEntries(Object.entries(now).map(([step, hits]) => [step, hits - (counted[step] ?? 0)]).filter(([, hits]) => hits));
  const [, second, third] = orderPages;
  const expected = { view: 3, start: 3, [`page:${second}`]: 2, [`page:${third}`]: 1, submit: 1 };
  const sorted = (object) => JSON.stringify(Object.fromEntries(Object.entries(object).sort()));
  report('the funnel counted this run and nothing else', sorted(added) === sorted(expected), sorted(added));
}

for (const [name, run] of [['first', { hosts, errors }], ['second', other], ['third', used]]) {
  report(`the ${name} browser asked nothing of other hosts`, [...run.hosts].every((host) => host === origin), [...run.hosts].join(', '));
  report(`the ${name} browser had no script errors`, run.errors.length === 0, run.errors.join(' | '));
}

await browser.close();
process.exit(failed ? 1 : 0);
