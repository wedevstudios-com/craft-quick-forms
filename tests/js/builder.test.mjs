/*
 * The builder's parts that run without a page: the document model, the accessibility check and the history; and
 * the bundle's size, and that the server translates every text the builder shows.
 */
import assert from 'node:assert/strict';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import path from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { gzipSync } from 'node:zlib';
import { check } from '../../builder/src/check.js';
import {
  addField, addPage, canPlace, copyOf, errorKeys, fieldsOf, locate, makeHandle, moveField, movePage, newField,
  onScreen, placeAfter, removeField, removePage, stepTarget, updateField,
} from '../../builder/src/model.js';
import { init, isDirty, reducer } from '../../builder/src/state.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const types = {
  text: { name: 'Text', settings: { placeholder: { default: '' }, autocomplete: { default: '' } } },
  hidden: { name: 'Hidden', settings: { default: { default: '' } } },
  heading: { name: 'Heading', settings: { level: { default: 2 } } },
  radios: { name: 'Radio buttons', settings: { options: { default: [{ label: 'Option 1', value: 'option1', selected: false }] } } },
};

const field = (handle, label = handle, type = 'text', settings = {}) => ({ uid: `u-${handle}`, type, handle, label, instructions: '', required: false, hideLabel: false, settings });
const doc = (...pages) => ({
  schema: 1,
  uid: 'form',
  handle: 'test',
  name: 'Test',
  settings: {},
  pages: pages.map((rows, p) => ({ uid: `p${p}`, label: `Page ${p + 1}`, rows: rows.map((fields, r) => ({ uid: `p${p}r${r}`, fields })) })),
  rules: [],
  notifications: [],
  integrations: [],
});
const layout = (document) => document.pages.map((page) => page.rows.map((row) => row.fields.map((item) => item.handle).join('+')).join(' / ')).join(' | ');

test('makes handles from labels, free of the taken and reserved ones', () => {
  assert.equal(makeHandle('First name', [], []), 'firstName');
  assert.equal(makeHandle('Café au lait', [], []), 'cafeAuLait');
  assert.equal(makeHandle('2nd choice', [], []), 'ndChoice');
  assert.equal(makeHandle('!!!', [], [], 'text'), 'text');
  assert.equal(makeHandle('Email', ['email', 'Email2'], []), 'email3');
  assert.equal(makeHandle('Action', [], ['action']), 'action2');
});

test('adds a field with its type’s defaults, and copies one with a new UID and handle', () => {
  const start = doc([[field('firstName')]]);
  const added = newField(start, 'radios', types, []);
  assert.equal(added.handle, 'radioButtons');
  assert.deepEqual(added.settings.options, types.radios.settings.options.default);
  assert.notEqual(added.settings.options, types.radios.settings.options.default);
  const copy = copyOf(start, start.pages[0].rows[0].fields[0], [], 'firstName (copy)');
  assert.equal(copy.handle, 'firstName2');
  assert.notEqual(copy.uid, 'u-firstName');
  assert.equal(layout(addField(start, copy, placeAfter(start, 'u-firstName'))), 'firstName / firstName2');
  assert.equal(layout(start), 'firstName', 'the document it started from is unchanged');
});

test('moves fields between rows and pages, and drops rows left empty', () => {
  const start = doc([[field('a'), field('b')], [field('c')]], [[field('d')]]);
  assert.equal(layout(moveField(start, 'u-a', { page: 0, row: 0, index: 2 })), 'b+a / c | d');
  assert.equal(layout(moveField(start, 'u-c', { page: 0, row: 0, index: 1 })), 'a+c+b | d');
  assert.equal(layout(moveField(start, 'u-c', { page: 0, row: 0, newRow: true })), 'c / a+b | d');
  assert.equal(layout(moveField(start, 'u-d', { page: 0, row: 1, index: 0 })), 'a+b / d+c | ');
  assert.equal(layout(removeField(start, 'u-c')), 'a+b | d');
});

