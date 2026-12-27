/**
 * Quick Forms' client for sites that draw forms themselves: a form's description, a start token, the proof of
 * work, a submit and an upload, over the plugin's JSON endpoints or Craft's GraphQL API. No dependencies; it runs
 * in browsers and in Node 20 or later. Copy it into a project, or import it from where the plugin is installed:
 * `vendor/wedevstudios/craft-quick-forms/src/web/assets/client/quick-forms-client.js`.
 *
 *     import { createClient } from './quick-forms-client.js';
 *
 *     const client = createClient({ url: 'https://example.com' });
 *     const form = await client.form('contact');          // pages, rows, fields, rules
 *     const result = await client.send('contact', { firstName: 'Ada', email: 'ada@example.com' });
 *     // { success, message, redirect, errors: [{ field, message }], results }
 *
 * With `graphql` (the API's URL, and `token` for a schema other than the public one) it asks GraphQL instead. The
 * schema needs the form's scopes: "Describe the form" for `form()`, "Send the form" for the rest. Uploads go
 * through the JSON endpoints either way.
 *
 * The answer to each method is the same whichever way it asks: settings, rules and field settings are objects,
 * and errors are a list.
 */

/** SHA-256's round constants and first hash: the fractions of the cube and square roots of the first primes. */
const K = new Int32Array(64);
const H = new Int32Array(8);
for (let n = 2, count = 0; count < 64; n++) {
  let prime = true;
  for (let d = 2; d * d <= n; d++) {
    if (n % d === 0) {
      prime = false;
      break;
    }
  }
  if (prime) {
    if (count < 8) {
      H[count] = (Math.sqrt(n) * 2 ** 32) | 0;
    }
    K[count++] = (Math.cbrt(n) * 2 ** 32) | 0;
  }
}
const W = new Int32Array(64);
const encoder = new TextEncoder();

/**
 * SHA-256 of a text, as hex. In plain JavaScript, because `crypto.subtle` needs HTTPS and is slow for many
 * small inputs.
 *
 * @param {string} text
 * @returns {string}
 */
function sha256(text) {
  const bytes = encoder.encode(text);
  const length = bytes.length;
  const words = new Int32Array(((length + 72) >> 6) * 16);
  for (let i = 0; i < length; i++) {
    words[i >> 2] |= bytes[i] << (24 - (i & 3) * 8);
  }
  words[length >> 2] |= 0x80 << (24 - (length & 3) * 8);
  words[words.length - 1] = length * 8;
  const hash = H.slice();
  for (let block = 0; block < words.length; block += 16) {
    for (let i = 0; i < 64; i++) {
      if (i < 16) {
        W[i] = words[block + i];
      } else {
        const x = W[i - 15];
        const y = W[i - 2];
        W[i] = (((x >>> 7) | (x << 25)) ^ ((x >>> 18) | (x << 14)) ^ (x >>> 3)) + W[i - 7]
          + (((y >>> 17) | (y << 15)) ^ ((y >>> 19) | (y << 13)) ^ (y >>> 10)) + W[i - 16];
      }
    }
    let [a, b, c, d, e, f, g, h] = hash;
    for (let i = 0; i < 64; i++) {
      const t1 = (h + (((e >>> 6) | (e << 26)) ^ ((e >>> 11) | (e << 21)) ^ ((e >>> 25) | (e << 7)))
        + ((e & f) ^ (~e & g)) + K[i] + W[i]) | 0;
      const t2 = ((((a >>> 2) | (a << 30)) ^ ((a >>> 13) | (a << 19)) ^ ((a >>> 22) | (a << 10)))
        + ((a & b) ^ (a & c) ^ (b & c))) | 0;
      h = g;
      g = f;
      f = e;
      e = (d + t1) | 0;
      d = c;
      c = b;
      b = a;
      a = (t1 + t2) | 0;
    }
    [a, b, c, d, e, f, g, h].forEach((value, i) => {
      hash[i] = (hash[i] + value) | 0;
    });
  }
  return Array.from(hash, (value) => (value >>> 0).toString(16).padStart(8, '0')).join('');
}

