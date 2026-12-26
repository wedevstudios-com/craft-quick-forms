/*
 * The front-end core's helpers, which run without a page.
 */
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { test } from 'node:test';
import { gzipSync } from 'node:zlib';
import { fileURLToPath } from 'node:url';
import { moduleNames, paragraphs, sha256, solve } from '../../src/web/assets/front/dist/quick-forms.js';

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

test('the core has no dependencies, and the scripts stay within their published weights', () => {
  const dist = path.join(root, 'src/web/assets/front/dist');
  const source = readFileSync(path.join(dist, 'quick-forms.js'), 'utf8');
  assert.doesNotMatch(source, /^\s*import\s+(?!\(|.*\.\/fields\/)/m);
  const gzipped = (file) => gzipSync(readFileSync(path.join(dist, file)), { level: 9 }).length;
  // Gzipped, as DEVELOPMENT.md publishes them: the core on every page with a form, the rest only when a form needs it.
  assert.ok(gzipped('quick-forms.js') < 7 * 1024, 'the core is under 7 KB');
  const all = ['quick-forms.js', 'logic.js', 'fields/captcha.js', 'fields/items.js', 'fields/pages.js', 'fields/prefill.js', 'fields/rules.js'];
  assert.ok(all.reduce((sum, file) => sum + gzipped(file), 0) < 30 * 1024, 'a form that uses everything loads under 30 KB');
});

test('hashes as SHA-256 does, for any length and any text', () => {
  for (const text of ['', 'abc', 'x'.repeat(55), 'x'.repeat(56), 'x'.repeat(64), 'x'.repeat(200), 'qf.nonce?expires=1767225600', 'é✓ 渡辺']) {
    assert.equal(sha256(text), createHash('sha256').update(text).digest('hex'), `${text.length} characters`);
  }
});

test('solves a proof of work as the server checks it, and gives up on what it can’t solve', async () => {
  const salt = 'qf.AAAAAAAAAAAAAAAAAAAAAA?expires=9999999999';
  const proof = { algorithm: 'SHA-256', challenge: createHash('sha256').update(`${salt}4321`).digest('hex'), maxnumber: 50000, salt, signature: 'signed' };
  const solution = JSON.parse(Buffer.from(await solve(proof), 'base64').toString());

  assert.deepEqual(solution, { algorithm: 'SHA-256', challenge: proof.challenge, number: 4321, salt, signature: 'signed' });
  assert.equal(await solve({ ...proof, maxnumber: 100 }), null);
  assert.equal(await solve({ ...proof, algorithm: 'SHA-512' }), null);
  assert.equal(await solve(undefined), null);
});

test('the captcha module loads its scripts only from the captchas’ own hosts', () => {
  const source = readFileSync(path.join(root, 'src/web/assets/front/dist/fields/captcha.js'), 'utf8');
  const hosts = [...source.matchAll(/https:\/\/([^/'`]+)\//g)].map((match) => match[1]);
  assert.deepEqual([...new Set(hosts)].sort(), ['cdn.jsdelivr.net', 'challenges.cloudflare.com', 'js.hcaptcha.com', 'www.google.com']);
  assert.doesNotMatch(source, /^\s*import\s/m);
});
