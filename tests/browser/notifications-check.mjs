/*
 * Checks a form's notifications in a real browser, on a copy of the contact form (tests/fixtures/forms/contact.json):
 * adding one, filling in who gets it and what it says with the insert menus and the formatting buttons, the sender
 * check, the preview in its sandboxed frame, saving, and that the server kept what the screen showed. Runs axe-core
 * (WCAG 2.2 AA) on each state, and on the email log. Sends no email. Works on Craft 5 and Craft 6.
 *
 *   QF_DEV_PASSWORD=… node tests/browser/notifications-check.mjs <siteUrl> <adminUser>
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
const handle = `contactMail${Date.now().toString(36)}`;

let failed = 0;
function report(name, ok, detail = '') {
  failed += ok ? 0 : 1;
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}${detail ? `: ${detail}` : ''}`);
}

const browser = await chromium.launch({ executablePath: process.env.CHROME });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
const page = await context.newPage();
page.on('pageerror', (error) => report('no script errors', false, String(error)));
page.on('dialog', (dialog) => dialog.accept());

async function axe(state, include = '.qfb') {
  await page.evaluate(axeSource);
  const violations = await page.evaluate((selector) => window.axe
    .run({ include: [[selector]] }, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] })
    .then((result) => result.violations.map(({ id, impact, nodes }) => ({ id, impact, targets: nodes.slice(0, 4).map((node) => node.target.join(' ')) }))), include);
  const serious = violations.filter(({ impact }) => ['serious', 'critical'].includes(impact));
  report(`axe: ${state}`, serious.length === 0, violations.map(({ id, impact, targets }) => `\n    ${impact} ${id}: ${targets.join(', ')}`).join(''));
}

const config = () => page.evaluate(() => JSON.parse(document.querySelector('[data-builder]').dataset.builder));

async function post(action, data) {
  const token = await page.evaluate(() => ({ name: window.Craft.csrfTokenName, value: window.Craft.csrfTokenValue }));
  const response = await page.request.post(page.url(), { headers: { Accept: 'application/json' }, multipart: { action, [token.name]: token.value, ...data } });
  return { status: response.status(), data: await response.json().catch(() => ({})) };
}

let formId = null;
try {
  await page.goto(`${root}/admin/login`);
  await page.locator('input[name="loginName"], input[name="username"]').first().fill(adminUser);
  await page.locator('input[type="password"]').first().fill(process.env.QF_DEV_PASSWORD ?? '');
  await Promise.all([page.waitForURL((url) => !url.pathname.includes('login'), { timeout: 20000 }), page.keyboard.press('Enter')]);

  // A copy of the contact form, with a UID of its own so the fixture itself stays as it is.
  await page.goto(`${root}/admin/quick-forms/forms`);
  const file = JSON.stringify({ ...fixture, form: { ...fixture.form, uid: randomUUID(), handle, name: 'Contact (notifications check)' } });
  const imported = await post('quick-forms/forms/import', { file: { name: 'form.json', mimeType: 'application/json', buffer: Buffer.from(file) } });
  report('the contact form imports', imported.status === 200, JSON.stringify(imported.data));
  await page.goto(`${root}/admin/quick-forms/forms`);
  const href = await page.locator('tr', { has: page.locator(`code:text-is("${handle}")`) }).locator('th a').getAttribute('href');
  formId = Number(href.match(/forms\/(\d+)/)[1]);

  await page.goto(`${root}/admin/quick-forms/forms/${formId}/notifications`);
  await page.waitForSelector('.qfb-n-list');
  report('a form without notifications says so', await page.locator('.qfb-n-list .qfb-hint').count() === 1);
  await axe('no notifications yet');

  // Add one and fill it in, by the labels a screen reader reads.
  await page.locator('.qfb-n-add').click();
  const editor = page.locator('.qfb-n-editor');
  await editor.getByLabel('From address').fill('forms@example.com');
  report('a new notification opens in the editor', await page.locator('.qfb-n-item').count() === 1 && await editor.locator('h2').textContent() === 'Email to the team');
  await editor.getByLabel('Name', { exact: true }).fill('To sales');
  await editor.getByLabel('Send to', { exact: true }).fill('sales@example.com');
  await editor.getByLabel(/^Add the answer to an email field to “Send to”/).selectOption('{field:email}');
  report('adding an answer puts its placeholder in the addresses', await editor.getByLabel('Send to', { exact: true }).inputValue() === 'sales@example.com, {field:email}');
  report('the list says who gets it in words', (await page.locator('.qfb-n-item__to').textContent()).includes('“Email”'));
  await editor.getByLabel('Reply-To', { exact: true }).fill('{field:email}');

  const subject = editor.getByLabel('Subject', { exact: true });
  await subject.fill('Sales: ');
  await subject.press('End');
  await editor.getByLabel('Insert an answer into the subject').selectOption('{field:firstName}');
  report('the insert menu puts a placeholder at the caret', await subject.inputValue() === 'Sales: {field:firstName}');

  const message = editor.getByLabel('Message', { exact: true });
  await message.fill('Hello team\n\n');
  await message.evaluate((element) => element.setSelectionRange(0, 5));
  await editor.getByRole('button', { name: 'Bold' }).click();
  report('Bold wraps the selection', (await message.inputValue()).startsWith('**Hello** team'));
  // Bold selects the word again on the next frame; the caret goes to the end after that.
  await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));
  await message.evaluate((element) => element.setSelectionRange(element.value.length, element.value.length));
  await editor.getByLabel('Insert an answer into the message').selectOption('{allAnswers}');
  report('…and “All the answers” goes in', (await message.inputValue()).endsWith('{allAnswers}'), JSON.stringify(await message.inputValue()));

  await page.waitForSelector('.qfb-n-sender', { timeout: 15000 });
  report('the sender check gives a verdict for the From address', /example\.com/.test(await page.locator('.qfb-n-sender').textContent()));
  await axe('a notification being written');

  await editor.getByRole('button', { name: /^Preview/ }).click();
  await page.waitForSelector('.qfb-n-preview__frame');
  const frame = page.locator('.qfb-n-preview__frame');
  report('the preview is in a sandboxed frame', await frame.getAttribute('sandbox') === '');
  const html = await frame.getAttribute('srcdoc');
  report('…with the message formatted and the answers in a table', html.includes('<strong>Hello</strong> team') && html.includes('<table'));
  report('…and says who it goes to', (await page.locator('.qfb-n-preview__meta').textContent()).includes('sales@example.com'));
  await axe('the preview');

  await page.locator('.qfb-toolbar button', { hasText: 'Save' }).click();
  await page.waitForSelector('.qfb-notice--success, .qfb-notice--error');
  report('it saves', await page.locator('.qfb-notice--success').count() === 1, await page.locator('.qfb-notice').first().textContent());
  await page.reload();
  await page.waitForSelector('.qfb-n-list');
  const saved = (await config()).document.notifications;
  report('the server kept the notification', saved.length === 1 && saved[0].name === 'To sales' && saved[0].to === 'sales@example.com, {field:email}'
    && saved[0].subject === 'Sales: {field:firstName}' && saved[0].fromEmail === 'forms@example.com', JSON.stringify(saved));

  // A mistake the server finds is shown at its field.
  await page.locator('.qfb-n-item').click();
  await editor.getByLabel('Subject', { exact: true }).fill('');
  await page.locator('.qfb-toolbar button', { hasText: 'Save' }).click();
  await page.waitForSelector('.qfb-notice--error');
  report('a save with a mistake says where it is', await editor.locator('.qfb-error', { hasText: 'Give the email a subject.' }).count() === 1
    && await page.locator('.qfb-n-item .qfb-tag--error').count() === 1);
  await axe('a notification with a mistake');

  await page.goto(`${root}/admin/quick-forms/emails`);
  await page.waitForSelector('.qf');
  await axe('the email log', '.qf');
  await page.goto(`${root}/admin/quick-forms/settings/layouts`);
  await page.waitForSelector('.qf');
  await axe('the email layouts', '.qf');
} catch (error) {
  report('the check ran to the end', false, error.stack);
}

if (formId !== null) {
  await page.goto(`${root}/admin/quick-forms/forms`);
  const removed = await post('quick-forms/forms/delete', { formId: String(formId) });
  report('the copy goes to the trash', removed.status === 200);
}
await browser.close();
console.log(failed === 0 ? 'Everything passed.' : `${failed} failed.`);
process.exit(failed === 0 ? 0 : 1);
