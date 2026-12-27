/*
 * Checks the forms the plugin prints on site pages with axe-core (WCAG 2.2 AA), for each theme, at a desktop and a
 * phone width: the form as it loads, with the errors of an empty post shown by the front-end core, with the
 * errors of a post without the core (as without JavaScript), and the message after a good post. Works on Craft 5 and Craft 6.
 *
 *   node tests/a11y/front-axe.mjs <siteUrl> [formHandle]
 *
 * The site needs the test site's form page (`php tests/dev-site update craft5|craft6` links it) and a form like
 * the contact fixture (tests/fixtures/forms/contact.json, imported as `fixtureContact` by default). The Tailwind
 * and Bootstrap themes are checked on their markup without the frameworks' stylesheets, so without the rules about
 * size and colour. Only what the plugin prints (inside `[data-qf-root]`) is checked.
 * Then the form of three pages (`fixtureOrder`, tests/fixtures/forms/order.json) in each theme: its first page, its
 * second with two repeater items, the review step, and all its pages at once as a browser without JavaScript gets
 * them. Then the form with upload and signature fields (`fixtureClaim`, tests/fixtures/forms/claim.json): as it
 * loads, with a file listed and another refused, and with a file kept after a post with errors without JavaScript.
 * Then the form with the remaining field types (`fixtureFields`, tests/fixtures/forms/fields.json), as it loads and
 * with a second table row and the errors of an empty post; in the plain theme, each also at 320 pixels, where the
 * page mustn't scroll sideways. Last the survey shown one question at a time (`fixtureSurvey`,
 * tests/fixtures/forms/survey.json): its first question, a star rating, a scale from 0 to 10, the poll's results
 * after a post, and the whole form without JavaScript.
 * Set CHROME to use another browser than Playwright's own. Exits 1 if anything is serious or critical.
 */
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const axeSource = readFileSync(path.join(process.env.AXE_CORE || path.dirname(require.resolve('axe-core')), 'axe.min.js'), 'utf8');
const [base, handle = 'fixtureContact'] = process.argv.slice(2);
const root = base.replace(/\/$/, '');
const themes = ['plain', 'tailwind', 'bootstrap'];
const widths = [1280, 390];

const browser = await chromium.launch({ executablePath: process.env.CHROME });
let bad = 0;
let checked = 0;

/**
 * Rules about how things look. Without the Tailwind or Bootstrap stylesheet nothing has its size or colour, so for
 * those themes these rules would judge the browser's defaults, not the theme: the class maps give targets their
 * size (`py-1`) and errors their colour in each framework instead.
 */
const lookRules = ['target-size', 'color-contrast'];

