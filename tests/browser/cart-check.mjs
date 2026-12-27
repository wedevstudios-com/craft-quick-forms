/*
 * The "Add to cart" field in a real browser, with Craft Commerce: the variants on sale with their price, how many,
 * a variant that isn't chosen refused beside the field, and the form sent with the script. Then the visitor's cart
 * has the ticket, with the other answers as its options, and the page asks nothing of other hosts. Runs axe on the
 * form and on its error. Craft 5 only, as Commerce has no Craft 6 release yet.
 *
 *   CART_DB=craft_dev node tests/browser/cart-check.mjs <siteUrl>
 *
 * The site needs Commerce with a product on sale, the test site's form page and the `fixtureTickets` form, which
 * `php tests/dev-site update craft5` adds when Commerce is installed. CART_DB is the site's PostgreSQL database,
 * which the check reads the cart from. Set CHROME to use another browser than Playwright's own. Exits 1 if any check
 * fails.
 */
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const axePath = require.resolve('axe-core/axe.min.js');
const root = process.argv[2].replace(/\/$/, '');
const url = `${root}/qf/form?form=fixtureTickets`;

const browser = await chromium.launch({ executablePath: process.env.CHROME });
let failed = 0;

function report(name, ok, detail = '') {
  failed += ok ? 0 : 1;
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}${detail ? `: ${detail}` : ''}`);
}

async function axe(page, step) {
  await page.addScriptTag({ path: axePath });
  const result = await page.evaluate(async () => {
    const { violations } = await window.axe.run(document.querySelector('[data-qf-root]'), { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] });
    return violations.map((violation) => `${violation.id} (${violation.nodes.length})`);
  });
  report(`axe finds nothing on ${step}`, result.length === 0, result.join(', '));
}

/** The line items of the cart with this number, with their options, from the site's database. */
const lineItems = (number) => execFileSync('psql', ['-d', process.env.CART_DB, '-At', '-F', '|', '-c',
  `select l."purchasableId", l.qty, l.options, l.note from commerce_lineitems l join commerce_orders o on o.id = l."orderId"
   where o.number like '${number.replace(/[^0-9a-f]/g, '')}%' order by l.id`], { encoding: 'utf8' })
  .trim().split('\n').filter(Boolean).map((line) => line.split('|'));

const context = await browser.newContext({ locale: 'en-GB' });
const page = await context.newPage();
const hosts = new Set();
const errors = [];
page.on('request', (request) => hosts.add(new URL(request.url()).host));
page.on('pageerror', (error) => errors.push(error.message));
await page.goto(url);
await page.waitForFunction(() => document.querySelector('[data-qf-form]')?.dataset.qfReady !== undefined || document.querySelector('[data-qf-form] button[type=submit]'));

const select = page.locator('select[name="ticket[variant]"]');
const options = await select.locator('option').allTextContents();
report('the field lists the variants on sale with their price', options.length > 1 && options[0] === 'Choose a ticket' && options.slice(1).every((text) => /\d/.test(text)), options.slice(0, 3).join(' / '));
const quantity = page.getByLabel('How many');
report('the quantity has its own label and limit', await quantity.getAttribute('max') === '4' && await quantity.inputValue() === '1');
await axe(page, 'the form');

// A variant that isn't one of the field's: what a tampered page would send.
await page.getByLabel('Your name').fill('Ada Lovelace');
await select.evaluate((element) => { element.add(new Option('Not on sale', '999999')); element.value = '999999'; });
await page.getByRole('button', { name: 'Add to my order' }).click();
const error = page.locator('[data-qf-field="ticket"] [data-qf-error]');
await error.waitFor({ state: 'visible' });
report('a variant that isn’t on sale is refused beside the field', (await error.textContent()).includes('Choose one of the products in “Ticket”.'));
await axe(page, 'the error');

const chosen = await select.locator('option').nth(1).getAttribute('value');
await select.selectOption(chosen);
await quantity.fill('2');
await page.getByLabel('Anything we should know?').fill('Front row, please.');
await page.getByRole('button', { name: 'Add to my order' }).click();
const success = page.locator('[data-qf-success]');
await success.waitFor({ state: 'visible' });
report('the form is sent with the script', (await success.textContent()).includes('The ticket is in your cart.'));

// Commerce's cart cookie holds the cart's number, signed by Craft: the quoted 32 characters after the signature.
const cookies = await context.cookies();
const cart = cookies.find((cookie) => cookie.name.endsWith('commerce_cart'));
const number = cart ? (decodeURIComponent(cart.value).match(/"([0-9a-f]{32})"/)?.[1] ?? '') : '';
const items = number ? lineItems(number) : [];
report('the visitor’s cart has the ticket, how many, the answers as its options and the form as its note',
  items.length === 1 && items[0][0] === chosen && items[0][1] === '2'
  && JSON.stringify(JSON.parse(items[0][2])) === JSON.stringify({ 'Your name': 'Ada Lovelace', 'Anything we should know?': 'Front row, please.' })
  && items[0][3] === 'Tickets (fixture)', items.map((item) => item.join(' ')).join('; ') || `no cart (${cookies.map((cookie) => cookie.name).join(', ')})`);

const own = new URL(root).host;
report('the page asked nothing of other hosts', [...hosts].every((host) => host === own), [...hosts].join(', '));
report('the page had no script errors', errors.length === 0, errors.join('; '));

await browser.close();
process.exit(failed > 0 ? 1 : 0);
