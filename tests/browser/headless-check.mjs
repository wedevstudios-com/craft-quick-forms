/*
 * A test client for headless sites, in a real browser: a page with nothing of the plugin's but its JavaScript
 * client (src/web/assets/client/quick-forms-client.js) draws the `fixtureHeadless` form from the site's public
 * GraphQL schema alone, and sends it through GraphQL as a person fills it in. Checks that the labels, choices and
 * button come from the schema; that a submit without a start token is refused; that answers with errors come back
 * by field; that good answers go through after the form's wait and proof of work; and that the page asked nothing
 * but GraphQL. Works on Craft 5 (GraphQL at actions/graphql/api) and Craft 6 (/graphql).
 *
 *   node tests/browser/headless-check.mjs <siteUrl> [graphqlUrl]
 *
 * The site needs `fixtureHeadless` and a public schema that may describe and send it, which
 * `php tests/dev-site update` sets up. The page is served by the browser itself, at the site's own address.
 * Set CHROME to use another browser than Playwright's own. Exits 1 if any check fails.
 */
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const here = path.dirname(fileURLToPath(import.meta.url));
const client = readFileSync(path.join(here, '../../src/web/assets/client/quick-forms-client.js'), 'utf8');
const [base, given] = process.argv.slice(2);
const root = base.replace(/\/$/, '');
const handle = 'fixtureHeadless';

/** Where the site's GraphQL API answers: Craft 6's own route, or Craft 5's action. */
async function findGraphql() {
  for (const url of given ? [given] : [`${root}/graphql`, `${root}/actions/graphql/api`]) {
    const response = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: '{"query":"{ ping }"}' }).catch(() => null);
    const answer = response?.ok ? await response.json().catch(() => null) : null;
    if (answer?.data?.ping === 'pong') {
      return url;
    }
  }
  throw new Error(`No GraphQL API answers at ${root}.`);
}
const graphql = await findGraphql();

/** The test client: draws whatever form the schema describes, and sends it. */
const page = `<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>Headless test client</title></head>
<body>
<main>
  <h1 id="title">Loading…</h1>
  <form id="qf" novalidate></form>
  <p id="result" role="status"></p>
</main>
<script type="module">
import { createClient } from './quick-forms-client.js';

const client = createClient({ graphql: ${JSON.stringify(graphql)} });
window.qfClient = client;
const form = await client.form(${JSON.stringify(handle)});
window.qfForm = form;
const element = document.getElementById('qf');
const make = (tag, attributes = {}, text = '') => Object.assign(document.createElement(tag), attributes, text ? { textContent: text } : {});
document.getElementById('title').textContent = form.name;

function draw(field) {
  const id = 'field-' + field.handle;
  const wrapper = make('div', { className: 'field' });
  wrapper.dataset.handle = field.handle;
  const label = field.label + (field.required ? ' *' : '');
  if (field.type === 'radios' || field.type === 'checkboxes') {
    const set = make('fieldset');
    set.append(make('legend', {}, label));
    for (const option of field.options) {
      const input = make('input', { type: field.type === 'radios' ? 'radio' : 'checkbox', name: field.handle, value: option.value, id: id + '-' + option.value, checked: option.selected });
      set.append(input, make('label', { htmlFor: input.id }, option.label));
    }
    wrapper.append(set);
  } else if (field.type === 'consent') {
    const input = make('input', { type: 'checkbox', name: field.handle, value: '1', id });
    wrapper.append(input, make('label', { htmlFor: id }, field.settings.text || label));
  } else {
    wrapper.append(make('label', { htmlFor: id }, label));
    let input;
    if (field.type === 'textarea') {
      input = make('textarea', { rows: field.settings.rows ?? 4 });
    } else if (field.type === 'dropdown') {
      input = make('select');
      input.append(make('option', { value: '' }, field.settings.placeholder || ''));
      for (const option of field.options) {
        input.append(make('option', { value: option.value, selected: option.selected }, option.label));
      }
    } else {
      input = make('input', { type: ({ email: 'email', number: 'number', phone: 'tel', website: 'url', date: 'date' })[field.type] ?? 'text' });
      if (field.settings.autocomplete) {
        input.autocomplete = field.settings.autocomplete;
      }
    }
    Object.assign(input, { id, name: field.handle, required: field.required });
    wrapper.append(input);
  }
  wrapper.append(make('p', { id: id + '-error', className: 'error' }));
  return wrapper;
}

for (const page of form.pages) {
  for (const row of page.rows) {
    for (const field of row.fields) {
      if (field.hasValue) {
        element.append(draw(field));
      }
    }
  }
}
element.append(make('button', { type: 'submit' }, form.settings.submitLabel || 'Send'));

element.addEventListener('submit', async (event) => {
  event.preventDefault();
  const answers = {};
  for (const wrapper of element.querySelectorAll('[data-handle]')) {
    const inputs = [...wrapper.querySelectorAll('[name]')];
    const field = wrapper.dataset.handle;
    if (inputs[0].type === 'checkbox' && inputs[0].value === '1' && inputs.length === 1) {
      answers[field] = inputs[0].checked ? '1' : '';
    } else if (inputs[0].type === 'checkbox') {
      answers[field] = inputs.filter((input) => input.checked).map((input) => input.value);
    } else if (inputs[0].type === 'radio') {
      answers[field] = inputs.find((input) => input.checked)?.value ?? '';
    } else {
      answers[field] = inputs[0].value;
    }
  }
  document.getElementById('result').textContent = '';
  const result = await client.send(${JSON.stringify(handle)}, answers);
  window.qfResult = result;
  for (const error of element.querySelectorAll('.error')) {
    error.textContent = '';
  }
  for (const error of result.errors) {
    const target = document.getElementById('field-' + error.field + '-error');
    if (target) {
      target.textContent = error.message;
    }
  }
  document.getElementById('result').textContent = result.message ?? '';
});
</script>
</body>
</html>`;