test('steps a field by keyboard the way the arrow keys say', () => {
  const start = doc([[field('a'), field('b')], [field('c')], [field('d')]], [[field('e')]]);
  const step = (document, handle, direction) => {
    const at = stepTarget(document, `u-${handle}`, direction, 4);
    return at ? moveField(document, `u-${handle}`, at) : null;
  };
  assert.equal(layout(step(start, 'a', 'right')), 'b+a / c / d | e');
  assert.equal(step(start, 'a', 'left'), null);
  assert.equal(layout(step(start, 'b', 'down')), 'a / b / c / d | e');
  assert.equal(layout(step(start, 'b', 'up')), 'b / a / c / d | e');
  assert.equal(layout(step(start, 'c', 'up')), 'a+b+c / d | e');
  assert.equal(layout(step(start, 'c', 'down')), 'a+b / d+c | e');
  assert.equal(layout(step(start, 'd', 'down')), 'a+b / c | d / e');
  assert.equal(layout(step(start, 'e', 'up')), 'a+b / c / d / e | ');
  assert.equal(layout(step(start, 'a', 'pageDown')), 'b / c / d | e / a');
  assert.equal(step(start, 'a', 'pageUp'), null);
  // In a right-to-left language a row runs from the right: ← moves a field later in it, → earlier.
  assert.equal(layout(step(start, 'a', onScreen('left', true))), 'b+a / c / d | e');
  assert.equal(layout(step(start, 'b', onScreen('right', true))), 'b+a / c / d | e');
  assert.equal(onScreen('up', true), 'up');
  assert.equal(onScreen('left', false), 'left');
  // A full row isn't joined: the field goes to a row of its own after it.
  const full = doc([[field('a'), field('b'), field('c'), field('d')], [field('e')]]);
  assert.equal(layout(step(full, 'e', 'up')), 'e / a+b+c+d', 'up past a full row');
  assert.equal(layout(step(doc([[field('e')], [field('a'), field('b'), field('c'), field('d')]]), 'e', 'down')), 'a+b+c+d / e', 'down past a full row');
  assert.equal(canPlace(full, 'u-e', { page: 0, row: 0, index: 4 }, 4), false);
  assert.equal(canPlace(full, 'u-a', { page: 0, row: 0, index: 2 }, 4), true);
});

test('adds, moves and removes pages, keeping their fields', () => {
  const start = doc([[field('a')]], [[field('b')]]);
  assert.deepEqual(addPage(start, 'New', 0).pages.map((page) => page.label), ['Page 1', 'New', 'Page 2']);
  assert.deepEqual(movePage(start, 1, -1).pages.map((page) => page.label), ['Page 2', 'Page 1']);
  assert.equal(movePage(start, 0, -1), start);
  assert.equal(layout(removePage(start, 1)), 'a / b');
  assert.equal(layout(removePage(start, 0)), 'a / b');
  assert.equal(removePage(doc([[field('a')]]), 0).pages.length, 1, 'the last page stays');
});

test('changes a field’s settings without touching the others', () => {
  const start = doc([[field('a', 'A', 'text', { placeholder: '', autocomplete: '' })]]);
  const changed = updateField(start, 'u-a', { label: 'B', settings: { autocomplete: 'email' } });
  assert.deepEqual(changed.pages[0].rows[0].fields[0].settings, { placeholder: '', autocomplete: 'email' });
  assert.equal(changed.pages[0].rows[0].fields[0].label, 'B');
  assert.equal(start.pages[0].rows[0].fields[0].label, 'A');
  assert.equal(updateField(start, 'nobody', { label: 'C' }), start);
  const { page, row, index } = locate(changed, 'u-a');
  assert.deepEqual([page, row, index], [0, 0, 0]);
  assert.equal(fieldsOf(changed).length, 1);
});

test('turns the server’s error paths into the places the builder shows them', () => {
  const start = doc([[field('a')]]);
  assert.deepEqual(errorKeys(start, {
    'pages.0.rows.0.fields.0.label': 'Needs a label.',
    'pages.0.rows.0.fields.0.settings.min': 'Too low.',
    'pages.0.label': 'Needs a name.',
    'settings.submitLabel': 'Needs a label.',
    handle: 'Taken.',
  }), {
    'u-a.label': 'Needs a label.',
    'u-a.settings.min': 'Too low.',
    'page:p0.label': 'Needs a name.',
    'settings.submitLabel': 'Needs a label.',
    handle: 'Taken.',
  });
});

