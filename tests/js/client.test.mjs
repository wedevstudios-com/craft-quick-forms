// The headless client: the same answers over the JSON endpoints and GraphQL, and the proof of work.
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { test } from 'node:test';
import { createClient, solve } from '../../src/web/assets/client/quick-forms-client.js';

/** A fetch that answers from a list of handlers, and remembers what it was asked. */
function fakeFetch(answer) {
  const calls = [];
  const fetch = async (url, init = {}) => {
    const call = { url, method: init.method ?? 'GET', body: init.body, headers: init.headers ?? {} };
    calls.push(call);
    const [status, body] = answer(call);
    return { status, ok: status < 300, json: async () => body };
  };
  return { fetch, calls };
}

const description = {
  uid: 'f1', handle: 'contact', name: 'Contact us', language: 'en-US',
  settings: { submitLabel: 'Send' }, rules: [{ action: 'show' }],
  protection: { wait: 0, proofOfWork: false, captcha: null },
  pages: [{ uid: 'p1', label: 'Page', rows: [{ fields: [{ handle: 'email', type: 'email', settings: { placeholder: 'you@' }, fields: null }] }] }],
};

test('solves a proof of work in ALTCHA’s format', async () => {
  const salt = 'qf.abc?expires=1';
  const proof = { algorithm: 'SHA-256', challenge: createHash('sha256').update(`${salt}1234`).digest('hex'), maxnumber: 50000, salt, signature: 'sig' };
  const answer = JSON.parse(atob(await solve(proof)));
  assert.deepEqual(answer, { algorithm: 'SHA-256', challenge: proof.challenge, number: 1234, salt, signature: 'sig' });
  assert.equal(await solve(null), null);
  assert.equal(await solve({ ...proof, algorithm: 'SHA-1' }), null);
});

test('describes, starts and sends a form over the JSON endpoints', async () => {
  const { fetch, calls } = fakeFetch(({ url, body }) => {
    if (url.includes('/schema?')) {
      return [200, description];
    }
    if (url.endsWith('/start')) {
      return [200, { form: 'f1', token: 't.n.s', wait: 0, proof: null, today: '2026-12-27' }];
    }
    const sent = JSON.parse(body);
    return sent.answers.email === 'bad'
      ? [422, { success: false, message: 'Fix these.', errors: { email: ['Enter an email address.'] } }]
      : [200, { success: true, message: 'Thanks.' }];
  });
  const client = createClient({ url: 'https://example.com/', site: 'de', fetch });

  const form = await client.form('contact');
  assert.equal(calls[0].url, 'https://example.com/_quick-forms/headless/schema?form=contact&site=de');
  assert.equal(form.pages[0].rows[0].fields[0].settings.placeholder, 'you@');

  assert.deepEqual(await client.send('contact', { email: 'ada@example.com' }), { success: true, message: 'Thanks.', redirect: null, errors: [], results: null });
  assert.deepEqual(JSON.parse(calls.at(-1).body), { form: 'contact', answers: { email: 'ada@example.com' }, token: 't.n.s', proof: null, captcha: null, site: 'de' });

  const failed = await client.submit('contact', { email: 'bad' }, { token: 't' });
  assert.deepEqual(failed.errors, [{ field: 'email', message: 'Enter an email address.' }]);
});

test('gives the same answers over GraphQL', async () => {
  const { fetch, calls } = fakeFetch(({ body }) => {
    const { query, variables } = JSON.parse(body);
    if (query.includes('quickForm(')) {
      return [200, { data: { quickForm: {
        ...description,
        settings: JSON.stringify(description.settings),
        rules: JSON.stringify(description.rules),
        pages: [{ uid: 'p1', label: 'Page', rows: [{ fields: [{ handle: 'email', type: 'email', settings: '{"placeholder":"you@"}', fields: null }] }] }],
      } } }];
    }
    if (query.includes('quickFormsStart')) {
      return [200, { data: { quickFormsStart: { form: 'f1', token: 't', wait: 0, proof: null, today: '2026-12-27' } } }];
    }
    if (!variables.token) {
      return [200, { errors: [{ message: 'Start the form first.' }], data: { quickFormsSubmit: null } }];
    }
    return [200, { data: { quickFormsSubmit: { success: false, message: 'Fix these.', redirect: null, errors: [{ field: 'email', message: 'Required.' }], results: null } } }];
  });
  const client = createClient({ graphql: 'https://example.com/api', token: 'secret', fetch });

  const form = await client.form('contact');
  assert.deepEqual(form.settings, { submitLabel: 'Send' });
  assert.deepEqual(form.rules, [{ action: 'show' }]);
  assert.equal(form.pages[0].rows[0].fields[0].settings.placeholder, 'you@');
  assert.equal(calls[0].headers.Authorization, 'Bearer secret');

  assert.deepEqual(await client.submit('contact', { email: '' }), { success: false, message: 'Start the form first.', redirect: null, errors: [], results: null });
  const sent = await client.send('contact', { email: '' });
  assert.deepEqual(sent.errors, [{ field: 'email', message: 'Required.' }]);
  assert.equal(JSON.parse(JSON.parse(calls.at(-1).body).variables.answers).email, '');
});