async function check(page, name, theme) {
  const rules = Object.fromEntries((theme === 'plain' ? [] : lookRules).map((id) => [id, { enabled: false }]));
  for (const width of widths) {
    await page.setViewportSize({ width, height: 4000 });
    await page.waitForTimeout(150);
    await page.evaluate(axeSource);
    const violations = await page.evaluate((rules) => window.axe
      .run({ include: [['[data-qf-root]']] }, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'], rules })
      .then((result) => result.violations.map(({ id, impact, nodes }) => ({ id, impact, targets: nodes.slice(0, 5).map((node) => node.target.join(' ')) }))), rules);
    for (const { id, impact, targets } of violations) {
      bad += ['serious', 'critical'].includes(impact) ? 1 : 0;
      console.log(`${name} [${width}] ${impact} ${id}\n    ${targets.join('\n    ')}`);
    }
  }
  checked += 1;
}

/**
 * Whether the form fits 320 CSS pixels (WCAG 1.4.10) without scrolling sideways, as on a phone or at 400% zoom. A
 * table may scroll inside itself, as two-dimensional content may.
 */
async function reflows(page, name) {
  await page.setViewportSize({ width: 320, height: 4000 });
  await page.waitForTimeout(150);
  const wide = await page.evaluate(() => document.documentElement.scrollWidth);
  if (wide > 320) {
    bad += 1;
    console.log(`${name} [320] is ${wide} pixels wide: the page scrolls sideways`);
  }
}

/** Fills the fields of the contact fixture that make a good post. */
async function fillGood(page) {
  await page.fill('[name="firstName"]', 'Ada');
  await page.fill('[name="email"]', 'ada@example.com');
  await page.fill('[name="message"]', 'Hello');
  await page.check('[name="privacy"]');
}

for (const theme of themes) {
  const url = `${root}/qf/form?form=${encodeURIComponent(handle)}&theme=${theme}`;

  // With the front-end core.
  const context = await browser.newContext();
  const page = await context.newPage();
  await page.goto(url);
  await check(page, `${theme}: the form`, theme);
  await page.click('[data-qf] [type="submit"]');
  await page.waitForSelector('[data-qf-summary]:not([hidden])');
  await check(page, `${theme}: errors shown by the script`, theme);
  const focused = await page.evaluate(() => document.activeElement?.hasAttribute('data-qf-summary'));
  if (!focused) {
    bad += 1;
    console.log(`${theme}: the error summary doesn't have the focus after a failed post`);
  }
  await fillGood(page);
  await page.click('[data-qf] [type="submit"]');
  await page.waitForSelector('[data-qf-success]');
  await check(page, `${theme}: the message`, theme);
  await context.close();

  // Without the front-end core: the page as a browser without JavaScript sends it. (Pages with JavaScript off
  // can't run axe, so the core's file is blocked instead.)
  const plain = await browser.newContext();
  await plain.route(/\/quick-forms\.js/, (route) => route.abort());
  const noScript = await plain.newPage();
  await noScript.goto(url);
  // The browser's own check of required fields would stop the empty post: skip it, to see the server's answer.
  await noScript.evaluate(() => { document.querySelector('[data-qf]').noValidate = true; });
  await Promise.all([noScript.waitForNavigation(), noScript.click('[data-qf] [type="submit"]')]);
  if (await noScript.locator('[data-qf-summary]:not([hidden])').count() !== 1) {
    bad += 1;
    console.log(`${theme}: a post without JavaScript doesn't show the error summary`);
  }
  await check(noScript, `${theme}: errors without JavaScript`, theme);
  await fillGood(noScript);
  await Promise.all([noScript.waitForNavigation(), noScript.click('[data-qf] [type="submit"]')]);
  if (await noScript.locator('[data-qf-success]').count() !== 1) {
    bad += 1;
    console.log(`${theme}: a good post without JavaScript doesn't show the message`);
  }
  await plain.close();
}

// The form of three pages.
for (const theme of themes) {
  const url = `${root}/qf/form?form=fixtureOrder&theme=${theme}`;
  const context = await browser.newContext();
  const page = await context.newPage();
  await page.goto(url);
  await page.waitForFunction(() => document.querySelector('[data-qf-next]') && !document.querySelector('[data-qf-next]').hidden);
  await check(page, `${theme}: the first of three pages`, theme);
  await page.check('[name="customer"][value="business"]');
  await page.fill('[name="company"]', 'Acme');
  await page.fill('[name="email"]', 'buyer@example.com');
  await page.click('[data-qf-next]');
  await page.waitForFunction(() => [...document.querySelectorAll('[data-qf-page]')][1].hidden === false);
  await page.fill('[name="quantity"]', '2');
  await page.fill('[name="people[0][name]"]', 'Ada');
  await page.click('[data-qf-field="people"] [data-qf-add]');
  await check(page, `${theme}: the second page, with two items`, theme);
  await page.click('[data-qf-next]');
  await page.waitForSelector('[data-qf-review]:not([hidden])');
  await check(page, `${theme}: the review`, theme);
  await context.close();

  const plain = await browser.newContext();
  await plain.route(/\/quick-forms\.js/, (route) => route.abort());
  const noScript = await plain.newPage();
  await noScript.goto(url);
  await check(noScript, `${theme}: three pages without JavaScript`, theme);
  await plain.close();
}

// The form with upload and signature fields.
const receipt = { name: 'Receipt.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n') };
for (const theme of themes) {
  const url = `${root}/qf/form?form=fixtureClaim&theme=${theme}`;
  const context = await browser.newContext();
  const page = await context.newPage();
  await page.goto(url);
  await page.waitForSelector('[data-qf-field="signature"] canvas:visible');
  await check(page, `${theme}: uploads and a signature`, theme);
  await page.setInputFiles('input[type="file"][id$="-receipts"]', receipt);
  await page.waitForSelector('[data-qf-field="receipts"] [data-qf-file]');
  await page.setInputFiles('input[type="file"][id$="-photo"]', { name: 'photo.gif', mimeType: 'image/gif', buffer: Buffer.from('GIF89a') });
  await page.waitForSelector('[data-qf-field="photo"] [data-qf-error]:not([hidden])');
  await check(page, `${theme}: a file listed and a file refused`, theme);
  await context.close();

  const plain = await browser.newContext();
  await plain.route(/\/quick-forms\.js/, (route) => route.abort());
  const noScript = await plain.newPage();
  await noScript.goto(url);
  await noScript.setInputFiles('input[type="file"][id$="-receipts"]', receipt);
  await Promise.all([noScript.waitForNavigation(), noScript.evaluate(() => document.querySelector('[data-qf] form, form[data-qf-form]').submit())]);
  await check(noScript, `${theme}: a file kept after a post with errors, without JavaScript`, theme);
  await plain.close();
}

