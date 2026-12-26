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
