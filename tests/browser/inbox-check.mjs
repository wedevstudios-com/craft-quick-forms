/*
 * Checks the submissions inbox in a real browser, on a copy of the contact form (tests/fixtures/forms/contact.json)
 * with two submissions sent from its page: the index and its source for the form; a submission opening in the
 * slide-out from its link and by double-click, adding a note and changing the status there, Escape closing it with
 * focus back on the link; the submission's own page and the page that changes its answers; an export of the form
 * that's ready to download as CSV. Runs axe-core (WCAG 2.2 AA) on each state. Sends no email: the copy has no
 * notifications. Works on Craft 5 and Craft 6.
 *
 *   QF_DEV_PASSWORD=… node tests/browser/inbox-check.mjs <siteUrl> <adminUser>
 *
 * The copy is put in the trash at the end. Set CHROME to use another browser than Playwright's own. Exits 1 if any
 * check fails.
 */
import { randomUUID } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const here = path.dirname(fileURLToPath(import.meta.url));
const [base, adminUser] = process.argv.slice(2);
const root = base.replace(/\/$/, '');
const axeSource = readFileSync(path.join(process.env.AXE_CORE || path.dirname(require.resolve('axe-core')), 'axe.min.js'), 'utf8');
const fixture = JSON.parse(readFileSync(path.join(here, '../fixtures/forms/contact.json'), 'utf8'));
const handle = `contactInbox${Date.now().toString(36)}`;
const uid = randomUUID();

