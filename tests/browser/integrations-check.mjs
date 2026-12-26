/*
 * Checks a form's integrations in a real browser, on a copy of the contact form (tests/fixtures/forms/contact.json):
 * adding HubSpot from the dialog, the mapping it starts with, a fixed value, the "where the data goes" line,
 * saving, a mistake shown at its setting, a call made by a real submission and its page, conditions, and the
 * integration status and Constant Contact screens. Runs axe-core (WCAG 2.2 AA) on each state. Calls no service:
 * the token's environment variable isn't set, so the call fails before anything is sent. Works on Craft 5 and 6.
 *
 *   QF_DEV_PASSWORD=… node tests/browser/integrations-check.mjs <siteUrl> <adminUser>
 *
 * The copy is put in the trash at the end. Set CHROME to use another browser than Playwright's own, and SCREENSHOTS
 * to a folder to keep a picture of each screen. Exits 1 if any check fails.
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
const handle = `contactInteg${Date.now().toString(36)}`;
// Unset on purpose: the call fails at the plugin, before any request.
const tokenVariable = '$QF_CHECK_UNSET_HUBSPOT_TOKEN';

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
  if (process.env.SCREENSHOTS) {
    await page.screenshot({ path: path.join(process.env.SCREENSHOTS, `${state.replace(/[^a-z0-9]+/gi, '-')}.png`), fullPage: true });
  }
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

/** Sends the copy from its page, as a person would, past its spam checks. */
async function send(firstName) {
  const visitor = await browser.newContext();
  const form = await visitor.newPage();
  await form.goto(`${root}/qf/form?form=${encodeURIComponent(handle)}`);
  await form.fill('[name="firstName"]', firstName);
  await form.fill('[name="email"]', `${firstName.toLowerCase()}@example.com`);
  await form.fill('[name="message"]', 'Hello');
  await form.check('[name="privacy"]');
  await form.waitForTimeout(3500);
  await form.click('[data-qf] [type="submit"]');
  const sent = await form.waitForSelector('[data-qf-success]', { timeout: 15000 }).then(() => true, () => false);
  await visitor.close();
  return sent;
}

const save = async () => {
  await page.locator('.qfb-toolbar button', { hasText: 'Save' }).click();
  await page.waitForSelector('.qfb-notice--success, .qfb-notice--error');
};

