/*
 * Checks the builder's logic in a real browser, on a copy of the order form (tests/fixtures/forms/order.json):
 * a field's conditions on its Logic tab, a page's, the form rules (the send button, redirects and statuses), a
 * calculation's formula as it's typed, the fields inside a repeater, and trying answers in the preview. Changes
 * conditions with the keyboard, saves, and checks the server kept what the builder showed. Runs axe-core
 * (WCAG 2.2 AA) on each of them. Works on Craft 5 and Craft 6.
 *
 *   QF_DEV_PASSWORD=… node tests/browser/builder-logic-check.mjs <siteUrl> <adminUser>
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
const fixture = JSON.parse(readFileSync(path.join(here, '../fixtures/forms/order.json'), 'utf8'));
const handle = `orderLogic${Date.now().toString(36)}`;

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

async function axe(state) {
  await page.evaluate(axeSource);
  const violations = await page.evaluate(() => window.axe
    .run({ include: [['.qfb']] }, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] })
    .then((result) => result.violations.map(({ id, impact, nodes }) => ({ id, impact, targets: nodes.slice(0, 4).map((node) => node.target.join(' ')) }))));
  const serious = violations.filter(({ impact }) => ['serious', 'critical'].includes(impact));
  report(`axe: ${state}`, serious.length === 0, violations.map(({ id, impact, targets }) => `\n    ${impact} ${id}: ${targets.join(', ')}`).join(''));
}

const config = () => page.evaluate(() => JSON.parse(document.querySelector('[data-builder]').dataset.builder));
const select = (label) => page.locator('.qfb-card__select').filter({ hasText: new RegExp(`^${label.replace(/[?.*+()]/g, '\\$&')}( \\*)?$`) });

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

  // A copy of the order form, with a UID of its own so the fixture itself stays as it is.
  await page.goto(`${root}/admin/quick-forms/forms`);
  const file = JSON.stringify({ ...fixture, form: { ...fixture.form, uid: randomUUID(), handle, name: 'Order (logic check)' } });
  const imported = await post('quick-forms/forms/import', { file: { name: 'form.json', mimeType: 'application/json', buffer: Buffer.from(file) } });
  report('the order form imports', imported.status === 200, JSON.stringify(imported.data));
  await page.goto(`${root}/admin/quick-forms/forms`);
  const href = await page.locator('tr', { has: page.locator(`code:text-is("${handle}")`) }).locator('th a').getAttribute('href');
  formId = Number(href.match(/forms\/(\d+)/)[1]);
  await page.goto(href);
  await page.waitForSelector('.qfb-canvas');

  // A field's conditions.
  report('a field with a rule says so on its card', await page.locator('.qfb-card', { has: select('Company name') }).locator('.qfb-tag--logic').count() === 1);
  await select('Company name').click();
  await page.click('#qfb-tab-logic');
  report('its Logic tab shows the rule', await page.isChecked('input[name="qfb-visibility-field"][value="show"]'));
  const first = page.locator('.qfb-condition').first();
  report('…with its condition', await first.locator('select').nth(0).evaluate((element) => element.selectedOptions[0].textContent) === 'Who is ordering?'
    && await first.locator('select').nth(1).inputValue() === 'is' && await first.locator('select').nth(2).inputValue() === 'business');
  await axe('a field’s conditions');

  // Another condition, by keyboard: the group's button, then its selects.
  await page.locator('.qfb-group .qfb-actions button', { hasText: 'Add a condition' }).focus();
  await page.keyboard.press('Enter');
  const second = page.locator('.qfb-condition').nth(1);
  await second.locator('select').first().selectOption({ label: 'Email' });
  await second.locator('select').nth(1).selectOption('isNotEmpty');
  report('a condition that needs no answer has no answer input', await second.locator('input, select').count() === 2);
  await page.locator('[id$="-when-match"]').first().selectOption('any');
  await page.locator('.qfb-group .qfb-actions button', { hasText: 'Add a group' }).click();
  report('a group goes inside the group', await page.locator('.qfb-group--2').count() === 1);
  await axe('a group of conditions');
  await page.locator('.qfb-group--2 button', { hasText: 'Remove group' }).click();

  // A calculation, checked as it's typed. It's on the second page.
  await page.locator('.qfb-page', { hasText: 'Your order' }).click();
  await select('Total').click();
  const formula = page.locator('.qfb-panel textarea.code');
  report('a calculation shows its formula', await formula.inputValue() === '{quantity} * {price}');
  await formula.fill('{quantity} *');
  report('…and says at once what’s wrong with it', (await page.locator('.qfb-panel .qfb-error').first().textContent()) === 'The calculation stops before it’s complete.'
    && await formula.getAttribute('aria-invalid') === 'true');
  await formula.fill('');
  await page.locator('.qfb-chips button', { hasText: '{quantity}' }).click();
  await formula.press('End');
  await formula.type(' * ');
  await page.locator('.qfb-chips button', { hasText: '{price}' }).click();
  report('the field buttons put handles in the formula', (await formula.inputValue()).replace(/\s+/g, ' ').trim() === '{quantity} * {price}', await formula.inputValue());
  await page.locator('.qfb-panel summary', { hasText: 'What a calculation can use' }).click();
  await axe('a calculation’s settings');

  // The fields inside a repeater.
  await select('Who should we tell when it ships?').click();
  const inner = await page.locator('.qfb-inner__name').allTextContents();
  report('a repeater lists the fields inside it', JSON.stringify(inner) === '["Name *","Email"]', JSON.stringify(inner));
  await axe('a repeater’s fields');
  await page.locator('.qfb-inner button', { hasText: 'Change' }).first().focus();
  await page.keyboard.press('Enter');
  await page.waitForSelector('.qfb-back');
  report('a field inside opens with a way back', await page.locator('.qfb-back button').textContent() === '← Back to “Who should we tell when it ships?”');
  report('…and focus goes into it', await page.evaluate(() => document.activeElement?.matches('.qfb-panel [data-autofocus]')));
  await axe('a field inside a repeater');
  await page.locator('.qfb-back button').focus();
  await page.keyboard.press('Enter');
  await page.waitForFunction(() => document.activeElement !== document.body, null, { timeout: 2000 }).catch(() => {});
  const back = await page.evaluate(() => `${document.activeElement?.tagName} ${document.activeElement?.textContent.trim().slice(0, 40)}`);
  report('back, focus goes to its Change button', back === 'BUTTON Change Name', back);
  await page.locator('.qfb-inner__add select').selectOption('number');
  await page.locator('.qfb-inner__add button').click();
  report('a field goes inside and opens', await page.locator('.qfb-back').count() === 1);
  await page.locator('.qfb-panel [data-autofocus]').fill('Age');
  await page.locator('.qfb-back button').click();
  report('…its handle follows its label', JSON.stringify(await page.locator('.qfb-inner__name').allTextContents()) === '["Name *","Email","Age"]');

  // A page's conditions.
  await page.locator('.qfb-page', { hasText: 'Delivery' }).click();
  await page.waitForSelector('#qfb-page-label');
  report('a page shows its rule', await page.isChecked('input[name="qfb-visibility-page"][value="show"]'));
  await axe('a page’s conditions');

  // The form's rules.
  await page.locator('.qfb-toolbar button', { hasText: 'Form rules' }).click();
  await page.waitForSelector('.qfb-dialog');
  const sections = page.locator('.qfb-dialog .qfb-rules__section');
  await sections.filter({ hasText: 'Where people go after sending' }).locator('button', { hasText: 'Add a rule' }).click();
  await page.locator('.qfb-dialog input[id$="-url"]').fill('/thanks?total={field:total}');
  await sections.filter({ hasText: 'The status of a new submission' }).locator('button', { hasText: 'Add a rule' }).click();
  await page.locator('.qfb-dialog input[name="qfb-visibility-submit"][value="hide"]').check();
  await axe('the form rules');
  await page.keyboard.press('Escape');
  await page.waitForSelector('.qfb-dialog', { state: 'detached' });
  report('the toolbar counts the form rules', (await page.locator('.qfb-toolbar button', { hasText: 'Form rules' }).locator('.qfb-count').textContent()) === '3');

  // Trying answers in the preview.
  await page.locator('.qfb-toolbar button', { hasText: 'Preview' }).click();
  const frame = page.locator('.qfb-dialog iframe');
  await frame.waitFor();
  const hiddenAtFirst = await frame.getAttribute('srcdoc');
  await page.locator('.qfb-test summary').click();
  await axe('trying answers in the preview');
  await page.locator('.qfb-test select').first().selectOption('business');
  await page.locator('.qfb-test input[type="number"]').nth(0).fill('30');
  await page.locator('.qfb-test input[type="number"]').nth(1).fill('4');
  await page.locator('.qfb-test button[type="submit"]').click();
  await page.waitForFunction((before) => document.querySelector('.qfb-dialog iframe')?.getAttribute('srcdoc') !== before, hiddenAtFirst);
  const srcdoc = await frame.getAttribute('srcdoc');
  const shown = (html, handleName) => !new RegExp(`data-qf-field="${handleName}"[^>]*\\shidden`).test(html);
  report('the preview shows what the answers show', !shown(hiddenAtFirst, 'company') && shown(srcdoc, 'company'));
  report('…and works the calculation out', srcdoc.includes('€120.00'));
  await page.keyboard.press('Escape');
  await page.waitForSelector('.qfb-dialog', { state: 'detached' });

  // Saved as shown.
  await page.keyboard.press('ControlOrMeta+S');
  await page.waitForSelector('.qfb-notice--success, .qfb-notice--error');
  report('it saves', await page.locator('.qfb-notice--success').count() === 1, await page.locator('.qfb-notice').textContent());
  await page.reload();
  const saved = (await config()).document;
  const byTarget = (target) => saved.rules.filter((rule) => rule.target === target);
  const company = saved.pages[0].rows[1].fields[0];
  const companyRule = saved.rules.find((rule) => rule.target === 'field' && rule.of === company.uid);
  report('the server kept the field’s conditions', companyRule?.when.match === 'any' && companyRule.when.conditions.length === 2
    && companyRule.when.conditions[1].operator === 'isNotEmpty', JSON.stringify(companyRule?.when));
  report('…the form rules', byTarget('redirect')[0]?.url === '/thanks?total={field:total}' && byTarget('status').length === 1
    && byTarget('submit')[0]?.action === 'hide', JSON.stringify(saved.rules.map(({ target, action }) => `${target}:${action}`)));
  const people = saved.pages[1].rows[2].fields[0];
  report('…and the field inside the repeater', people.settings.fields.map((item) => item.handle).join(',') === 'name,email,age');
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