let failed = 0;
function report(name, ok, detail = '') {
  failed += ok ? 0 : 1;
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}${detail ? `: ${detail}` : ''}`);
}

const browser = await chromium.launch({ executablePath: process.env.CHROME });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, acceptDownloads: true });
const page = await context.newPage();
page.on('pageerror', (error) => report('no script errors', false, String(error)));
page.on('dialog', (dialog) => dialog.accept());

async function axe(state, include = '#main') {
  await page.evaluate(axeSource);
  const violations = await page.evaluate((selector) => window.axe
    .run({ include: [[selector]] }, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] })
    .then((result) => result.violations.map(({ id, impact, nodes }) => ({ id, impact, targets: nodes.slice(0, 4).map((node) => node.target.join(' ')) }))), include);
  const serious = violations.filter(({ impact }) => ['serious', 'critical'].includes(impact));
  report(`axe: ${state}`, serious.length === 0, violations.map(({ id, impact, targets }) => `\n    ${impact} ${id}: ${targets.join(', ')}`).join(''));
}

async function post(action, data) {
  const token = await page.evaluate(() => ({ name: window.Craft.csrfTokenName, value: window.Craft.csrfTokenValue }));
  const response = await page.request.post(page.url(), { headers: { Accept: 'application/json' }, multipart: { action, [token.name]: token.value, ...data } });
  return { status: response.status(), data: await response.json().catch(() => ({})) };
}

/** Sends the copy from its page, as a person would, past its spam checks. */
async function send(firstName, message) {
  const visitor = await browser.newContext();
  const form = await visitor.newPage();
  await form.goto(`${root}/qf/form?form=${encodeURIComponent(handle)}`);
  await form.fill('[name="firstName"]', firstName);
  await form.fill('[name="email"]', `${firstName.toLowerCase()}@example.com`);
  await form.fill('[name="message"]', message);
  await form.check('[name="privacy"]');
  await form.waitForTimeout(3500);
  await form.click('[data-qf] [type="submit"]');
  const sent = await form.waitForSelector('[data-qf-success]', { timeout: 15000 }).then(() => true, () => false);
  await visitor.close();
  return sent;
}

let formId = null;
try {
  await page.goto(`${root}/admin/login`);
  await page.locator('input[name="loginName"], input[name="username"]').first().fill(adminUser);
  await page.locator('input[type="password"]').first().fill(process.env.QF_DEV_PASSWORD ?? '');
  await Promise.all([page.waitForURL((url) => !url.pathname.includes('login'), { timeout: 20000 }), page.keyboard.press('Enter')]);

  // A copy of the contact form, with a UID of its own, without the time check so the check runs faster.
  await page.goto(`${root}/admin/quick-forms/forms`);
  const file = JSON.stringify({ ...fixture, form: { ...fixture.form, uid, handle, name: 'Contact (inbox check)' } });
  const imported = await post('quick-forms/forms/import', { file: { name: 'form.json', mimeType: 'application/json', buffer: Buffer.from(file) } });
  report('the contact form imports', imported.status === 200, JSON.stringify(imported.data));
  await page.goto(`${root}/admin/quick-forms/forms`);
  const href = await page.locator('tr', { has: page.locator(`code:text-is("${handle}")`) }).locator('th a').getAttribute('href');
  formId = Number(href.match(/forms\/(\d+)/)[1]);

  report('a person sends the form', await send('Ada', 'Could you call me back, please?'));
  report('a second person sends it', await send('Grace', 'Where is my order?'));

  // The index, on the form's own source.
  await page.goto(`${root}/admin/quick-forms/submissions?source=${encodeURIComponent(`form:${uid}`)}`);
  // Craft 5's index, or Craft 6's.
  const rowSelector = '.elements table tbody tr, .element-index__body table tbody tr';
  await page.waitForSelector(rowSelector, { timeout: 20000 });
  await page.waitForTimeout(1000);
  const rows = page.locator(rowSelector);
  report('the form’s source lists both submissions', await rows.count() === 2, String(await rows.count()));
  await axe('the index');

  // A submission opens in the slide-out from its link.
  const link = rows.first().locator('a[href*="/quick-forms/submissions/"]').first();
  const submissionUrl = await link.getAttribute('href');
  await link.focus();
  await page.keyboard.press('Enter');
  const panel = page.locator('dialog.qf-panel[open]');
  await panel.locator('.qf-sub__title').waitFor({ timeout: 15000 });
  report('the link opens the slide-out', await panel.count() === 1);
  report('the slide-out shows the answers', (await panel.textContent()).includes('Where is my order?'));
  const pathOf = (url) => new URL(url, root).pathname;
  const pageLinks = await panel.locator('a[href]').evaluateAll((links) => links.map((a) => a.href));
  report('the slide-out has its own page as a link', pageLinks.some((url) => pathOf(url) === pathOf(submissionUrl)));
  report('focus moves into the slide-out', await page.evaluate(() => document.activeElement?.closest('dialog.qf-panel') !== null));
  // Its words come from the server, in the person's language, on Craft 6's index too, which runs only scripts in the head.
  report('the slide-out has the server’s words', await page.evaluate(() => {
    const words = window.QuickForms?.inboxWords;
    return Boolean(words && Object.keys(words.formIds ?? {}).length > 0 && document.querySelector('dialog.qf-panel .qf-panel__close')?.textContent === words.close);
  }));
  await axe('the slide-out', 'dialog.qf-panel');

  // A note, then a status, each sent from the slide-out, which shows them after.
  const note = panel.locator('textarea[id$="-note"]');
  await note.fill('Called back on Tuesday.');
  await note.locator('xpath=ancestor::form').locator('[type="submit"]').click();
  await panel.locator('text=Called back on Tuesday.').waitFor({ timeout: 15000 }).catch(() => {});
  report('a note added in the slide-out shows there', await panel.locator('text=Called back on Tuesday.').count() >= 1);
  const status = panel.locator('select[name="statusUid"]');
  const options = await status.locator('option').evaluateAll((list) => list.map((option) => ({ value: option.value, text: option.textContent.trim() })));
  const other = options.find((option) => option.value !== '' && option.value !== '__none__' && option.text !== '') ?? options.at(-1);
  await status.selectOption(other.value);
  await status.locator('xpath=ancestor::form').locator('[type="submit"]').click();
  await page.waitForTimeout(1500);
  report('the status changes from the slide-out', await panel.locator('select[name="statusUid"]').inputValue().catch(() => '') === other.value);
  report('the activity lists the note and the status', (await panel.textContent()).includes(other.text));

  // Escape closes it, and focus goes back to the link that opened it.
  // Craft 5's index draws its rows again; Craft 6's page loads again, as its index can't be told of the change.
  await page.keyboard.press('Escape');
  await page.waitForTimeout(300);
  await page.waitForLoadState('load');
  report('Escape closes the slide-out', await page.locator('dialog.qf-panel[open]').count() === 0);
  const back = await page.waitForFunction((path) => document.activeElement?.href && new URL(document.activeElement.href).pathname === path, pathOf(submissionUrl), { timeout: 10000 }).then(() => true, () => false);
  report('focus goes back to the link', back);
  report('the index shows the new status', (await rows.first().textContent()).includes(other.text) || (await rows.nth(1).textContent()).includes(other.text));

  // A double-click on a row opens the same slide-out, not Craft's own editor.
  // On the row's date, away from its link, whose first click would open the slide-out by itself.
  await rows.nth(1).locator('td').last().dblclick();
  await panel.locator('.qf-sub__title').waitFor({ timeout: 15000 }).catch(() => {});
  report('a double-click opens the slide-out', await page.locator('dialog.qf-panel[open]').count() === 1, page.url());
  report('Craft’s own editor stays shut', await page.locator('.slideout-container:not(.hidden) .slideout').count() === 0);
  await page.keyboard.press('Escape');

  // The submission's own page, and the page that changes its answers.
  await page.goto(new URL(submissionUrl, root).href);
  await page.waitForSelector('.qf-sub');
  report('the submission’s page shows the note', (await page.textContent('#main')).includes('Called back on Tuesday.'));
  await axe('the submission’s page');
  await page.goto(`${page.url().replace(/[?#].*$/, '')}/edit`);
  const message = page.locator('textarea[name="answers[message]"], textarea[name$="[message]"]').first();
  report('the edit page has the message', await message.count() === 1);
  await axe('the edit page');
  await message.fill('Where is my order? It was due on Monday.');
  await page.locator('#main-form [type="submit"], button[type="submit"].submit').first().click();
  await page.waitForLoadState('networkidle');
  report('changed answers are kept', (await page.textContent('#main')).includes('It was due on Monday.'));

  // An export of the form, from its screen to the file.
  await page.goto(`${root}/admin/quick-forms/exports/new?formId=${formId}`);
  await axe('a new export');
  await page.locator('input[name="format"][value="csv"]').check();
  await page.locator('#main-form [type="submit"], button[type="submit"].submit').first().click();
  await page.waitForURL((url) => url.pathname.endsWith('/quick-forms/exports'), { timeout: 20000 });
  const ready = page.locator('table a[download]').first();
  for (let i = 0; i < 30 && await ready.count() === 0; i++) {
    await page.waitForTimeout(2000);
    await page.reload();
  }
  report('the export is ready to download', await ready.count() >= 1);
  await axe('the exports list');
  if (await ready.count() >= 1) {
    const [download] = await Promise.all([page.waitForEvent('download'), ready.click()]);
    const text = readFileSync(await download.path(), 'utf8');
    const lines = text.replace(/^\uFEFF/, '').trim().split(/\r\n/);
    report('the CSV has a header and both submissions', lines.length === 3 && lines[0].includes('First name'), `${lines.length} lines`);
    report('the CSV has the changed answer', text.includes('It was due on Monday.'));
  }
} catch (error) {
  report('the check ran to the end', false, error.stack);
} finally {
  if (formId !== null) {
    await page.goto(`${root}/admin/quick-forms/forms`);
    const deleted = await post('quick-forms/forms/delete', { formId: String(formId) });
    report('the copy goes in the trash', deleted.status === 200, JSON.stringify(deleted.data));
  }
  await browser.close();
}

process.exit(failed ? 1 : 0);
