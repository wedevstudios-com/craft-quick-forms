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
- Forms of several pages, with a progress line, Back and Next (each page checked on the server), and an optional
  review step that lists the answers with a way back to each.
- Conditions: show or hide a field or a page, hide the send button, send visitors to another address, or set the
  submission's status, when all or any of a set of conditions hold, in groups up to three deep. Comparisons fit each
  kind of answer (text, number, date, choice, list, checked). The server works the conditions out again and ignores
  answers to hidden fields.
- Calculation fields: arithmetic, comparisons, rounding, dates and a few functions on other fields' answers, shown as
  a number, an amount of money or a percentage, worked out as the visitor types and again on the server.
- Group, repeater and table fields, with fields inside them; repeaters and tables add and remove items, with a least
  and a most.
- Save and continue later: a private link, valid for a number of days the form sets, fills the answers in again on
  any device. Optional partial entries keep what visitors typed before they leave.
- A funnel per form: how many visitors saw the form, started it, reached each page and sent it, counted per day
  without anything about the visitor.
- Fields filled in from the page's address (`?topic=billing`), and UTM and other chosen parameters kept with each
  submission.
- In the builder: a Logic tab with each field's conditions, conditions on pages, a "Form rules" dialog, a formula
  box that says at once what's wrong, the fields inside a group, repeater or table, and "Try answers" in the
  preview.
- File upload fields: the kinds of file, the largest size and the most files per field, sent as they're chosen
  with the script and with the post without it. Every file is checked on the server (its extension, its content and
  the type the browser gave, executable names and double extensions refused, markup refused), images are drawn
  again without their metadata (such as where a photo was taken), and an optional ClamAV daemon scans each one.
  Files are kept in a private volume under names of their own and only people who may see the submission can
  download them. Files never sent are deleted with Craft's garbage collection once a day has passed, by default.
- Signature fields: draw with a mouse, finger or pen, or type a full name, which is always possible.
- PDFs of submissions, with a template of the form's own if it has one.
- Email notifications: any number per form, to fixed addresses, environment variables, the address a visitor gave,
  or people chosen by an answer (such as a department), with Reply-To, From, a subject and a message with the
  answers, simple formatting and links, a layout of the site's own rendered in Craft's Twig sandbox, conditions,
  and the submission's PDF and files attached. A visitor's address only ever goes in To or Reply-To, and emails to
  visitors are capped per address and per connection.
- Emails are sent by queue jobs, once each, tried again three times when the mail server refuses them, and kept in a
  log with their state, where they can be read and sent again. Nothing is sent for spam; a post marked "not spam"
  sends its notifications then. Forms that keep no answers keep no copy of their emails.
