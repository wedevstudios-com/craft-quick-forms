/*
 * Checks the privacy centre in a real browser, on a copy of the contact form (tests/fixtures/forms/contact.json)
 * sent once from its page with an address of the check's own: the screen and its retention table; a search by
 * that address, which never puts it in the address bar; the ZIP export; the erase dialog, which refuses an address
 * typed differently and then erases; a second search that finds nothing; and the starter forms' links. Runs axe-core
 * (WCAG 2.2 AA) on each state. Sends no email: the copy has no notifications. Works on Craft 5 and Craft 6.
 *
 *   QF_DEV_PASSWORD=… node tests/browser/privacy-check.mjs <siteUrl> <adminUser>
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
const stamp = Date.now().toString(36);
const handle = `contactPrivacy${stamp}`;
const uid = randomUUID();
const address = `privacy-check-${stamp}@example.com`;

let failed = 0;
function report(name, ok, detail = '') {
  failed += ok ? 0 : 1;
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}${detail ? `: ${detail}` : ''}`);
}

const browser = await chromium.launch({ executablePath: process.env.CHROME });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, acceptDownloads: true });
const page = await context.newPage();
page.on('pageerror', (error) => report('no script errors', false, String(error)));
const addresses = [];
page.on('framenavigated', (frame) => frame === page.mainFrame() && addresses.push(frame.url()));

async function axe(state, include = '.qf-privacy') {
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

/** A text box by its ID: Craft 6 puts the input inside an element with the ID. */
const box = (id) => page.locator(`input#${id}, #${id} input`).first();

/** Submits a form of the screen and waits for the page it leads to. */
async function submit(button) {
  await Promise.all([page.waitForEvent('load', { timeout: 20000 }), button.click()]);
  await page.locator('.qf-privacy').waitFor({ timeout: 15000 });
}

async function search(email) {
  await box('privacy-email').fill(email);
  await submit(page.locator('.qf-privacy__search [type="submit"]'));
}