test('the check finds what makes a form harder to fill in, with fixes', () => {
  const findings = check(doc([[
    field('firstName', 'First name'),
    field('email', '', 'text'),
    field('phone', 'Phone', 'text', { placeholder: 'Your phone' }),
  ], [
    { ...field('note', 'Fields in red are required', 'heading', { level: 3 }) },
    { ...field('phone2', 'Phone', 'text', { autocomplete: 'tel' }) },
  ]]));
  const byId = Object.fromEntries(findings.map((finding) => [finding.id.split(':')[0] + ':' + (finding.uid ?? ''), finding]));
  assert.deepEqual(byId['autocomplete:u-firstName'].fix, { settings: { autocomplete: 'given-name' } });
  assert.ok(byId['label:u-email']);
  assert.ok(byId['colour:u-note']);
  assert.deepEqual(byId['heading:u-note'].fix, { settings: { level: 2 } });
  assert.ok(byId['duplicate:u-phone2']);
  const hidden = check(doc([[{ ...field('phone', 'Phone', 'text', { placeholder: 'Phone' }), hideLabel: true }]]));
  assert.deepEqual(hidden.find((finding) => finding.id.startsWith('placeholder'))?.fix, { hideLabel: false });
  const fine = doc([[field('firstName', 'First name', 'text', { autocomplete: 'given-name' }), field('message', 'Message')]]);
  assert.deepEqual(check(fine), []);
  const puzzles = doc([[field('a', 'A')]]);
  puzzles.settings.captcha = 'hcaptcha';
  assert.deepEqual(check(puzzles).map((finding) => finding.id), ['captcha:form']);
});

test('the check finds wording that relies on the layout, vague links, empty choices and answers asked twice', () => {
  const ids = (document) => check(document).map((finding) => finding.id);
  assert.deepEqual(ids(doc([[{ ...field('intro', 'Intro', 'paragraph', { text: 'Press the round button on the right. [Read more](https://example.com).' }) }]])), ['sensory:u-intro', 'link:u-intro']);
  assert.deepEqual(ids(doc([[field('topic', 'Topic', 'radios', { options: [{ label: 'Sales', value: 'sales' }, { label: ' ', value: 'other' }] })]])), ['option:u-topic']);
  const twice = doc([[
    field('email', 'Email', 'email', { autocomplete: 'email' }),
    field('emailAgain', 'Confirm email', 'email', { autocomplete: 'email' }),
    field('password', 'Password', 'text', { autocomplete: 'new-password' }),
    field('password2', 'Confirm password', 'text', { autocomplete: 'new-password' }),
  ]]);
  assert.deepEqual(ids(twice), ['repeated:u-emailAgain']);
  // Words that only look alike are fine.
  assert.deepEqual(ids(doc([[{ ...field('intro', 'Intro', 'paragraph', { text: 'The [privacy notice](https://example.com) says what we keep. Left-handed? Tell us.' }) }]])), []);
});

test('the history undoes and redoes, and typing in one setting is one step', () => {
  const start = doc([[field('a')]]);
  let state = init({ document: start, version: 1 });
  const one = updateField(start, 'u-a', { label: 'B' });
  const two = updateField(one, 'u-a', { label: 'Bo' });
  state = reducer(state, { type: 'edit', doc: one, key: 'u-a.label', now: 1000 });
  state = reducer(state, { type: 'edit', doc: two, key: 'u-a.label', now: 1500 });
  assert.equal(state.past.length, 1, 'quick typing in one setting is one step');
  assert.ok(isDirty(state));
  state = reducer(state, { type: 'undo' });
  assert.equal(state.doc, start);
  assert.equal(isDirty(state), false);
  state = reducer(state, { type: 'redo' });
  assert.equal(state.doc, two);
  const three = updateField(two, 'u-a', { label: 'Bob' });
  state = reducer(state, { type: 'edit', doc: three, key: 'u-a.label', now: 9000 });
  assert.equal(state.past.length, 2, 'a pause makes a new step');
  assert.deepEqual(state.future, []);
  // A keyboard move replaces the document as it goes and is one step when it's put down.
  const moved = addField(three, field('b'), { page: 0, row: 1, newRow: true });
  state = reducer(state, { type: 'replace', doc: moved, moving: { uid: 'u-b', before: three } });
  state = reducer(state, { type: 'commit', before: three });
  assert.equal(state.moving, null);
  assert.equal(state.past.at(-1), three);
  state = reducer(state, { type: 'saved', doc: moved, version: 2 });
  assert.equal(isDirty(state), false);
  assert.equal(state.version, 2);
});