/** The fields of a form's description that GraphQL is asked for: fields, and the fields of a group or repeater. */
const FIELD = 'uid handle type label instructions required hideLabel hasValue valueKind options { value label selected } settings';
const FORM_QUERY = `query ($handle: String!, $site: String) {
  quickForm(handle: $handle, site: $site) {
    uid handle name language settings rules
    protection { wait proofOfWork captcha { provider siteKey } }
    pages { uid label rows { fields { ${FIELD} fields { ${FIELD} fields { ${FIELD} } } } } }
  }
}`;
const START_MUTATION = 'mutation ($form: String!) { quickFormsStart(form: $form) { form token wait proof today } }';
const SUBMIT_MUTATION = `mutation ($form: String!, $answers: String!, $token: String, $proof: String, $captcha: String, $site: String) {
  quickFormsSubmit(form: $form, answers: $answers, token: $token, proof: $proof, captcha: $captcha, site: $site) {
    success message redirect errors { field message } results
  }
}`;

/**
 * Solves a proof of work (ALTCHA's format): finds the number that, after the salt, hashes to the challenge. The
 * answer goes in a submit's `proof`. Pauses now and then, so a page stays responsive.
 *
 * @param {{algorithm: string, challenge: string, maxnumber: number, salt: string, signature: string}|null} proof
 * @returns {Promise<string|null>}
 */
export async function solve(proof) {
  if (!proof || proof.algorithm !== 'SHA-256') {
    return null;
  }
  for (let number = 0; number <= proof.maxnumber; number++) {
    if (sha256(proof.salt + number) === proof.challenge) {
      const { algorithm, challenge, salt, signature } = proof;
      return btoa(JSON.stringify({ algorithm, challenge, number, salt, signature }));
    }
    if (number % 2000 === 1999) {
      await new Promise((resolve) => setTimeout(resolve));
    }
  }
  return null;
}

/**
 * @param {{
 *   url?: string,
 *   graphql?: string,
 *   token?: string,
 *   site?: string,
 *   fetch?: typeof fetch,
 * }} options `url`: the site's address, for the JSON endpoints; `graphql`: the GraphQL API's address, to use it
 *   instead; `token`: a GraphQL access token; `site`: the handle of the site whose language to use
 */
