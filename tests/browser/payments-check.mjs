/*
 * Checks payments in a real browser, on a copy of the contact form (tests/fixtures/forms/contact.json): the Payments
 * settings screen (a key that isn't an environment variable refused at its field, the webhook URL shown), a payment
 * field added in the builder with its amount from a fixed sum and from a field, the form's page with the amount, a
 * submission that can't be paid yet (the provider has no keys), the message where the form was, and the payment on
 * the submission's page. Runs axe-core (WCAG 2.2 AA) on each state. Calls no provider: Stripe's variables aren't set,
 * so the payment stops before any request. Works on Craft 5 and 6.
 *
 *   QF_DEV_PASSWORD=… node tests/browser/payments-check.mjs <siteUrl> <adminUser>
 *
 * The copy is put in the trash at the end, and the Payments settings (whose limit of payments per connection the
 * check raises while it runs) are saved as they were found. Set CHROME to use
 * another browser than Playwright's own, and SCREENSHOTS to a folder to keep a picture of each screen. Exits 1 if any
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
const handle = `contactPay${Date.now().toString(36)}`;
// Unset on purpose: Stripe counts as not set up, so no request is made.
const keyVariable = '$QF_CHECK_UNSET_STRIPE_KEY';
const hookVariable = '$QF_CHECK_UNSET_STRIPE_HOOK';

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

async function axe(state, include = '.qfb', target = page) {
  if (process.env.SCREENSHOTS) {
    await target.screenshot({ path: path.join(process.env.SCREENSHOTS, `${state.replace(/[^a-z0-9]+/gi, '-')}.png`), fullPage: true });
  }
  await target.evaluate(axeSource);
  const violations = await target.evaluate((selector) => window.axe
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

const save = async () => {
  await page.locator('.qfb-toolbar button', { hasText: 'Save' }).click();
  await page.waitForSelector('.qfb-notice--success, .qfb-notice--error');
};

/** The Payments screen's fields as they are, to put back at the end: Craft 5's inputs, or Craft 6's elements. */
const paymentSettings = () => page.evaluate(() => {
  const data = {};
  for (const field of document.querySelectorAll('.qf-payments [name]')) {
    if (field.type === 'checkbox' || (field.type === 'hidden' && !field.name.endsWith('[enabled]'))) {
      continue;
    }
    const value = field.tagName.includes('-') ? (field.value ?? field.getAttribute('value')) : field.value;
    data[field.name] = typeof value === 'boolean' ? (value ? '1' : '') : String(value ?? '');
  }
  return data;
});
/** A setting's text box: Craft 5's input, or the input inside Craft 6's combobox. */
const box = (id) => page.locator(`input#${id}, #${id} input`).first();

/** Saves a control panel screen with its Save button, and waits for the answer. */
const saveScreen = async () => {
  // Craft 6 changes the address in place before it posts, so the next page's load is what tells the save is done.
  const loaded = page.waitForEvent('load', { timeout: 20000 });
  await page.getByRole('button', { name: 'Save', exact: true }).first().click();
  await loaded;
};