test('the server translates every text the builder shows', () => {
  const texts = new Set();
  const walk = (dir) => {
    for (const name of readdirSync(dir)) {
      const file = path.join(dir, name);
      if (statSync(file).isDirectory()) {
        walk(file);
      } else if (/\.jsx?$/.test(name)) {
        for (const match of readFileSync(file, 'utf8').matchAll(/\b(?:t|msg)\('((?:[^'\\]|\\.)*)'/g)) {
          texts.add(match[1].replace(/\\'/g, "'"));
        }
      }
    }
  };
  walk(path.join(root, 'builder/src'));
  const php = readFileSync(path.join(root, 'src/services/Builder.php'), 'utf8');
  const listed = new Set([...php.matchAll(/\$t\('((?:[^'\\]|\\.)*)'\);/g)].map((match) => match[1].replace(/\\'/g, "'").replace(/\\\\/g, '\\')));
  assert.ok(texts.size > 100);
  assert.deepEqual([...texts].filter((text) => !listed.has(text)), [], 'texts missing from Builder::messages()');
  // Plain strings only: a variable can't be found by the translation check.
  for (const file of ['App.jsx', 'components/Canvas.jsx', 'components/Panel.jsx', 'components/Dialogs.jsx', 'components/CheckPanel.jsx', 'components/Palette.jsx']) {
    assert.doesNotMatch(readFileSync(path.join(root, 'builder/src', file), 'utf8'), /\bt\((?!'|finding\.message)/, `${file} translates something that isn’t a plain string`);
  }
});

test('writes no text people read into the builder’s markup, only through t()', () => {
  const found = [];
  const walk = (dir) => {
    for (const name of readdirSync(dir)) {
      const file = path.join(dir, name);
      if (statSync(file).isDirectory()) {
        walk(file);
      } else if (/\.jsx$/.test(name)) {
        const source = readFileSync(file, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
        // Text between tags, and attributes people read, given as plain strings.
        for (const match of source.matchAll(/>([^<>{}\n;()=&|]*\p{L}{2,}[^<>{}\n;()=&|]*)</gu)) {
          found.push(`${name}: ${match[1].trim()}`);
        }
        for (const match of source.matchAll(/\b(title|aria-label|aria-description|placeholder|alt|label)="([^"]*\p{L}{2,}[^"]*)"/gu)) {
          found.push(`${name}: ${match[1]}="${match[2]}"`);
        }
      }
    }
  };
  walk(path.join(root, 'builder/src'));
  assert.deepEqual(found, []);
});

test('the bundle stays within its size budget', () => {
  const dist = path.join(root, 'src/web/assets/builder/dist');
  const js = readFileSync(path.join(dist, 'builder.js'));
  const css = readFileSync(path.join(dist, 'builder.css'));
  // Phase 5 added conditions and the form's own evaluator (logic.js, which the builder checks formulas with);
  // phase 9 the Integrations tab. It's a control panel script only.
  assert.ok(js.length <= 135 * 1024, `builder.js is ${js.length} bytes, over 135 KB`);
  assert.ok(gzipSync(js).length <= 40 * 1024, `builder.js is ${gzipSync(js).length} bytes gzipped, over 40 KB`);
  assert.ok(css.length <= 20 * 1024, `builder.css is ${css.length} bytes, over 20 KB`);
});
