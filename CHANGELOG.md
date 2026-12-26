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
