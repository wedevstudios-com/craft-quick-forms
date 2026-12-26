# Release Notes for Quick Forms

## Unreleased

### Added
- The plugin's foundation: its control panel section, settings and permissions, on Craft 5 and Craft 6 with
  PostgreSQL, MySQL and MariaDB.
- Forms stored as one checked document each, with versions that can be restored, a trash, copies, and
  translations per language or site.
- Fourteen basic field types: text, paragraph text, email, number, phone, website, date, dropdown, radio buttons,
  checkboxes, consent, hidden, heading and text block.
- Placeholders such as `{field:email}` and `{form.name}` in messages and addresses.
- Export and import of forms as JSON files, matched by UID, in the control panel and with the
  `quick-forms/forms/export`, `import` and `import-folder` commands.
- Submission statuses and email layouts in project config.
- Forms on site pages with `{{ quickForms('handle') }}` or `craft.quickForms.render()`: accessible HTML with labels,
  fieldsets, `autocomplete`, an error summary and errors by each field, in three themes (plain, Tailwind, Bootstrap)
  as class maps, with template overrides.
- A small front-end script that sends forms without reloading the page, shows errors and moves the focus, and loads
  field scripts only for forms that need them. Forms work without JavaScript too.
- Submissions, stored by field and form version, with the site, language and status, and redirects after sending to
  an entry, a message or a checked address.
- Pages with forms can be cached: they carry no session, cookie or token, and posts are checked by where they come
  from. On Craft 6, forms post to their own page, so visitors never get a session.
- Spam protection that needs no keys and is on by default: a honeypot, a signed time trap, single-use start stamps,
  an invisible proof of work, a rate limit by IP address, and content rules (blocked words, addresses, domains and IP
  addresses, links, random letters). Each form turns the checks on or off and chooses what a caught visitor sees.
- A spam folder: caught posts are kept for 30 days by default, without creating submissions, emails or jobs, and a
  post marked "not spam" becomes a submission.
- Optional captchas (Cloudflare Turnstile, reCAPTCHA v3, hCaptcha, Friendly Captcha) and content services (Akismet,
  CleanTalk, OOPSpam), with secret keys in environment variables. Captchas load only when a visitor starts the form,
  or after consent.
- The form builder: pages, rows of up to four fields, drag and drop with a full keyboard alternative, field settings
  in a panel, undo and redo, a preview at three widths, version history with restore, and an accessibility check
  (missing labels, placeholders used as labels, missing `autocomplete`, colour used alone, skipped heading levels,
  puzzle captchas) with fixes in one click.
- Starters for new forms: blank, contact, feedback, event sign-up and newsletter sign-up.
- Form settings screens in sections (general, after sending, spam protection, data and privacy).
- Limited users: without the "change advanced form settings" permission, people don't see hidden fields, spam,
  privacy and redirect settings or the handles of saved fields, and the server refuses those changes.