- In the builder: a Notifications tab with a preview (with a recent submission's answers or made-up ones), a test
  sent to yourself, and a check of the sender's domain (SPF, DKIM and DMARC) in plain words.
- Alerts when a notification can't be sent, and an optional daily digest of submissions, spam, failed emails and
  quiet forms.
- A task every five minutes (Laravel's scheduler on Craft 6, `php craft quick-forms/schedule` from cron on Craft 5)
  that sends lost emails again, sends the digest and deletes expired spam, drafts and abandoned uploads.
- A submissions inbox: sources by form and status, "Assigned to me" and "Waiting for my approval", columns for each
  field, filters by answer, assignee and approval, and bulk actions to change the status, assign, mark as spam and
  send the notifications again.
- Each submission on its own page and in a slide-out from the index: the answers, the status, who it's assigned to,
  internal notes, a reply by email to the person who sent it, and a log of what happened to it.
- Statuses with permissions of their own, checked on the server, and statuses that may show on the site.
- Approval steps: up to five per form, each with its approvers, who get an email and approve or reject, with a status
  for each outcome.
- Changing a submission's answers in the control panel, and a private link that lets the person who sent it change
  their answers for a number of days.
- `craft.quickForms.publicSubmissions()`, to list submissions with a public status on the site, with only the
  fields the form chooses.
- Exports of submissions to CSV, Excel and JSON, filtered by status, dates or a selection, written in steps by queue
  jobs so a large export finishes and an interrupted one resumes. Cells that a spreadsheet would read as formulas
  are made safe. Export settings can be saved, run again and run daily, weekly or monthly, with an email to the
  people who should get the file.
- Integrations: send a form's answers to Standard Webhooks (signed, with presets for Zapier, Make and n8n), Slack,
  Microsoft Teams, HubSpot, Salesforce, Pipedrive, Zoho CRM, Dynamics 365, Mailchimp, Brevo, ActiveCampaign,
  Klaviyo, Campaign Monitor, Constant Contact, MailerLite, Kit, Google Sheets, Airtable and Notion, or create an entry
  or register a user on the site. Each integration maps answers or fixed text to the service's fields, can have
  conditions, and says in one line where the answers go.
- Each call is a queue job, so a slow or failing service never slows a visitor down. Failed calls are tried again
  over three days, with a log of every call, "Try now", and sending again; a webhook that answers "410 Gone" stops
  its integration until it's turned on again.
- Secrets are environment variables only, never in the form, its export or project config, and never in the log.
  Each service is called only at its own fixed address and API version; webhooks can't go to private network
  addresses.
- In the builder: an Integrations tab. In the control panel: an Integration status screen with each service's API
  version and last good call, each form's integrations, and the calls.
- Payments: a payment field takes a fixed amount, or what a number, a choice or a calculation comes to (a donation
  with a least and a most, for example), once or every week, month or year, on Stripe's, PayPal's, Mollie's or
  Square's own page with the site's own account. The amount is always worked out on the server from the form and
  the answers it accepted, never taken from the browser.
- A submission whose payment is waiting is kept, but its notifications and integrations go only once the provider
  confirms the payment, through a signed notification, the visitor coming back or a check every five minutes. A
  notification only says which payment to ask about, so one that comes twice, late or out of order changes nothing,
  and a paid payment is never made unpaid again. Refunds made at the provider show on the submission.
- Against card testing: forms that take payments keep the honeypot, time check and proof of work on, take at most
  20 posts an hour from a connection, and limit the payments a connection can start and the payment pages a form
  can open in an hour. A payment can be started five times at most.
- The payment's state, amount and reference on the submission, in the index, in exports and in receipts
  (`{payment.amount}`, `{payment.status}`, `{payment.provider}`, `{payment.reference}`), with a "Check with
  {provider}" button. Payment providers are set up under Settings → Payments, with their keys in environment
  variables and the address each provider's notifications go to.
- A Privacy screen: find everything kept about an email address, across every form's submissions, uploaded files,
  the email log, saved drafts, caught spam, consent records, payments and integration calls; export it as a ZIP;
  or erase it, after typing the address again. The address is never put in a URL or kept, and the log says only
  that a search, export or erase happened. Consent records keep their wording and date without the address, and
  payments keep their amount without the payer.
- Every form chooses how long it keeps answers when it's made (or keeps nothing and only sends notifications), and
  can keep them until a date instead; the scheduler deletes older submissions with their files. The Privacy screen
  lists each form's period, its oldest answer and what the next clean-up will delete.
- Fields can be encrypted in the database (AES-256-GCM) with a key in an environment variable: their answers, and
  the emails, integration calls and reply notes of their forms. A copy of the database alone can't be read. Search
  by email still works through a keyed hash. `php craft quick-forms/privacy/new-key` makes a key and
  `php craft quick-forms/privacy/rotate-key` changes to a new one.
- When a user account is deleted, its submissions are kept without the link to the account, or deleted, as the
  Privacy screen says.
- Consent fields record the wording people agreed to and a version of the notice.
- Starter forms for data requests (GDPR) and complaints (UK).
- Accessibility: forms explain the asterisk of required fields once, and the builder's check also warns about
  wording that relies on the layout, links that say only "here", choices without words and answers asked for twice.
  A conformance report against WCAG 2.2 AA is in `docs/accessibility.md`.
- A Translations screen for each form: every text of the form and its notifications beside a box for its
  translation, for one site or for every site in a language. A site shows its own texts first, then its language's
  (`de-CH`), then the language alone (`de`), then the form's. Translations go out and come back as XLIFF 1.2 or CSV
  files for translators; a file only fills in texts the form has.
- Notification subjects and messages can be translated, and every email goes out in the language of the site the
  form was sent from, including those sent when a post is marked "not spam" and after a payment.
- Headless forms: a GraphQL query (`quickForm`, `quickForms`) and two mutations (`quickFormsStart`,
  `quickFormsSubmit`), each behind a scope per form, and JSON endpoints for a form's description, a start token, a
  submit and an upload. A submit needs a start token or a captcha's answer, and passes every check a post from a
  page does. A small JavaScript client with no dependencies is in `src/web/assets/client`; `docs/headless.md`
  explains it all.
- "One question at a time": a form can show each question on its own, with the heading or text before it, a count,
  and Enter to go on, in the same accessible markup. Without JavaScript the whole form shows.
- A "Rating or scale" field: numbers (such as 0 to 10) or stars, with words for the two ends.
- Quizzes: choices can have a score, and each submission's score is worked out on the server, for
  `{submission.score}` and `{submission.maxScore}` in messages and notifications.
- A Results screen for each form: how people answered each choice field and rating so far, with averages and the
  spread of quiz scores. Polls can show the results to visitors after they send the form, once a set number of
  people have, as counts and percentages only.
- Form health: an Overview screen with each form's submissions, finish rate, spam and deliveries over 30 days, and
  alerts, sent once to the alert addresses and resolved by themselves, when emails or integration calls fail, a
  form gets far fewer submissions than usual, the scheduler stops, or the sender's domain has neither SPF nor
  DMARC. A small "Needs attention" dashboard widget, a check screen that opens after each upgrade, and
  `php craft quick-forms/health/check` and `quick-forms/health/test-submit <form>` for monitoring.
- A spam folder screen with why each post was caught.
- Tools for AI assistants through Craft's MCP server, on Craft 5 and Craft 6: list and read forms, the field types,
  figures, what needs attention and results; creating and changing forms, and reading answers, only when an admin
  turns them on. Each tool runs as the user, with their permissions.
- Forms can let AI agents in visitors' browsers fill them in (WebMCP), with a description for agents; submissions
  say when the browser reported an agent.
- AI, off until an admin turns it on, through Craft's AI settings on Craft 6 or the site's own key on Craft 5
  (OpenAI, Gemini, Mistral or a service with an OpenAI-compatible API): draft a form from a description, a PDF or a
  screenshot; change a form by asking in the builder, applied as one step that Undo takes back; fill in a
  translation's empty boxes; sum up written answers once enough people have answered; and screen posts for spam
  and sort them into categories in a hidden field. Nothing is saved until someone accepts it. Only fields on a
  form's list for AI are sent, never encrypted fields, files, signatures or payments, and there are limits per
  user per day and per site per month. A "Use AI" permission.
- Importers for Formie, Freeform, Wheel Form and Contact Form: forms, notifications, submissions with their dates and
  statuses, and files, with a dry run that reports what would happen first. Running an import again brings only
  what's new. Values the other plugin filled in with Twig become placeholders where they can, and plain text with a
  note otherwise.
- An "Add to cart" field for Craft Commerce: the variants on sale with their price, and how many. Once the form is
  sent, the chosen product goes into the visitor's cart with the other answers as its options, and the submission
  shows the order.
- Events for developers: validating a post, after a post is accepted, before a notification is sent, after a payment
  is paid, before a form is drawn, after a form is saved or moved to the trash, and for registering integrations of
  their own. They're listed in `docs/developers.md`, with the Twig API and the console commands.
- `craft.quickForms.forms()`, which lists the forms that are on.
- A console command for each scheduled task, such as `quick-forms/schedule/emails`.
- Blitz support: pages that show a form are tagged and refreshed when the form changes, and a page that shows one
  visitor's answer or payment is never cached.
- Right-to-left languages: forms, the builder and the control panel screens mirror, and the builder's arrow keys
  move fields the way the screen shows. Text fields and answers take the direction of what's typed in them.
- Published budgets for what a page loads per field type, the queries of a page and of a post, and a form with 500
  fields, in `docs/performance.md`, checked by the tests.

### Security
- A security review of every action, endpoint, upload, outgoing request and payment step. AI drafts are always
  saved as new forms; environment variables in a notification's sender, the virus scanner, keys and payment
  providers are admin-only; files kept after a failed post count against the upload limit; product answers must be
  ones the field sells; payment forms can't let people change their answers, nor work out an amount from a hidden
  field; Teams messages escape Markdown; the address guard checks IPv4 addresses inside IPv6 ones; drafts and caught
  spam are capped in size; headless posts are kept without the signed-in user; edit links lose their token in the
  email log and previews; export profiles belong to whoever made them; and restoring a form by import needs the
  Delete forms permission.
