# Forms on cached pages

You can cache pages with Quick Forms forms, with Blitz, a CDN or a static copy. This page explains why that works
and what to check.

## Why it works

The HTML of a form is the same for every visitor. It holds no session, cookie or CSRF token, and nothing about one
visitor.

- **The start token is fetched later.** When a visitor first moves into a form, the script asks the server for a
  signed start token and a proof of work. How old the cached page is doesn't matter. The token lasts a day: a
  visitor who sends a form more than a day after starting it is asked to reload the page.
- **Posts are checked by origin.** The server looks at where a post comes from (the `Sec-Fetch-Site` header, or
  else `Origin`) instead of at a token in the page.
- **Per-visitor values stay in the browser.** Links to carry on later or to change answers hold their token after
  the `#`, which never reaches the server. Pre-filling from the address is done by the script.

You don't need to set anything up, and you don't need to add a CSRF token to the page.

Some older browsers don't send these headers. On Craft 5, the token request then also gives them a CSRF token and sets
its cookie, for those visitors only. Craft 6 doesn't accept their posts, because that would need a session for
every visitor.

## Craft 6 posts to the form's own page

On Craft 5, a form posts with an `action` input. On Craft 6, it posts to the address of the page it's on, without
an action, so sending a form doesn't give the visitor a session cookie. Your cache or CDN has to pass `POST`
requests for page addresses through to Craft.

## Blitz

When [Blitz](https://putyourlightson.com/plugins/blitz) is installed, Quick Forms works with it without any setup.

- A page that shows a form is tagged `quick-forms` and `quick-forms:<form ID>`.
- Saving a form, turning it on or off, changing its translations, moving it to the trash or restoring it refreshes
  the pages that show it, as your Blitz refresh mode says.
- A page that shows a visitor's answer or payment is kept out of the cache.

Changes to your form templates or to the plugin's settings don't refresh pages by themselves. Refresh every page
with a form:

```bash
php craft blitz/cache/refresh-tagged quick-forms
```

## CDNs and saved copies

A CDN or a saved HTML copy of a page works too, as long as the visitor's browser can reach the site for the other
requests. Check these:

- **Don't cache the token request.** It's `actions/quick-forms/submit/context` on Craft 5 and `_quick-forms/context`
  on Craft 6. It's sent with `Cache-Control: no-store`, so don't override that header.
- **Keep the query string** on that request. It names the form.
- **Pass `POST` requests** through to Craft, with their `Origin` and `Sec-Fetch-Site` headers.
- **Keep the address the same.** The form's page has to be on the same origin as the site that takes the post. A
  copy served from another domain is refused. Behind a proxy, Craft has to see the public host and scheme.

The same applies to Craft Cloud's static caching. Quick Forms is designed for it, and cached pages are covered by
tests with Blitz and checks on Craft 6, but it was not tried on Craft Cloud itself. Test a form on your Cloud
environment before you rely on it.

For front ends on another origin, use the [headless endpoints](headless.md) instead.

## What is never cached

- A page that shows the answer to a post without JavaScript: errors, or the success message with the visitor's
  results.
- A page that shows how a payment went, after the visitor comes back from the payment provider.
- The token request and the answers to posts, which are sent with `Cache-Control: no-store`.

Blitz is told not to cache those pages. If you use another full-page cache, make sure it doesn't store `POST`
responses, and doesn't store pages with a `qf-payment` query parameter.

## What can go out of date

A cached page keeps what it was made with until you refresh it:

- the "Add to cart" field's variants and prices;
- submissions listed with `craft.quickForms.publicSubmissions()`;
- captcha site keys.

Set an expiry for those pages, or refresh them when the data changes.

See also [templates.md](templates.md), [spam.md](spam.md) and [performance.md](performance.md).