// The field types the other forms don't have: a heading and a paragraph with a link, phone, website, an address
// group, a date, checkboxes, a number with a suffix, a table of rooms, a hidden field and a consent.
for (const theme of themes) {
  const url = `${root}/qf/form?form=fixtureFields&theme=${theme}`;
  const context = await browser.newContext();
  const page = await context.newPage();
  await page.goto(url);
  await page.waitForSelector('[data-qf-field="rooms"] [data-qf-add]:not([hidden])');
  await check(page, `${theme}: every field type`, theme);
  if (theme === 'plain') {
    await reflows(page, `${theme}: every field type`);
  }
  await page.click('[data-qf-field="rooms"] [data-qf-add]');
  await page.click('[data-qf] [type="submit"]');
  await page.waitForSelector('[data-qf-summary]:not([hidden])');
  await check(page, `${theme}: every field type, with two rooms and the errors of an empty post`, theme);
  if (theme === 'plain') {
    await reflows(page, `${theme}: every field type with errors`);
  }
  await context.close();
}

// The survey, one question at a time: its first question as it loads, the star rating, the scale from 0 to 10 and
// the poll's results after a post, and all its questions at once as a browser without JavaScript gets them.
for (const theme of themes) {
  const url = `${root}/qf/form?form=fixtureSurvey&theme=${theme}`;
  const context = await browser.newContext();
  const page = await context.newPage();
  await page.goto(url);
  await page.waitForSelector('[data-qf-question-count]:not([hidden])');
  await check(page, `${theme}: one question at a time, the first`, theme);
  await page.fill('input[name="firstName"]', 'Asha');
  await page.click('[data-qf-next]');
  await page.waitForSelector('[data-qf-field="rating"]:not([hidden]) input');
  await page.waitForFunction(() => !document.querySelector('[data-qf-field="rating"]').closest('[data-qf-row]').hidden);
  await page.check('input[name="rating"][value="4"]', { force: true });
  await check(page, `${theme}: one question at a time, a star rating`, theme);
  if (theme === 'plain') {
    await reflows(page, `${theme}: a star rating`);
  }
  await page.click('[data-qf-next]');
  await page.waitForFunction(() => !document.querySelector('[data-qf-field="recommend"]').closest('[data-qf-row]').hidden);
  await check(page, `${theme}: one question at a time, a scale from 0 to 10`, theme);
  if (theme === 'plain') {
    await reflows(page, `${theme}: a scale from 0 to 10`);
  }
  await page.click('[data-qf-next]');
  await page.waitForFunction(() => !document.querySelector('[data-qf-field="again"]').closest('[data-qf-row]').hidden);
  await page.check('input[name="again"][value="yes"]', { force: true });
  await page.click('[data-qf-next]');
  await page.waitForFunction(() => !document.querySelector('[data-qf-field="capital"]').closest('[data-qf-row]').hidden);
  await page.check('input[name="capital"][value="kathmandu"]', { force: true });
  await page.click('[data-qf-next]');
  await page.waitForFunction(() => !document.querySelector('[data-qf-field="rivers"]').closest('[data-qf-row]').hidden);
  await page.click('[data-qf-submit]');
  await page.waitForSelector('[data-qf-results]');
  await check(page, `${theme}: a poll's results after a post`, theme);
  await context.close();

  // As a browser without JavaScript gets it: the plugin's scripts don't load. (A context with JavaScript off
  // couldn't run axe.)
  const noScript = await browser.newContext();
  await noScript.route(/\.m?js(\?|$)/, (route) => route.abort());
  const plain = await noScript.newPage();
  await plain.goto(url);
  await check(plain, `${theme}: one question at a time without JavaScript: the whole form`, theme);
  await noScript.close();
}

await browser.close();
console.log(`${checked} states checked, ${bad} serious or critical.`);
process.exit(bad > 0 ? 1 : 0);