export function createClient(options = {}) {
  const request = options.fetch ?? globalThis.fetch.bind(globalThis);
  const base = String(options.url ?? '').replace(/\/+$/, '');
  const endpoint = (action) => `${base}/_quick-forms/headless/${action}`;

  async function json(action, body) {
    const response = await request(endpoint(action), {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify(body),
    });
    return { status: response.status, body: await response.json() };
  }

  async function graphql(query, variables) {
    const headers = { 'Content-Type': 'application/json', Accept: 'application/json' };
    if (options.token) {
      headers.Authorization = `Bearer ${options.token}`;
    }
    const response = await request(options.graphql, { method: 'POST', headers, body: JSON.stringify({ query, variables }) });
    const answer = await response.json();
    return { data: answer.data ?? {}, error: answer.errors?.[0]?.message ?? null };
  }

  /** A description with its JSON parts as objects, as the JSON endpoint gives it. */
  function parsed(form) {
    const field = (entry) => ({
      ...entry,
      settings: typeof entry.settings === 'string' ? JSON.parse(entry.settings) : entry.settings,
      fields: entry.fields ? entry.fields.map(field) : null,
    });
    return {
      ...form,
      settings: typeof form.settings === 'string' ? JSON.parse(form.settings) : form.settings,
      rules: typeof form.rules === 'string' ? JSON.parse(form.rules) : form.rules,
      pages: form.pages.map((page) => ({ ...page, rows: page.rows.map((row) => ({ fields: row.fields.map(field) })) })),
    };
  }

  /** A result as both ways give it: errors as a list of `{ field, message }`. */
  function result(body) {
    let errors = body.errors ?? [];
    if (!Array.isArray(errors)) {
      errors = Object.entries(errors).flatMap(([field, messages]) => [].concat(messages).map((message) => ({ field, message })));
    }
    const results = typeof body.results === 'string' ? JSON.parse(body.results) : (body.results ?? null);
    return { success: body.success === true, message: body.message ?? null, redirect: body.redirect ?? null, errors, results };
  }

  const client = {
    /**
     * A form's description, by handle or UID, in the site's language: its pages, rows and fields, its rules, and
     * what a submit needs (`protection`). Null for a form that's off or not there.
     */
    async form(handle) {
      if (options.graphql) {
        const { data, error } = await graphql(FORM_QUERY, { handle, site: options.site ?? null });
        if (error) {
          throw new Error(error);
        }
        return data.quickForm ? parsed(data.quickForm) : null;
      }
      const query = new URLSearchParams({ form: handle, ...(options.site ? { site: options.site } : {}) });
      const response = await request(`${endpoint('schema')}?${query}`, { headers: { Accept: 'application/json' } });
      return response.ok ? parsed(await response.json()) : null;
    },

    /** A start token for one submit, how many seconds to wait at least, and the proof of work to solve. */
    async start(handle) {
      if (options.graphql) {
        const { data, error } = await graphql(START_MUTATION, { form: handle });
        if (error || !data.quickFormsStart) {
          throw new Error(error ?? 'The form couldn’t be started.');
        }
        const start = data.quickFormsStart;
        return { ...start, proof: start.proof ? JSON.parse(start.proof) : null };
      }
      const { status, body } = await json('start', { form: handle });
      if (status !== 200) {
        throw new Error(body.message ?? 'The form couldn’t be started.');
      }
      return body;
    },

    solve,

    /**
     * Sends answers, by field handle, with the start token (`token`), the solved proof (`proof`) and the
     * captcha's answer (`captcha`) as the form needs. A submit without a token or a captcha is refused.
     */
    async submit(handle, answers, { token = null, proof = null, captcha = null } = {}) {
      if (options.graphql) {
        const { data, error } = await graphql(SUBMIT_MUTATION, {
          form: handle, answers: JSON.stringify(answers), token, proof, captcha, site: options.site ?? null,
        });
        return error || !data.quickFormsSubmit ? result({ success: false, message: error }) : result(data.quickFormsSubmit);
      }
      const { body } = await json('submit', { form: handle, answers, token, proof, captcha, site: options.site ?? null });
      return result(body);
    },

    /**
     * Sends one file for an upload field, with the form's start token. Its answer's `token` goes in the field's
     * answer, in a list. Through the JSON endpoints only.
     *
     * @param {Blob} file
     */
    async upload(handle, field, file, token, name = file.name ?? 'file') {
      const data = new FormData();
      data.set('form', handle);
      data.set('field', field);
      data.set('token', token);
      if (options.site) {
        data.set('site', options.site);
      }
      data.set('file', file, name);
      const response = await request(endpoint('upload'), { method: 'POST', headers: { Accept: 'application/json' }, body: data });
      return response.json();
    },

    /**
     * Starts a form, waits as long as it asks, solves its proof of work, and sends the answers: what a page's own
     * script does. `captcha` is the captcha's answer, for forms with one.
     */
    async send(handle, answers, { captcha = null } = {}) {
      const started = Date.now();
      const start = await client.start(handle);
      const proof = await solve(start.proof);
      const left = start.wait * 1000 - (Date.now() - started);
      if (left > 0) {
        await new Promise((resolve) => setTimeout(resolve, left + 50));
      }
      return client.submit(handle, answers, { token: start.token, proof, captcha });
    },
  };

  return client;
}
