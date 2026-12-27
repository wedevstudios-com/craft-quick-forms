/*
 * Sends files and a signature with a form in a real browser. With the script: files are checked as they're
 * chosen, wrong kinds and big files are refused before they're sent, a file whose content isn't what its name
 * says is refused by the server, Remove takes a file back and moves focus, the most files is kept to, a signature
 * is drawn and cleared, and the form is sent with its files. Without the script: the files go with the post, a
 * post with errors keeps the files that passed as ticked boxes, and the next post sends them. Runs axe on each
 * state. A file chosen before the upload script has loaded is sent once it has. Works on Craft 5 and Craft 6.
 *
 *   node tests/browser/uploads-check.mjs <siteUrl>
 *
 * The site needs the test site's form page, the `fixtureClaim` form and a volume for uploads, which
 * `php tests/dev-site update` adds. Set CHROME to use another browser than Playwright's own. Exits 1 if any
 * check fails.
 */
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const axePath = require.resolve('axe-core/axe.min.js');
const root = process.argv[2].replace(/\/$/, '');
const url = `${root}/qf/form?form=fixtureClaim`;

const browser = await chromium.launch({ executablePath: process.env.CHROME });
let failed = 0;

function report(name, ok, detail = '') {
  failed += ok ? 0 : 1;
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}${detail ? `: ${detail}` : ''}`);
}

async function axe(page, state) {
  await page.addScriptTag({ path: axePath });
  const result = await page.evaluate(async () => {
    const { violations } = await window.axe.run(document.querySelector('[data-qf-root]'), { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] });
    return violations.map((violation) => `${violation.id} (${violation.nodes.length})`);
  });
  report(`axe finds nothing ${state}`, result.length === 0, result.join(', '));
}

/** A small PDF that any PDF reader opens. */
function pdf(text) {
  const stream = `BT /F1 12 Tf 20 100 Td (${text}) Tj ET`;
  const objects = [
    '<< /Type /Catalog /Pages 2 0 R >>',
    '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
    '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Contents 4 0 R >>',
    `<< /Length ${stream.length} >>\nstream\n${stream}\nendstream`,
  ];
  let body = '%PDF-1.4\n';
  const offsets = objects.map((object, index) => {
    const offset = body.length;
    body += `${index + 1} 0 obj\n${object}\nendobj\n`;
    return offset;
  });
  const xref = body.length;
  body += `xref\n0 ${objects.length + 1}\n0000000000 65535 f \n${offsets.map((offset) => `${String(offset).padStart(10, '0')} 00000 n \n`).join('')}`;
  body += `trailer\n<< /Size ${objects.length + 1} /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF\n`;
  return { name: `${text}.pdf`, mimeType: 'application/pdf', buffer: Buffer.from(body) };
}

const receipts = 'input[type="file"][id$="-receipts"]';
const fileNames = (page) => page.$$eval('[data-qf-field="receipts"] [data-qf-file]', (items) => items.map((item) => item.dataset.qfName));
const fieldError = (page) => page.$eval('[data-qf-field="receipts"] [data-qf-error]', (error) => (error.hidden ? '' : error.textContent.trim()));
const announced = (page) => page.$eval('[data-qf-status]', (live) => live.textContent.trim()).catch(() => '');

async function draw(page) {
  const canvas = page.locator('[data-qf-field="signature"] canvas');
  await canvas.scrollIntoViewIfNeeded();
  const box = await canvas.boundingBox();
  await page.mouse.move(box.x + 20, box.y + box.height * 0.6);
  await page.mouse.down();
  await page.mouse.move(box.x + box.width * 0.4, box.y + box.height * 0.3, { steps: 8 });
  await page.mouse.move(box.x + box.width * 0.7, box.y + box.height * 0.7, { steps: 8 });
  await page.mouse.up();
}

// A file chosen before the upload script has loaded, as on a slow connection, is sent once it has.
{
  const early = await browser.newContext({ locale: 'en-GB' });
  const slow = await early.newPage();
  let release;
  const held = new Promise((resolve) => { release = resolve; });
  await slow.route('**/fields/uploads.js*', async (route) => { await held; await route.continue(); });
  await slow.goto(url);
  await slow.setInputFiles(receipts, pdf('Early'));
  release();
  await slow.waitForSelector('[data-qf-field="receipts"] [data-qf-file]', { timeout: 15000 }).catch(() => null);
  report('a file chosen before the script loaded is sent', JSON.stringify(await fileNames(slow)) === '["Early.pdf"]', JSON.stringify(await fileNames(slow)));
  await early.close();
}

// With the script.
const context = await browser.newContext({ locale: 'en-GB' });
const page = await context.newPage();
const errors = [];
const posts = [];
page.on('pageerror', (error) => errors.push(error.message));
page.on('request', (request) => request.method() === 'POST' && posts.push(request.postData() ?? ''));
await page.goto(url);
await page.waitForSelector('[data-qf-field="signature"] canvas:visible');
report('the form takes files', (await page.$eval('form[data-qf-form]', (form) => form.enctype)) === 'multipart/form-data');
report('the file input says which files it takes', (await page.$eval(receipts, (input) => input.accept)) === '.pdf,.jpg,.jpeg,.png', await page.$eval(receipts, (input) => input.accept));
report('the field’s rules are read with the input', (await page.$eval(receipts, (input) => document.getElementById(input.getAttribute('aria-describedby').split(' ').find((id) => id.endsWith('-rules')))?.textContent.trim())) === 'Up to 3 files: PDF, JPG, JPEG, PNG, at most 2 MB each.');
await axe(page, 'on the empty form');

await page.setInputFiles(receipts, { name: 'notes.txt', mimeType: 'text/plain', buffer: Buffer.from('Hello') });
await page.waitForFunction(() => !document.querySelector('[data-qf-field="receipts"] [data-qf-error]').hidden);
report('a kind of file the field doesn’t take is refused before it’s sent', (await fieldError(page)).includes('“notes.txt”') && !posts.some((post) => post.includes('notes.txt')), await fieldError(page));
report('the input is marked invalid', (await page.$eval(receipts, (input) => input.getAttribute('aria-invalid'))) === 'true');

await page.setInputFiles(receipts, { name: 'big.pdf', mimeType: 'application/pdf', buffer: Buffer.alloc(3 * 1024 * 1024, 32) });
await page.waitForFunction(() => document.querySelector('[data-qf-field="receipts"] [data-qf-error]').textContent.includes('big.pdf'));
report('a file that’s too big is refused before it’s sent', (await fieldError(page)).includes('2 MB') && !posts.some((post) => post.includes('big.pdf')), await fieldError(page));

await page.setInputFiles(receipts, { name: 'fake.pdf', mimeType: 'application/pdf', buffer: Buffer.from('<html><script>alert(1)</script></html>') });
await page.waitForFunction(() => document.querySelector('[data-qf-field="receipts"] [data-qf-error]').textContent.includes('fake.pdf'));
report('the server refuses a file that isn’t what its name says', (await fieldError(page)).includes('isn’t the kind of file its name says it is'), await fieldError(page));

await page.setInputFiles(receipts, [pdf('March'), pdf('April')]);
await page.waitForFunction(() => document.querySelectorAll('[data-qf-field="receipts"] [data-qf-file]').length === 2);
report('chosen files are sent and listed', JSON.stringify(await fileNames(page)) === '["March.pdf","April.pdf"]', JSON.stringify(await fileNames(page)));
report('the error goes once files are sent', await fieldError(page) === '' && (await page.$eval(receipts, (input) => input.getAttribute('aria-invalid'))) === null);
report('each file is a token in the form, not the file', (await page.$$eval('[data-qf-field="receipts"] input[type="hidden"]', (inputs) => inputs.map((input) => input.name + /^[0-9a-f-]{36}\.[\w-]{43}$/.test(input.value)))).join() === 'receipts[]true,receipts[]true');
report('a sent file is announced', (await announced(page)).includes('is sent'), await announced(page));
await axe(page, 'with files listed');

await page.setInputFiles(receipts, [pdf('May'), pdf('June')]);
await page.waitForFunction(() => !document.querySelector('[data-qf-field="receipts"] [data-qf-error]').hidden);
report('more than the most files is refused', (await fieldError(page)).length > 0 && (await fileNames(page)).length === 2, await fieldError(page));

await page.click('[data-qf-field="receipts"] [data-qf-file]:first-child button');
await page.waitForFunction(() => document.querySelectorAll('[data-qf-field="receipts"] [data-qf-file]').length === 1);
report('Remove takes a file back', JSON.stringify(await fileNames(page)) === '["April.pdf"]', JSON.stringify(await fileNames(page)));
report('focus goes to the next file’s button', await page.evaluate(() => document.activeElement?.closest('[data-qf-file]')?.dataset.qfName) === 'April.pdf');
report('a removed file is announced', (await announced(page)).includes('is removed'), await announced(page));
report('the server is told', posts.some((post) => post.includes('discard')));

// The signature.
const padState = () => page.$eval('[data-qf-pad-state]', (state) => state.textContent.trim());
await draw(page);
await page.waitForFunction(() => document.querySelector('[data-qf-drawing]').value.startsWith('data:image/png;base64,'));
report('a drawing becomes a PNG image in the form', true);
report('the pad says it holds a signature', (await padState()) === 'Signature pad, with your signature.', await padState());
await page.click('[data-qf-clear]');
report('Clear empties the drawing', (await page.inputValue('[data-qf-drawing]')) === '' && (await padState()).startsWith('Signature pad, empty.'), await padState());
report('clearing is announced', (await announced(page)) === 'The drawing is cleared.', await announced(page));
report('the typed name is always there', await page.locator('[data-qf-field="signature"] input[type="text"]').isVisible());
await axe(page, 'with the signature pad');

await draw(page);
await page.fill('input[name="fullName"]', 'Ada Lovelace');
await page.fill('input[name="email"]', 'ada@example.com');
await page.click('[data-qf-submit]');
await page.waitForSelector('[data-qf-success]:not([hidden])', { timeout: 15000 });
report('the form is sent with its files and signature', true);
report('no errors in the page', errors.length === 0, errors.join(' | '));
await context.close();

// Without the script.
const plain = await browser.newContext({ locale: 'en-GB', javaScriptEnabled: false });
const noScript = await plain.newPage();
await noScript.goto(url);
report('without the script there’s no pad, only the typed name', await noScript.locator('[data-qf-field="signature"] canvas').isHidden() && await noScript.locator('[data-qf-field="signature"] input[type="text"]').isVisible());
await noScript.setInputFiles(receipts, [pdf('Receipt'), { name: 'fake.pdf', mimeType: 'application/pdf', buffer: Buffer.from('<html></html>') }]);
await noScript.fill('[data-qf-field="signature"] input[type="text"]', 'Ada Lovelace');
await noScript.fill('input[name="fullName"]', 'Ada Lovelace');
await noScript.fill('input[name="email"]', 'ada@example.com');
await Promise.all([noScript.waitForNavigation(), noScript.click('[data-qf-submit]')]);
const kept = await noScript.$$eval('[data-qf-field="receipts"] [data-qf-file] input[type="checkbox"]', (boxes) => boxes.map((box) => `${box.closest('[data-qf-file]').dataset.qfName}:${box.checked}`));
report('a post with errors keeps the files that passed, ticked', JSON.stringify(kept) === '["Receipt.pdf:true"]', JSON.stringify(kept));
report('and says what was wrong with the other', (await noScript.$eval('[data-qf-field="receipts"] [data-qf-error]', (error) => error.textContent)).includes('fake.pdf'));
// axe needs scripts: check a copy of the page without its own.
const copy = await browser.newPage();
await copy.goto(url);
await copy.setContent((await noScript.content()).replace(/<script\b[\s\S]*?<\/script>/gi, ''), { waitUntil: 'load' });
await axe(copy, 'on a post with errors, without the script');
await copy.close();
report('the answers are filled in again', (await noScript.inputValue('input[name="fullName"]')) === 'Ada Lovelace');
await Promise.all([noScript.waitForNavigation(), noScript.click('[data-qf-submit]')]);
report('the next post sends the kept file', await noScript.locator('[data-qf-success]').count() === 1, (await noScript.textContent('body')).slice(0, 200).replace(/\s+/g, ' '));
await plain.close();

await browser.close();
console.log(failed ? `${failed} check(s) failed` : 'All checks passed');
process.exit(failed ? 1 : 0);
