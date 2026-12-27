/*
 * Answers the survey fixture one question at a time, by keyboard only, in a real browser: the heading and text
 * show with the first question, Enter and Next move on once the server accepts the answer, a required question
 * stays until it's answered, Back goes to the question before, a rule adds a question, the second page carries on
 * the count, and the form is sent with its score and the poll's results. Checks focus and the question count, runs
 * axe on each question, and checks the page asks nothing of other hosts. Works on Craft 5 and Craft 6.
 *
 *   node tests/browser/conversation-check.mjs <siteUrl>
 *
 * The site needs the test site's form page and the `fixtureSurvey` form, which `php tests/dev-site update` adds.
 * Set CHROME to use another browser than Playwright's own. Exits 1 if any check fails.
 */
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const axePath = require.resolve('axe-core/axe.min.js');
const [base] = process.argv.slice(2);
const root = base.replace(/\/$/, '');
const url = `${root}/qf/form?form=fixtureSurvey`;

const browser = await chromium.launch({ executablePath: process.env.CHROME });
let failed = 0;

function report(name, ok, detail = '') {
  failed += ok ? 0 : 1;
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}${detail ? `: ${detail}` : ''}`);
}

const context = await browser.newContext({ locale: 'en-GB' });
const page = await context.newPage();
const hosts = new Set();
const errors = [];
page.on('request', (request) => hosts.add(new URL(request.url()).host));
page.on('pageerror', (error) => errors.push(error.message));
await page.goto(url);
await page.waitForFunction(() => document.querySelector('[data-qf-question-count]') && !document.querySelector('[data-qf-question-count]').hidden);

/** The handles of the fields in the rows that show. */
const shownFields = () => page.$$eval('[data-qf-row]', (rows) => rows
  .filter((row) => !row.hidden && !row.closest('[data-qf-page]')?.hidden)
  .flatMap((row) => [...row.querySelectorAll('[data-qf-field]')].filter((field) => !field.hidden).map((field) => field.dataset.qfField)));
const count = () => page.$eval('[data-qf-question-count]', (element) => element.textContent.trim());
const focusedName = () => page.evaluate(() => document.activeElement?.getAttribute('name') ?? document.activeElement?.dataset?.qfField ?? document.activeElement?.tagName);
const waitFor = (handle) => page.waitForFunction((name) => [...document.querySelectorAll('[data-qf-row]')]
  .some((row) => !row.hidden && !row.closest('[data-qf-page]')?.hidden && row.querySelector(`[data-qf-field="${name}"]:not([hidden])`)), handle);

async function axe(step) {
  await page.addScriptTag({ path: axePath });
  const result = await page.evaluate(async () => {
    const { violations } = await window.axe.run(document.querySelector('[data-qf-root]'), { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] });
    return violations.map((violation) => `${violation.id} (${violation.nodes.length})`);
  });
  report(`axe finds nothing on ${step}`, result.length === 0, result.join(', '));
}

// Question 1: the heading and text come with it.
report('shows the first question with the heading and text before it', JSON.stringify(await shownFields()) === '["welcome","introText","firstName"]', JSON.stringify(await shownFields()));
report('counts the questions the rules leave', await count() === 'Question 1 of 6', await count());
report('Back is hidden on the first question', await page.locator('[data-qf-back]').isHidden());
report('Send waits for the last question', await page.locator('[data-qf-submit]').isHidden());
await axe('the first question');

// Enter on an empty required question: the server's error, and the question stays.
await page.focus('input[name="firstName"]');
await page.keyboard.press('Enter');
await page.waitForSelector('[data-qf-summary]:not([hidden])');
report('an unanswered required question stays, with its error', JSON.stringify(await shownFields()) === '["welcome","introText","firstName"]'
  && (await page.textContent('[data-qf-field="firstName"] [data-qf-error]')).includes('Your first name'));
await axe('a question with an error');

await page.focus('input[name="firstName"]');
await page.keyboard.type('Asha');
await page.keyboard.press('Enter');
await waitFor('rating');
report('Enter goes to the next question once the answer passes', JSON.stringify(await shownFields()) === '["rating"]', JSON.stringify(await shownFields()));
report('the error went', await page.locator('[data-qf-summary]').isHidden());
report('focus moves to the new question', await focusedName() === 'rating', await focusedName());
report('the count follows', await count() === 'Question 2 of 6', await count());
report('Back shows now', await page.locator('[data-qf-back]').isVisible());
await axe('the star rating');

// Stars by keyboard: arrow keys move along the radio buttons.
await page.keyboard.press('ArrowRight');
await page.keyboard.press('ArrowRight');
await page.keyboard.press('ArrowRight');
report('arrow keys choose a star', await page.isChecked('input[name="rating"][value="4"]'));
const stars = await page.$$eval('[data-qf-field="rating"] .qf-scale-label', (labels) => labels.map((label) => getComputedStyle(label).color));
report('stars up to the chosen one fill, and the rest stay empty', stars.slice(0, 4).every((colour) => colour === stars[0]) && stars[4] !== stars[0], JSON.stringify(stars));
await page.keyboard.press('Enter');
await waitFor('recommend');
report('Enter on a star moves on', JSON.stringify(await shownFields()) === '["recommend"]', JSON.stringify(await shownFields()));

// Back, by keyboard, keeps the answer.
await page.focus('[data-qf-back]');
await page.keyboard.press('Enter');
await waitFor('rating');
report('Back goes to the question before, with its answer', await page.isChecked('input[name="rating"][value="4"]') && await count() === 'Question 2 of 6', await count());
await page.click('[data-qf-next]');
await waitFor('recommend');

// The scale from 0 to 10 is optional: Next with no answer.
report('the scale names its ends to screen readers', (await page.textContent('label[for$="-recommend-1"]')).includes('Not at all likely')
  && (await page.textContent('label[for$="-recommend-11"]')).includes('Extremely likely'));
await axe('the scale from 0 to 10');
await page.click('[data-qf-next]');
await waitFor('again');

// A rule: "Maybe" adds a question.
await page.check('input[name="again"][value="maybe"]');
await page.waitForFunction(() => document.querySelector('[data-qf-question-count]').textContent.includes('of 7'));
report('a rule that shows a question adds it to the count', await count() === 'Question 4 of 7', await count());
await page.click('[data-qf-next]');
await waitFor('why');
await page.fill('textarea[name="why"]', 'A quieter room.');
report('the last question of a page leaves Next to the page', await page.locator('[data-qf-next]').isVisible());

// The second page carries on the count.
await page.click('[data-qf-next]');
await waitFor('capital');
report('the next page starts at its first question', JSON.stringify(await shownFields()) === '["capital"]', JSON.stringify(await shownFields()));
report('…and carries on the count', await count() === 'Question 6 of 7', await count());
await page.check('input[name="capital"][value="kathmandu"]');
await page.click('[data-qf-next]');
await waitFor('rivers');
report('the last question shows Send instead of Next', await page.locator('[data-qf-submit]').isVisible() && await page.locator('[data-qf-next]').isHidden());
await axe('the last question');

// Back from a page's first question goes to the page before, at its last question.
await page.click('[data-qf-back]');
await waitFor('capital');
await page.click('[data-qf-back]');
await waitFor('why');
report('Back from a page’s first question goes to the last question before it', JSON.stringify(await shownFields()) === '["why"]', JSON.stringify(await shownFields()));
await page.click('[data-qf-next]');
await waitFor('capital');
await page.click('[data-qf-next]');
await waitFor('rivers');

await page.check('input[name="rivers[]"][value="koshi"]');
await page.check('input[name="rivers[]"][value="gandaki"]');
await page.click('[data-qf-submit]');
await page.waitForSelector('[data-qf-success]', { timeout: 20000 }).catch(() => {});
const message = await page.textContent('[data-qf-success]').catch(() => '');
report('the form is sent, with the score worked out on the server', message.includes('You scored 3 of 3.'), message.trim());
report('the poll’s results follow the message', await page.locator('[data-qf-results] table').count() === 5, String(await page.locator('[data-qf-results] table').count()));
report('the message takes focus', await page.evaluate(() => document.activeElement?.hasAttribute('data-qf-success')));
await axe('the message and the results');

const origin = new URL(url).host;
report('the page asked nothing of other hosts', [...hosts].every((host) => host === origin), [...hosts].join(', '));
report('the page had no script errors', errors.length === 0, errors.join(' | '));

await browser.close();
process.exit(failed ? 1 : 0);