let formId = null;
let providerCount = 0;
try {
  await page.goto(`${root}/admin/login`);
  await page.locator('input[name="loginName"], input[name="username"]').first().fill(adminUser);
  await page.locator('input[type="password"]').first().fill(process.env.QF_DEV_PASSWORD ?? '');
  await Promise.all([page.waitForURL((url) => !url.pathname.includes('login'), { timeout: 20000 }), page.keyboard.press('Enter')]);

  await page.goto(`${root}/admin/quick-forms/forms`);
  const file = JSON.stringify({ ...fixture, form: { ...fixture.form, uid: randomUUID(), handle, name: 'Contact (integrations check)' } });
  const imported = await post('quick-forms/forms/import', { file: { name: 'form.json', mimeType: 'application/json', buffer: Buffer.from(file) } });
  report('the contact form imports', imported.status === 200, JSON.stringify(imported.data));
  await page.goto(`${root}/admin/quick-forms/forms`);
  const href = await page.locator('tr', { has: page.locator(`code:text-is("${handle}")`) }).locator('th a').getAttribute('href');
  formId = Number(href.match(/forms\/(\d+)/)[1]);

  await page.goto(`${root}/admin/quick-forms/forms/${formId}/integrations`);
  await page.waitForSelector('.qfb-n-list');
  report('the form’s tabs include Integrations', await page.locator('.qf-formnav a[aria-current="page"]', { hasText: 'Integrations' }).count() === 1);
  report('a form without integrations says so', await page.locator('.qfb-n-list .qfb-hint').count() === 1);
  await axe('no integrations yet');

  await page.locator('.qfb-n-add').click();
  await page.waitForSelector('.qfb-dialog[open]');
  providerCount = (await config()).providers.length;
  report('the Add dialog lists every service', await page.locator('.qfb-i-provider').count() === providerCount);
  await axe('the Add dialog', '.qfb-dialog');
  await page.locator('.qfb-i-provider', { hasText: 'HubSpot' }).click();
  const editor = page.locator('.qfb-n-editor');
  report('HubSpot opens in the editor', await editor.locator('h2').textContent() === 'HubSpot');

  const lines = async () => (await config(), page.evaluate(() => [...document.querySelectorAll('.qfb-i-map tbody tr')].map((row) => {
    const selects = row.querySelectorAll('select');
    return [selects[0]?.value, selects[1]?.value];
  })));
  report('the mapping starts with the answers that clearly fit', JSON.stringify(await lines()) === JSON.stringify([
    ['email', '{field:email}'], ['firstname', '{field:firstName}'], ['lastname', '{field:lastName}'],
  ]), JSON.stringify(await lines()));

  await editor.getByLabel(/^Access token/).fill(tokenVariable);
  await editor.getByRole('button', { name: '+ Add a line' }).click();
  await editor.getByLabel('Field to fill, line 4').selectOption('lifecyclestage');
  await editor.getByLabel('What fills “Lifecycle stage”').selectOption('text');
  await editor.getByLabel('Text for “Lifecycle stage”').fill('lead');
  await page.waitForFunction(() => document.querySelector('.qfb-i-where')?.textContent.includes('api.hubapi.com'), null, { timeout: 15000 });
  const where = await page.locator('.qfb-i-where').textContent();
  report('“Where the data goes” names the answers and the host', where.includes('Email') && where.includes('First name') && where.includes('api.hubapi.com'), where);
  await axe('an integration being set up');

  await save();
  report('it saves', await page.locator('.qfb-notice--success').count() === 1, await page.locator('.qfb-notice').first().textContent());
  await page.reload();
  await page.waitForSelector('.qfb-n-list');
  const saved = (await config()).document.integrations;
  report('the server kept the integration', saved.length === 1 && saved[0].type === 'hubspot' && saved[0].settings.token === tokenVariable
    && saved[0].mapping.some((line) => line.to === 'lifecyclestage' && line.from === 'lead'), JSON.stringify(saved));
  report('a new integration says it hasn’t been called', (await page.locator('.qfb-n-item .qfb-pill').textContent()) === 'Not called yet');

  // A mistake the server finds is shown at its setting.
  await editor.getByLabel(/^Access token/).fill('not-a-variable');
  await save();
  report('a save with a mistake says where it is', await editor.locator('.qfb-error').count() >= 1 && await page.locator('.qfb-n-item .qfb-tag--error').count() === 1,
    await page.locator('.qfb-notice').first().textContent());
  await axe('an integration with a mistake');
  await editor.getByLabel(/^Access token/).fill(tokenVariable);

  // Only when the topic is chosen: the line says so.
  await editor.getByLabel('Only when…').check();
  await page.waitForFunction(() => /when/i.test(document.querySelector('.qfb-i-where')?.textContent.split('api.hubapi.com')[1] ?? ''), null, { timeout: 15000 })
    .then(() => report('…and with a condition, the line says when', true), () => report('…and with a condition, the line says when', false, page.locator('.qfb-i-where').textContent()));
  await editor.getByLabel('Every time the form is sent').check();
  await save();

  // A real submission makes a call, which fails at the plugin: the variable isn't set.
  report('a visitor sends the form', await send('Ada'));
  await page.goto(`${root}/admin/quick-forms/forms/${formId}/integrations`);
  await page.waitForSelector('.qfb-n-list');
  const calls = (await config()).recentCalls;
  report('the call shows under Recent calls', calls.length === 1 && await page.locator('.qfb-n-log tbody tr').count() === 1, JSON.stringify(calls));
  await axe('an integration with a call');

  if (calls.length === 1) {
    await page.goto(calls[0].url);
    await page.waitForSelector('.qf');
    report('the call’s page shows what it carried', (await page.locator('.qf-call__payload').textContent()).includes('ada@example.com'));
    await axe('a call', '.qf');
  }

  await page.goto(`${root}/admin/quick-forms/integrations`);
  await page.waitForSelector('.qf-integrations');
  report('the status screen lists the form’s integration', await page.locator('.qf-integrations tr', { hasText: 'Contact (integrations check)' }).count() >= 1);
  report('…and every service with its API version', await page.locator('#qf-int-services + p + .qf-scroll tbody tr').count() === providerCount);
  await axe('the integration status screen', '.qf');

  await page.goto(`${root}/admin/quick-forms/integrations/constant-contact`);
  await page.waitForSelector('.qf-connect');
  report('the Constant Contact screen gives the redirect address', (await page.locator('.qf-connect code').textContent()).endsWith('/quick-forms/integrations/constant-contact'));
  await axe('connecting Constant Contact', '.qf');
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
