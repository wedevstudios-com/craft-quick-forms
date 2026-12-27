/*
 * Checks the AI parts of the control panel in a browser, with AI's answers made up in the browser so no provider is
 * asked and nothing is saved: the builder's "Ask AI" panel (ask, read the changes, apply as one step that Undo takes
 * back, discard, and refuse an answer to a form that changed meanwhile), filling a translation's empty boxes and
 * undoing it, and a summary of written answers. Runs axe-core (WCAG 2.2 AA) on each.
 *
 * The dev sites have AI off, so the check turns the AI parts on in the pages it loads: the builder's `ai` flag, and
 * the translation and summary boxes, with the attributes their templates give them.
 *
 *   QF_DEV_PASSWORD=… node tests/browser/ai-check.mjs <siteUrl> <adminUser> [formId]
 *
 * Works on Craft 5 and Craft 6. Set CHROME to use another browser than Playwright's own. Exits 1 if any check fails.
 */
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const axeSource = readFileSync(path.join(process.env.AXE_CORE || path.dirname(require.resolve('axe-core')), 'axe.min.js'), 'utf8');
const [base, adminUser, formId = '2'] = process.argv.slice(2);
const root = base.replace(/\/$/, '');

let failed = 0;
function report(name, ok, detail = '') {
  failed += ok ? 0 : 1;
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}${detail ? `: ${detail}` : ''}`);
}

async function axe(page, include, state) {
  await page.evaluate(axeSource);
  const violations = await page.evaluate((selector) => window.axe
    .run({ include: [[selector]] }, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] })
    .then((result) => result.violations.map(({ id, impact, nodes }) => ({ id, impact, targets: nodes.slice(0, 4).map((node) => node.target.join(' ')) }))), include);
  const serious = violations.filter(({ impact }) => ['serious', 'critical'].includes(impact));
  report(`axe: ${state}`, serious.length === 0, violations.map(({ id, impact, targets }) => `\n    ${impact} ${id}: ${targets.join(', ')}`).join(''));
}

/** Answers the plugin's AI actions in the browser; any other request goes to the site. */
async function fakeAi(page, answers) {
  const asked = [];
  await page.route(() => true, async (route) => {
    const request = route.request();
    const body = request.method() === 'POST' ? request.postData() ?? '' : '';
    const action = Object.keys(answers).find((name) => request.url().includes(name) || body.includes(name));
    if (!action) {
      return route.fallback();
    }
    asked.push({ action, body });
    const answer = answers[action];
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(typeof answer === 'function' ? answer(body) : answer) });
  });
  return asked;
}

/**
 * Puts `snippet` before the first `marker` in a page. Craft 6 sends a bridged screen's HTML as a JSON string inside
 * the page, so there both are written as that string writes them.
 */
function inject(html, marker, snippet) {
  if (html.includes(marker)) {
    return html.replace(marker, snippet + marker);
  }
  const escape = (text) => JSON.stringify(text).slice(1, -1).replace(/</g, '\\u003C').replace(/>/g, '\\u003E').replace(/\//g, '\\/');
  if (!html.includes(escape(marker))) {
    report(`the page has ${marker}`, false);
  }
  return html.replace(escape(marker), escape(snippet) + escape(marker));
}

/** Changes the HTML of the pages whose path ends with `suffix`. */
async function rewrite(page, suffix, change) {
  await page.route((url) => url.pathname.endsWith(suffix), async (route) => {
    if (route.request().method() !== 'GET') {
      return route.fallback();
    }
    const response = await route.fetch();
    return route.fulfill({ response, body: change(await response.text()) });
  });
}

const browser = await chromium.launch({ executablePath: process.env.CHROME });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
const page = await context.newPage();
page.on('pageerror', (error) => report('no script errors', false, String(error)));
await page.goto(`${root}/admin/login`);
await page.locator('input[name="loginName"], input[name="username"]').first().fill(adminUser);
await page.locator('input[type="password"]').first().fill(process.env.QF_DEV_PASSWORD ?? '');
await Promise.all([page.waitForURL((url) => !url.pathname.includes('login'), { timeout: 20000 }), page.keyboard.press('Enter')]);

// The builder: its config says whether AI is there for this user.
await rewrite(page, `/quick-forms/forms/${formId}`, (html) => html.replace(/(data-builder=\\?"[^"]*?)&quot;ai&quot;:false/, '$1&quot;ai&quot;:true'));
let documentNow = null;
const builderAsked = await fakeAi(page, {
  'quick-forms/ai/change': (body) => {
    // The form as the builder sent it, with a phone field added at the end of its first page.
    const match = body.match(/name="document"\r\n\r\n([\s\S]*?)\r\n--/);
    const doc = JSON.parse(match[1]);
    doc.pages[0].rows.push({ uid: crypto.randomUUID(), fields: [{ uid: crypto.randomUUID(), type: 'quick-forms:phone', handle: 'aiPhone', label: 'Phone from AI', required: false, instructions: '', settings: {} }] });
    documentNow = doc;
    return { success: true, document: doc, changes: ['Adds “Phone from AI”'], note: 'A phone field at the end.' };
  },
});
await page.goto(`${root}/admin/quick-forms/forms/${formId}`);
const askButton = page.locator('button[aria-controls="qfb-ai"]');
await askButton.waitFor({ timeout: 15000 });
report('the builder has an Ask AI button when AI is there', await askButton.isVisible());
await askButton.click();
const panel = page.locator('#qfb-ai');
await page.waitForTimeout(300);
report('the panel opens with focus on its title', await page.evaluate(() => document.activeElement?.id === 'qfb-ai-title'));
report('Ask waits for a request', await panel.getByRole('button', { name: 'Ask', exact: true }).isDisabled());
await panel.locator('#qfb-ai-request').fill('Add a phone number at the end.');
await panel.getByRole('button', { name: 'Ask', exact: true }).click();
await panel.getByText('Adds “Phone from AI”').waitFor({ timeout: 10000 });
report('the request goes to the change action', builderAsked.length === 1 && builderAsked[0].body.includes('Add a phone number at the end.'));
report('nothing changes before Apply', await page.locator('.qfb-canvas, .qfb').getByText('Phone from AI', { exact: true }).count() === 0);
await axe(page, '#qfb-ai', 'the panel with an answer');
await panel.getByRole('button', { name: 'Apply' }).click();
await page.waitForTimeout(300);
report('Apply puts the change in the form', await page.locator('.qfb').getByText('Phone from AI', { exact: true }).count() > 0);
// The shortcuts work inside the builder, outside text boxes.
await askButton.focus();
await page.keyboard.press(process.platform === 'darwin' ? 'Meta+z' : 'Control+z');
await page.waitForTimeout(300);
report('one Undo takes it all back', await page.locator('.qfb').getByText('Phone from AI', { exact: true }).count() === 0);

// Discard keeps the form as it is.
await panel.locator('#qfb-ai-request').fill('Add a phone number at the end.');
await panel.getByRole('button', { name: 'Ask', exact: true }).click();
await panel.getByRole('button', { name: 'Discard' }).waitFor({ timeout: 10000 });
await panel.getByRole('button', { name: 'Discard' }).click();
report('Discard changes nothing', await page.locator('.qfb').getByText('Phone from AI', { exact: true }).count() === 0
  && await panel.getByRole('button', { name: 'Apply' }).count() === 0);

// An answer to a form that changed since: refused.
await panel.locator('#qfb-ai-request').fill('Add a phone number at the end.');
await panel.getByRole('button', { name: 'Ask', exact: true }).click();
await panel.getByRole('button', { name: 'Apply' }).waitFor({ timeout: 10000 });
await askButton.focus();
await page.keyboard.press(process.platform === 'darwin' ? 'Meta+Shift+z' : 'Control+Shift+z');
await page.waitForTimeout(200);
await panel.getByRole('button', { name: 'Apply' }).click();
await page.waitForTimeout(200);
report('an answer to a form that changed meanwhile isn’t applied', await panel.getByRole('alert').count() === 1
  && (await panel.getByRole('alert').textContent()).includes('changed'));
report('the builder never saved', documentNow !== null && !(await page.locator('.qfb').getByText('Saved', { exact: true }).count()));
await page.unrouteAll({ behavior: 'ignoreErrors' });

// Translations: fill the empty boxes, then undo.
const translationsBox = `<div class="qf-ai-translate" data-qf-ai-translate data-url="${root}/qf-fake/quick-forms/ai/translate" data-csrf-name="x" data-csrf-value="x"
  data-form="#qf-translations-form" data-form-id="${formId}" data-target="test" data-text-busy="Asking AI. This can take up to a minute."
  data-text-none="Every box has a translation already." data-text-failed="AI gave no answer. Try again in a moment."
  data-text-done="AI filled {count} boxes. Read them and change what needs it, then save." data-text-undone="The boxes AI filled are empty again.">
  <h2>Translate with AI</h2><p>AI fills the empty boxes. Nothing is saved until you save.</p>
  <p class="qf-ai__actions"><button type="button" class="btn" data-qf-ai-fill>Fill the empty boxes</button>
  <button type="button" class="btn" data-qf-ai-undo hidden>Undo</button></p><p role="status" data-qf-ai-status></p></div>`;
await rewrite(page, `/quick-forms/forms/${formId}/translations`, (html) => inject(html, '<form method="post"', translationsBox));
const translateAsked = await fakeAi(page, {
  'quick-forms/ai/translate': (body) => {
    const keys = [...body.matchAll(/name="keys\[\]"\r\n\r\n([^\r]*)/g)].map((match) => match[1]);
    return { success: true, texts: Object.fromEntries(keys.map((key) => [key, `AI ${key}`])) };
  },
});
await page.goto(`${root}/admin/quick-forms/forms/${formId}/translations`);
const empty = await page.locator('#qf-translations-form [name^="texts["]').evaluateAll((inputs) => inputs.filter((input) => input.value === '').map((input) => input.name));
await page.getByRole('button', { name: 'Fill the empty boxes' }).click();
await page.locator('[data-qf-ai-status]').getByText('AI filled').waitFor({ timeout: 10000 });
const filled = await page.locator('#qf-translations-form [name^="texts["]').evaluateAll((inputs) => inputs.filter((input) => input.value.startsWith('AI ')).map((input) => input.name));
report('only the empty boxes are asked for and filled', empty.length > 0 && translateAsked.length === 1 && filled.length === empty.length
  && filled.every((name) => empty.includes(name)), `${empty.length} empty, ${filled.length} filled`);
await axe(page, '.qf-ai-translate', 'the translation box after filling');
await page.getByRole('button', { name: 'Undo' }).click();
const after = await page.locator('#qf-translations-form [name^="texts["]').evaluateAll((inputs) => inputs.filter((input) => input.value === '').length);
report('Undo empties them again', after === empty.length);
await page.unrouteAll({ behavior: 'ignoreErrors' });

// A summary of written answers.
const summaryBox = `<section class="qf-ai-check"><h2>Written answers</h2><h3 id="qf-summary-message-title">Message</h3><p><button type="button" class="btn" data-qf-ai-summary
  aria-controls="qf-summary-message" aria-describedby="qf-summary-message-title" data-url="${root}/qf-fake/quick-forms/ai/summarize" data-csrf-name="x" data-csrf-value="x"
  data-form-id="${formId}" data-handle="message" data-text-busy="Asking AI. This can take up to a minute." data-text-failed="AI gave no answer. Try again in a moment."
  data-text-from="From the newest {count} answers. Written by AI: check it before you share it.">Summarize with AI</button></p>
  <div id="qf-summary-message" class="qf-ai-summary" role="status" hidden></div></section>`;
await rewrite(page, `/quick-forms/forms/${formId}/results`, (html) => inject(html, '<div class="qf qf-screen">', summaryBox));
await fakeAi(page, { 'quick-forms/ai/summarize': { success: true, summary: 'People ask about prices.', points: ['Prices', 'Opening hours'], count: 12 } });
await page.goto(`${root}/admin/quick-forms/forms/${formId}/results`);
await page.getByRole('button', { name: 'Summarize with AI' }).click();
await page.locator('#qf-summary-message').getByText('People ask about prices.').waitFor({ timeout: 10000 });
report('the summary shows with its points and where it comes from', await page.locator('#qf-summary-message li').count() === 2
  && (await page.locator('#qf-summary-message').textContent()).includes('From the newest 12 answers'));
await axe(page, '.qf-ai-check', 'a summary');

await browser.close();
console.log(failed ? `${failed} failed` : 'all passed');
process.exit(failed ? 1 : 0);
