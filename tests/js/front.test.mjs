/*
 * The front-end core's helpers, which run without a page.
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { moduleNames, paragraphs } from '../../src/web/assets/front/dist/quick-forms.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

test('splits a message into paragraphs of lines, as the server does', () => {
  assert.deepEqual(paragraphs('  One\r\ntwo  \n \n\nThree\n'), [['One', 'two'], ['Three']]);
  assert.deepEqual(paragraphs(''), []);
  assert.deepEqual(paragraphs(undefined), []);
  assert.deepEqual(paragraphs('<b>Hi</b>'), [['<b>Hi</b>']]);
});

test('loads only field modules with plain names', () => {
  assert.deepEqual(moduleNames('date, signature,date'), ['date', 'signature']);
  assert.deepEqual(moduleNames('../evil,https://x.example/a.js,Upper,ok-1'), ['ok-1']);
  assert.deepEqual(moduleNames(undefined), []);
});

test('the core has no dependencies and stays small', () => {
  const source = readFileSync(path.join(root, 'src/web/assets/front/dist/quick-forms.js'), 'utf8');
  assert.doesNotMatch(source, /^\s*import\s+(?!\(|.*\.\/fields\/)/m);
  assert.ok(Buffer.byteLength(source) < 16 * 1024, 'quick-forms.js is under 16 KB');
});
