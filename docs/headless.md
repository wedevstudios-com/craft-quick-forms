# Headless forms

Quick Forms can describe a form to a site that draws it itself (a Next.js, Nuxt or Astro front end, an app) and
take its answers back, through Craft's GraphQL API or the plugin's JSON endpoints. Both give the same description,
and a submit passes the same checks as a post from one of Craft's own pages: the time trap, the proof of work, the
rate limit, the rules, validation, content rules, the captcha, and a start token that can only be used once.

A small JavaScript client with no dependencies is in the plugin at
`src/web/assets/client/quick-forms-client.js`. It runs in browsers and in Node 20 or later.

## What a description holds

A form in the language of a site: its `uid`, `handle`, `name` and `language`; its `settings` (labels of the
buttons, the error message, the display, whether it shows progress and results); its `pages`, each with `rows` of
`fields`; its `rules`; and `protection`, what a submit needs. Each field has its `handle` (answers are sent by it),
`type`, `label`, `instructions`, `required`, `hideLabel`, `hasValue`, `valueKind`, `options` (`value`, `label`,
`selected`), `fields` (inside a group or a repeater) and the `settings` of its type.

It never holds where answers go: no notifications, integrations, storage settings, redirects or messages for after
sending. A quiz's scores stay on the server.

## Sending a form

1. **Start.** Ask for a start token: `token`, `wait` (the seconds to wait at least before sending) and `proof`, a
   proof of work to solve when the form asks for one (ALTCHA's format; the client's `solve()` does it).
2. **Send** the answers as an object by field handle, with `token` and the solved `proof`. Files go first, one at a
   time, through the upload endpoint, and their tokens go in the field's answer as a list.

A submit without a start token is refused, unless the form has a captcha and the captcha's answer comes with it
(`captcha`). The captcha then stands in for the token's checks, so it has to answer yes: a captcha service that
can't be asked catches the post. The answer is `success`, `message`, `redirect` (for forms that send people somewhere), `errors`, by
field handle, and `results` (a poll's results, for forms that show them).

## GraphQL

Craft's GraphQL API: `actions/graphql/api` on Craft 5, or the route the site gives it; `/graphql` on Craft 6, once
it's turned on under Settings → GraphQL. A schema gets two scopes per form, under "Quick Forms":

- **Describe the form**: the queries `quickForm(handle, site)` and `quickForms(handle, site)`;
- **Send the form**: the mutations `quickFormsStart(form)` and `quickFormsSubmit(form, answers, token, proof,
  captcha, site)`.

A schema without either has none of them. The schema also needs the sites it answers on. Settings, rules, field
settings, proofs and results are JSON text, and `answers` is a JSON object as text.

```graphql
query {
  quickForm(handle: "contact") {
    name
    settings
    protection { wait proofOfWork captcha { provider siteKey } }
    pages { label rows { fields { handle type label required options { value label } settings } } }
  }
}

mutation ($answers: String!, $token: String, $proof: String) {
  quickFormsSubmit(form: "contact", answers: $answers, token: $token, proof: $proof) {
    success message redirect errors { field message }
  }
}
```

The queries' answers are cached as Craft caches GraphQL; saving a form or its translations clears them.

## JSON endpoints

At the site's address, on both Craft versions:

| Request | Body | Answer |
|---|---|---|
| `GET _quick-forms/headless/schema?form=contact&site=de` | | The description |
| `POST _quick-forms/headless/start` | `{"form": "contact"}` | `form`, `token`, `wait`, `proof`, `today` |
| `POST _quick-forms/headless/submit` | `{"form", "answers", "token", "proof", "captcha", "site"}` | 200, 422 with errors, or 400 without a token or captcha |
| `POST _quick-forms/headless/upload` | multipart: `form`, `field`, `token`, `file` | The file's token |

`form` is a handle or a UID; `site` is a site's handle and defaults to the site of the address. They take posts from
any origin without a CSRF token, as GraphQL does: no one is signed in for them. Browsers on another origin need the
site to answer CORS for these paths (in the web server, or a proxy).

## The client

```js
import { createClient } from './quick-forms-client.js';

// JSON endpoints, or GraphQL with `graphql` (and `token` for a schema other than the public one).
const client = createClient({ url: 'https://example.com' });
const form = await client.form('contact');
const result = await client.send('contact', { firstName: 'Ada', email: 'ada@example.com' });
if (!result.success) {
  // result.errors: [{ field: 'email', message: '…' }]
}
```

`send()` starts the form, waits as long as it asks, solves the proof of work and submits. `start()`, `solve()`,
`submit()` and `upload()` do each step alone. `tests/browser/headless-check.mjs` is a whole front end in one page:
it draws a form from GraphQL alone and sends it.
