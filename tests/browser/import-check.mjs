/*
 * The screen for importing from another form plugin, in a real browser: it lists each plugin's forms, a check
 * says what an import would do without keeping anything, and an import runs in the background and leaves its
 * report. Also runs axe on the screen. Works on Craft 5 and Craft 6.
 *
 *   QF_DEV_PASSWORD=… node tests/browser/import-check.mjs <siteUrl> <adminUser>
 *
 * The site needs another plugin's tables with forms, as the lab site has (see DEVELOPMENT.md), and its queue
 * must run: Craft's control panel runs it as the screen reloads. The last plugin on the screen gets one form
 * imported. Set CHROME to use another browser than Playwright's own. Exits 1 if any check fails.
 */
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const [base, adminUser] = process.argv.slice(2);
const root = base.replace(/\/$/, '');
const screen = `${root}/admin/quick-forms/settings/import`;
const axeSource = readFileSync(join(dirname(fileURLToPath(import.meta.url)), '../../node_modules/axe-core/axe.min.js'), 'utf8');

const browser = await chromium.launch({ executablePath: process.env.CHROME });
const page = await browser.newPage();
let failed = 0;

function report(name, ok, detail = '') {
  failed += ok ? 0 : 1;
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}${detail ? `: ${detail}` : ''}`);
}

async function axe(name) {
  await page.addScriptTag({ content: axeSource });
  const result = await page.evaluate(() => window.axe.run(document, { resultTypes: ['violations'] }));
  const serious = result.violations.filter((v) => ['serious', 'critical'].includes(v.impact));
  report(`axe: ${name}`, serious.length === 0, serious.map((v) => `${v.id} (${v.nodes.length})`).join(', '));
}

await page.goto(`${root}/admin/login`);
await page.locator('input[name="loginName"], input[name="username"]').first().fill(adminUser);
await page.locator('input[type="password"]').first().fill(process.env.QF_DEV_PASSWORD ?? '');
await Promise.all([page.waitForURL((url) => !url.pathname.includes('login'), { timeout: 20000 }), page.keyboard.press('Enter')]);

await page.goto(screen);
const headings = await page.locator('.qf-screen section h2').allTextContents();
report('lists the plugins there is something to import from', headings.length > 0, headings.join(', '));
await axe('the import screen');

// A check says what would happen, and keeps nothing.
const first = page.locator('.qf-screen section').first();
const firstForms = await first.locator('input[name="forms[]"]').count();
await Promise.all([page.waitForLoadState('load'), first.getByRole('button', { name: 'Check what it would do' }).click()]);
await page.waitForSelector('.qf-import-report');
const checked = page.locator('.qf-screen section').first().locator('.qf-import-report tbody th');
report('a check lists each form it would import', (await checked.count()) === firstForms, `${await checked.count()} of ${firstForms}`);
const rowText = (await page.locator('.qf-import-report').first().textContent()) ?? '';
report('a check says what it would do', /to import|imported before/.test(rowText));
await axe('the import screen with a check');

// An import of one form runs in the background and leaves its report.
await page.goto(screen);
const last = page.locator('.qf-screen section').last();
const boxes = last.locator('input[name="forms[]"]');
const count = await boxes.count();
// Craft draws its checkboxes on their labels, which take the clicks.
for (let i = 1; i < count; i++) {
  await last.locator('.qf-checklist label').nth(i).click();
}
report('unchecks the other forms', (await last.locator('input[name="forms[]"]:checked').count()) === 1);
const formHandle = ((await last.locator('.qf-checklist code').first().textContent()) ?? '').trim();
await Promise.all([page.waitForLoadState('load'), last.getByRole('button', { name: 'Import', exact: true }).click()]);
const notice = await page.getByText('running in the background').first().waitFor({ timeout: 5000 }).then(() => true, () => false);
report('says the import runs in the background', notice);
let finished = false;
for (let attempt = 0; attempt < 20 && !finished; attempt++) {
  await page.waitForTimeout(1500);
  await page.goto(screen);
  finished = (await page.locator('.qf-screen section').last().textContent())?.includes('It finished') ?? false;
}
report('the import finishes and leaves its report', finished);
if (finished) {
  const reportText = (await page.locator('.qf-screen section').last().locator('.qf-import-report').textContent()) ?? '';
  report('the report names the form', reportText.includes(formHandle), formHandle);
  report('the report links to the form or says it was imported before', /Made as|Imported before/.test(reportText));
}

await browser.close();
process.exit(failed ? 1 : 0);