const browser = await chromium.launch({ executablePath: process.env.CHROME });
let failed = 0;

function report(name, ok, detail = '') {
  failed += ok ? 0 : 1;
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}${detail ? `: ${detail}` : ''}`);
}

const context = await browser.newContext({ locale: 'en-GB' });
await context.route(`${root}/__qf-headless/`, (route) => route.fulfill({ contentType: 'text/html; charset=utf-8', body: page }));
await context.route(`${root}/__qf-headless/quick-forms-client.js`, (route) => route.fulfill({ contentType: 'text/javascript; charset=utf-8', body: client }));
const tab = await context.newPage();
const asked = [];
const errors = [];
tab.on('request', (request) => {
  if (!request.url().includes('/__qf-headless/')) {
    asked.push(`${request.method()} ${request.url()}`);
  }
});
tab.on('pageerror', (error) => errors.push(error.message));
await tab.goto(`${root}/__qf-headless/`);
await tab.waitForSelector('#qf button[type="submit"]', { timeout: 15000 }).catch(() => {});

const form = await tab.evaluate(() => window.qfForm ?? null);
report('the client describes the form from GraphQL', form?.handle === handle, JSON.stringify(form?.handle));
const handles = await tab.$$eval('[data-handle]', (wrappers) => wrappers.map((wrapper) => wrapper.dataset.handle));
report('draws every field that takes an answer, in order', JSON.stringify(handles) === '["firstName","lastName","email","topic","message","privacy"]', JSON.stringify(handles));
report('labels come from the schema', await tab.getByLabel('First name *').count() === 1 && await tab.getByLabel('Email *').count() === 1);
const choices = await tab.$$eval('#field-topic option', (options) => options.map((option) => option.textContent));
report('a dropdown’s choices and placeholder come from the schema', JSON.stringify(choices) === '["Choose a topic","Sales","Support","Something else"]', JSON.stringify(choices));
report('the button says what the form says', (await tab.textContent('#qf button')) === 'Send message', await tab.textContent('#qf button'));
report('the schema asks for a wait and a proof of work', form?.protection?.wait === 3 && form?.protection?.proofOfWork === true, JSON.stringify(form?.protection));

const refused = await tab.evaluate((name) => window.qfClient.submit(name, { firstName: 'Ada', email: 'ada@example.com', message: 'Hello.', privacy: '1' }), handle);
report('a submit without a start token is refused', refused.success === false && /Start the form first/.test(refused.message ?? ''), refused.message);

await tab.click('#qf button');
await tab.waitForFunction(() => window.qfResult, null, { timeout: 30000 }).catch(() => {});
const failedResult = await tab.evaluate(() => window.qfResult ?? null);
const fields = (failedResult?.errors ?? []).map((error) => error.field).sort();
report('empty answers come back with an error on each required field', JSON.stringify(fields) === '["email","firstName","message","privacy"]', JSON.stringify(fields));
report('each error shows by its field', (await tab.textContent('#field-email-error')).length > 0, await tab.textContent('#field-email-error'));

await tab.evaluate(() => { window.qfResult = null; });
await tab.getByLabel('First name *').fill('Ada');
await tab.getByLabel('Email *').fill('ada@example.com');
await tab.getByLabel('Topic').selectOption('support');
await tab.getByLabel('Message *').fill('Sent from the headless test client.');
await tab.check('#field-privacy');
const before = Date.now();
await tab.click('#qf button');
await tab.waitForFunction(() => window.qfResult, null, { timeout: 30000 }).catch(() => {});
const sent = await tab.evaluate(() => window.qfResult ?? null);
report('good answers go through', sent?.success === true, JSON.stringify(sent));
report('the message is the form’s, with the answers in it', (await tab.textContent('#result')).startsWith('Thanks, Ada.'), await tab.textContent('#result'));
report('the client waited as the form asks', Date.now() - before >= 3000, `${Date.now() - before} ms`);

const notGraphql = asked.filter((request) => request !== `POST ${graphql}`);
report('the page asked nothing but GraphQL', notGraphql.length === 0 && asked.length > 0, notGraphql.join(', '));
report('the page had no script errors', errors.length === 0, errors.join(' | '));

await browser.close();
process.exit(failed ? 1 : 0);