let formId = null;
let savedSettings = null;
try {
  await page.goto(`${root}/admin/login`);
  await page.locator('input[name="loginName"], input[name="username"]').first().fill(adminUser);
  await page.locator('input[type="password"]').first().fill(process.env.QF_DEV_PASSWORD ?? '');
  await Promise.all([page.waitForURL((url) => !url.pathname.includes('login'), { timeout: 20000 }), page.keyboard.press('Enter')]);

  // Settings → Payments.
  await page.goto(`${root}/admin/quick-forms/settings`);
  await page.getByRole('link', { name: 'Payment providers' }).click();
  await page.waitForSelector('.qf-payments');
  savedSettings = await paymentSettings();
  const legends = await page.locator('.qf-payments fieldset legend').allTextContents();
  report('the screen lists the four providers', JSON.stringify(legends.map((text) => text.trim())) === JSON.stringify(['Stripe', 'PayPal', 'Mollie', 'Square']), JSON.stringify(legends));
  const hook = await page.locator('#gateway-stripe-webhook').inputValue();
  report('it shows the address Stripe’s notifications go to', hook.includes('quick-forms/payments/webhook') && hook.includes('gateway=stripe'), hook);
  await axe('the Payments settings', '.qf-payments');

  // A key typed in is refused at its field; environment variables are kept.
  await box('gateway-stripe-secretKey').fill('sk_test_typed_in');
  await box('gateway-stripe-webhookSecret').fill(hookVariable);
  await saveScreen();
  // Craft 5's field, or Craft 6's: its text has the instructions and the error.
  const fieldText = (await page.locator('[data-attribute="gateway-stripe-secretKey"]').textContent()).replace(/\s+/g, ' ');
  report('instructions show keys as written', fieldText.includes('sk_test_…'), fieldText.slice(0, 300));
  report('a key typed in is refused at its field', fieldText.includes('so the secret isn’t stored in project config'), fieldText.slice(0, 300));
  await axe('the Payments settings with a mistake', '.qf-payments');
  await page.goto(`${root}/admin/quick-forms/settings/payments`);
  await box('gateway-stripe-secretKey').fill(keyVariable);
  await box('gateway-stripe-webhookSecret').fill(hookVariable);
  // Runs of this check from one machine would soon meet the limit of payments per connection.
  await page.locator('#paymentsPerIp').fill('100');
  await saveScreen();
  await page.goto(`${root}/admin/quick-forms/settings/payments`);
  // Craft 6's combobox carries its value as an attribute before its input is drawn.
  const kept = await page.locator('#gateway-stripe-secretKey').evaluate((el) => el.getAttribute('value') ?? el.value);
  report('the variables are kept', kept === keyVariable, kept);
  report('…with the raised limit', await page.locator('#paymentsPerIp').inputValue() === '100');

  // A copy of the contact form, with a payment added in the builder.
  await page.goto(`${root}/admin/quick-forms/forms`);
  const file = JSON.stringify({ ...fixture, form: { ...fixture.form, uid: randomUUID(), handle, name: 'Contact (payments check)' } });
  const imported = await post('quick-forms/forms/import', { file: { name: 'form.json', mimeType: 'application/json', buffer: Buffer.from(file) } });
  report('the contact form imports', imported.status === 200, JSON.stringify(imported.data));
  await page.goto(`${root}/admin/quick-forms/forms`);
  const href = await page.locator('tr', { has: page.locator(`code:text-is("${handle}")`) }).locator('th a').getAttribute('href');
  formId = Number(href.match(/forms\/(\d+)/)[1]);

  await page.goto(`${root}/admin/quick-forms/forms/${formId}`);
  await page.waitForSelector('.qfb-palette');
  await page.locator('.qfb-type', { hasText: /^.Payment$/ }).click();
  const panel = page.locator('.qfb-panel');
  await panel.getByLabel('Fixed amount').waitFor();
  const providers = await panel.getByLabel('Payment provider').locator('option').allTextContents();
  report('the builder says which providers aren’t set up', providers.includes('PayPal (not set up yet)') && providers.includes('Stripe (not set up yet)'), JSON.stringify(providers));
  await save();
  report('a payment without an amount isn’t saved', await page.locator('.qfb-notice--error').count() === 1 && await panel.locator('.qfb-error').count() >= 1);
  await axe('a payment with a mistake');

  await panel.getByLabel('Amount', { exact: true }).selectOption('field');
  const choices = await panel.getByLabel('Field with the amount').locator('option').allTextContents();
  report('an amount from a field offers the fields that can hold one', JSON.stringify(choices) === JSON.stringify(['Choose a field', 'Topic (Dropdown)']), JSON.stringify(choices));
  report('…and hides the fixed amount', await panel.getByLabel('Fixed amount').count() === 0);
  // The topics aren't amounts: the server says so at the setting.
  await panel.getByLabel('Field with the amount').selectOption({ label: 'Topic (Dropdown)' });
  await save();
  const notAmounts = await panel.locator('.qfb-error').allTextContents();
  report('a choice whose values aren’t amounts is refused', notAmounts.some((text) => text.includes('amounts')), JSON.stringify(notAmounts));
  await panel.getByLabel('Amount', { exact: true }).selectOption('fixed');
  await panel.getByLabel('Fixed amount').fill('12.50');
  await panel.getByLabel('Currency').fill('EUR');
  await panel.getByLabel('Email of the payer').selectOption({ label: 'Email (Email)' }).catch(async () => {
    const options = await panel.getByLabel('Email of the payer').locator('option').allTextContents();
    await panel.getByLabel('Email of the payer').selectOption({ label: options.find((label) => label.startsWith('Email')) });
  });
  await axe('a payment being set up');
  await save();
  report('the payment saves', await page.locator('.qfb-notice--success').count() === 1, await page.locator('.qfb-notice').first().textContent());

  // A visitor sends it: Stripe has no keys, so they come back to the form, which says so.
  const visitor = await browser.newContext();
  const form = await visitor.newPage();
  form.on('pageerror', (error) => report('no script errors on the site', false, String(error)));
  await form.goto(`${root}/qf/form?form=${encodeURIComponent(handle)}`);
  const amount = await form.locator('[data-qf]').textContent();
  report('the form shows what will be paid, and where', amount.includes('€12.50') && amount.includes('Stripe’s secure page'), amount.replace(/\s+/g, ' ').slice(0, 300));
  await axe('a form with a payment', '[data-qf-root]', form);
  await form.fill('[name="firstName"]', 'Ada');
  await form.fill('[name="email"]', 'ada@example.com');
  await form.fill('[name="message"]', 'For the library');
  await form.check('[name="privacy"]');
  await form.waitForTimeout(3500);
  await form.click('[data-qf] [type="submit"]');
  await form.waitForURL((url) => url.searchParams.has('qf-payment'), { timeout: 20000 });
  const back = await form.locator('[data-qf-success]').textContent();
  report('the visitor is back on the form’s page, which says the payment couldn’t start', back.includes('the payment couldn’t be started') && back.includes('Try again'), back.replace(/\s+/g, ' '));
  await axe('the form after a payment that couldn’t start', '[data-qf-root]', form);
  await visitor.close();

  // The submission's page.
  await page.goto(`${root}/admin/quick-forms/submissions?source=${encodeURIComponent(`form:${JSON.parse(file).form.uid}`)}`);
  const rowSelector = '.elements table tbody tr, .element-index__body table tbody tr';
  await page.waitForSelector(rowSelector, { timeout: 20000 });
  const submissionUrl = await page.locator(rowSelector).first().locator('a[href*="/quick-forms/submissions/"]').first().getAttribute('href');
  await page.goto(new URL(submissionUrl, root).href);
  const section = page.locator('.qf-sub__payment');
  await section.waitFor({ timeout: 15000 });
  const text = (await section.textContent()).replace(/\s+/g, ' ');
  report('the submission shows the payment, not started, with the problem', text.includes('Not started') && text.includes('€12.50') && text.includes('Stripe') && text.includes('can’t take payments'), text);
  await axe('a submission with a payment', '.qf-sub');
} catch (error) {
  report('the check ran to the end', false, error.stack);
}

if (formId !== null) {
  await page.goto(`${root}/admin/quick-forms/forms`);
  const removed = await post('quick-forms/forms/delete', { formId: String(formId) });
  report('the copy goes to the trash', removed.status === 200);
}
if (savedSettings !== null) {
  await page.goto(`${root}/admin/quick-forms/settings/payments`);
  const restored = await post('quick-forms/settings/save-payments', savedSettings);
  await page.reload();
  const now = await paymentSettings();
  const changed = Object.entries(now).filter(([name, value]) => savedSettings[name] !== value).map(([name]) => name);
  report('the Payments settings are put back', restored.status === 200 && Object.keys(now).length > 10 && changed.length === 0,
    `${Object.keys(now).length} settings, changed: ${changed.join(', ') || 'none'}`);
}
await browser.close();
console.log(failed === 0 ? 'Everything passed.' : `${failed} failed.`);
process.exit(failed === 0 ? 0 : 1);