let formId = null;
try {
  await page.goto(`${root}/admin/login`);
  await page.locator('input[name="loginName"], input[name="username"]').first().fill(adminUser);
  await page.locator('input[type="password"]').first().fill(process.env.QF_DEV_PASSWORD ?? '');
  await Promise.all([page.waitForURL((url) => !url.pathname.includes('login'), { timeout: 20000 }), page.keyboard.press('Enter')]);

  await page.goto(`${root}/admin/quick-forms/forms`);
  const file = JSON.stringify({ ...fixture, form: { ...fixture.form, uid, handle, name: `Contact (privacy check ${stamp})` } });
  const imported = await post('quick-forms/forms/import', { file: { name: 'form.json', mimeType: 'application/json', buffer: Buffer.from(file) } });
  report('the contact form imports', imported.status === 200, JSON.stringify(imported.data));
  await page.goto(`${root}/admin/quick-forms/forms`);
  const href = await page.locator('tr', { has: page.locator(`code:text-is("${handle}")`) }).locator('th a').getAttribute('href');
  formId = Number(href.match(/forms\/(\d+)/)[1]);

  // Sent once, as a person would.
  const visitor = await browser.newContext();
  const form = await visitor.newPage();
  await form.goto(`${root}/qf/form?form=${encodeURIComponent(handle)}`);
  await form.fill('[name="firstName"]', 'Ada');
  await form.fill('[name="email"]', address);
  await form.fill('[name="message"]', 'Please send me what you keep about me.');
  await form.check('[name="privacy"]');
  await form.waitForTimeout(3500);
  await form.click('[data-qf] [type="submit"]');
  report('a person sends the form', await form.waitForSelector('[data-qf-success]', { timeout: 15000 }).then(() => true, () => false));
  await visitor.close();

  // The screen, from the section's navigation.
  await page.goto(`${root}/admin/quick-forms`);
  // Craft 6's navigation shows its labels outside the links' text, and changes screens without loading a page.
  const nav = page.locator('a[href*="/quick-forms/privacy"]').first();
  report('the section has a Privacy item', await nav.count() === 1);
  await Promise.all([page.waitForURL(/quick-forms\/privacy/), nav.click()]);
  await page.locator('.qf-privacy').waitFor({ timeout: 15000 });
  const row = page.locator('.qf-privacy__table tr', { hasText: `privacy check ${stamp}` });
  report('the retention table lists the form', await row.count() === 1);
  report('the table gives the form’s period and oldest answer', /\d/.test(await row.locator('td').nth(0).textContent()) && (await row.locator('td').nth(1).textContent()).trim() !== '—');
  report('IP addresses are said not to be kept', (await page.locator('#qf-privacy-ip').locator('xpath=..').textContent()).includes('Not kept'));
  await axe('the privacy screen');

  // A search finds the submission, the email and the consent, without the address in the URL.
  await search(address);
  const found = page.locator('.qf-privacy__found');
  const text = (await found.textContent()).replace(/\s+/g, ' ');
  report('the search finds one submission in one form', text.includes('one submission in one form'), text.slice(0, 200));
  report('the search finds the consent record', text.includes('one consent record'));
  report('the address never goes in the address bar', addresses.every((url) => !decodeURIComponent(url).includes(address)), addresses.join(' '));
  report('the result is announced', await found.getAttribute('role') === 'status');
  await axe('what a search found');

  // The export downloads a ZIP with person.json.
  const [download] = await Promise.all([page.waitForEvent('download', { timeout: 20000 }), page.locator('button', { hasText: 'Export everything (ZIP)' }).click()]);
  const zip = readFileSync(await download.path());
  report('the export is a ZIP named for the date', zip.subarray(0, 2).toString() === 'PK' && /^personal-data-\d{4}-\d{2}-\d{2}\.zip$/.test(download.suggestedFilename()), download.suggestedFilename());
  report('the ZIP holds person.json', zip.includes(Buffer.from('person.json')));

  // The erase dialog: opened from the keyboard, it refuses an address typed differently.
  const summary = page.locator('.qf-privacy__erase summary');
  await summary.focus();
  await page.keyboard.press('Enter');
  report('Erase… opens from the keyboard', await page.locator('.qf-privacy__erase[open]').count() === 1);
  report('the dialog says what goes', (await page.locator('.qf-privacy__erase').textContent()).includes('can’t be undone'));
  await axe('the erase dialog');
  await box('privacy-confirm').fill(`someone-else-${stamp}@example.com`);
  await submit(page.locator('.qf-privacy__erase [type="submit"]'));
  report('a different address is refused', (await page.locator('.qf-privacy__erase[open]').textContent()).includes('isn’t the same address'));
  await axe('the refused erase');

  await box('privacy-confirm').fill(address.toUpperCase());
  await submit(page.locator('.qf-privacy__erase [type="submit"]'));
  report('the erase goes back to the screen', new URL(page.url()).pathname.endsWith('/quick-forms/privacy'), page.url());
  // Craft shows the notice once the page has loaded.
  const said = await page.waitForFunction(() => document.body.innerText.includes('Erased: one submission'), null, { timeout: 10000 }).then(() => true, () => false);
  report('the erase says what went', said);

  await search(address);
  report('a second search finds nothing', (await page.locator('.qf-privacy__found').textContent()).includes('Nothing is kept about this address.'));

  // The starters open the new-form screen with the starter chosen, and a retention period to pick.
  const starter = page.locator('a', { hasText: 'Data request (GDPR)' });
  await Promise.all([page.waitForURL(/forms\/new/), starter.click()]);
  await page.locator('#starter-dataRequest').waitFor({ timeout: 15000 });
  report('the starter link chooses the data request', await page.locator('#starter-dataRequest').isChecked());
  report('a new form asks how long to keep answers', await page.locator('select#retention, #retention select').count() === 1);
  await axe('the new form screen', '.qf');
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
