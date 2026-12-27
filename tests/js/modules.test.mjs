/*
 * The front-end modules' helpers, which run without a page.
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { modulesOf } from '../../src/web/assets/front/dist/quick-forms.js';
import { answers, display, nameParts, nest } from '../../src/web/assets/front/dist/fields/rules.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

test('reads post names as PHP does', () => {
  assert.deepEqual(nameParts('email'), ['email']);
  assert.deepEqual(nameParts('topics[]'), ['topics', '']);
  assert.deepEqual(nameParts('people[3][name]'), ['people', '3', 'name']);
  assert.deepEqual(nameParts('qf[params][utm_source]'), ['qf', 'params', 'utm_source']);
});

test('nests a form’s answers as PHP would, with items in order', () => {
  const posted = nest([
    ['name', 'Ana'],
    ['topics[]', 'a'],
    ['topics[]', 'b'],
    ['address[city]', 'Kathmandu'],
    ['people[2][name]', 'C'],
    ['people[0][name]', 'A'],
    ['people[0][tags][]', 'x'],
    ['upload', { name: 'cv.pdf' }],
    ['empty', { name: '' }],
  ]);
  assert.deepEqual(posted, {
    name: 'Ana',
    topics: ['a', 'b'],
    address: { city: 'Kathmandu' },
    people: [{ name: 'A', tags: ['x'] }, { name: 'C' }],
    upload: 'cv.pdf',
    empty: null,
  });
});

test('gives the rules each field’s answer in the shape its kind needs', () => {
  const spec = {
    fields: [
      { handle: 'name', kind: 'text' },
      { handle: 'agree', kind: 'bool' },
      { handle: 'sure', kind: 'bool' },
      { handle: 'topics', kind: 'list' },
      { handle: 'one', kind: 'list' },
      { handle: 'people', kind: 'items' },
      { handle: 'address', kind: 'group' },
      { handle: 'total', kind: 'calc' },
      { handle: 'intro', kind: 'none' },
      { handle: 'age', kind: 'number' },
    ],
  };
  const values = answers(spec, { name: 'Ana', agree: '1', topics: ['a', ''], one: 'x', people: [{ n: '1' }], age: ['5'] });
  assert.deepEqual(values, {
    name: 'Ana',
    agree: true,
    sure: false,
    topics: ['a'],
    one: ['x'],
    people: [{ n: '1' }],
    address: {},
    age: null,
  });
});

test('shows a calculation as the server does', () => {
  assert.equal(display({ format: 'number', decimals: 2 }, 1234.5, 'en'), '1,234.50');
  assert.equal(display({ format: 'currency', decimals: 2, currency: 'EUR' }, 12, 'de').replace(/\s/g, ' '), '12,00 €');
  assert.equal(display({ format: 'percent', decimals: 0 }, 0.25, 'en'), '25%');
  assert.equal(display({ format: 'text', prefix: 'Total: ', suffix: ' items' }, 3, 'en'), 'Total: 3 items');
  assert.equal(display({ format: 'number', decimals: 0, prefix: '~' }, null, 'en'), '');
  assert.equal(display({ format: 'currency', decimals: 2, currency: 'NOPE!' }, 5, 'en'), '5');
});

test('loads a module only when the form needs it', () => {
  const form = (selectors, modules = '') => ({
    dataset: { qfModules: modules },
    // The form element itself carries data-qf-paged and data-qf-edit.
    matches: (selector) => selectors.some((item) => selector.split(', ').includes(item) && /^\[data-qf-(paged|edit)/.test(item)),
    querySelector: (selector) => (selector.split(', ').some((item) => selectors.includes(item)) ? {} : null),
  });
  assert.deepEqual(modulesOf(form([])), []);
  assert.deepEqual(modulesOf(form(['[data-qf-items]', '[data-qf-logic]'])), ['items', 'rules']);
  assert.deepEqual(modulesOf(form(['[data-qf-paged]', '[data-qf-capture]'], 'signature')), ['signature', 'prefill', 'pages']);
  // A form whose answers can be changed by a link loads the module that reads the link.
  assert.deepEqual(modulesOf(form(['[data-qf-edit]'])), ['pages']);
});

test('modules import nothing but each other and the evaluator, and load nothing from elsewhere', () => {
  for (const file of ['conversation.js', 'items.js', 'pages.js', 'prefill.js', 'rules.js']) {
    const source = readFileSync(path.join(root, 'src/web/assets/front/dist/fields', file), 'utf8');
    for (const [, target] of source.matchAll(/^\s*import\s.*from\s+'([^']+)'/gm)) {
      assert.ok(['./prefill.js', './conversation.js', '../logic.js'].includes(target), `${file} imports ${target}`);
    }
    assert.doesNotMatch(source, /https?:\/\//, `${file} loads nothing from elsewhere`);
  }
});
