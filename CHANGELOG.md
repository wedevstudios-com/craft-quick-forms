# Release Notes for Quick Forms

## 1.0.0 - 2026-12-27

### Added
- A drag-and-drop form builder that also works with the keyboard alone, with field settings beside the form, a
  preview, a history of versions to restore, starters, and forms kept as files with console commands.
- 23 field types, from text and choices to file uploads, signatures, repeaters, tables, calculations, payments and
  Commerce products.
- Pages with a progress bar, conditions for fields, pages, buttons and notifications, calculations, saved drafts with
  a link to come back, and forms shown one question at a time.
- Forms on site pages with `{{ quickForms('handle') }}`, in plain, Tailwind and Bootstrap themes or your own
  templates, with about 7 KB of compressed JavaScript for a simple form, and without JavaScript too.
- Pages with forms can be cached, by static caches, Blitz and Craft Cloud.
- Accessible forms and control panel screens (WCAG 2.2 AA), checked with axe-core, and right-to-left layouts.
- An inbox for submissions, with statuses, assignments, notes, approvals, history, exports to CSV, Excel and JSON on
  a schedule, PDFs, and results for surveys and quizzes.
- Notifications and confirmations with placeholders, layouts and attachments, sent in the queue and tried again,
  with an email log and a check of the sender's domain.
- Spam protection that needs no keys: a honeypot, a time trap, a proof of work, rate limits and content rules, with
  a spam folder. Optional captchas (Turnstile, reCAPTCHA, hCaptcha, Friendly Captcha), content services (Akismet,
  CleanTalk, OOPSpam) and AI screening.
- Payments with Stripe, PayPal, Mollie and Square, including amounts from the answers and Stripe subscriptions, and
  products added to a Craft Commerce cart.
- 24 integrations: CRMs, email marketing, spreadsheets, Slack and Teams, Zapier, Make, n8n, signed webhooks, and
  Craft entries and users. Each sends only the fields mapped, in the queue, and tries again for three days.
- Privacy settings that start private: no IP addresses unless turned on, a retention period for each form,
  encrypted answers with key rotation, and search, export and erasure of one person's data.
- Forms in each site's language, translated on a screen or with XLIFF and CSV files.
- Headless forms with GraphQL, JSON endpoints and a small client.
- Form health: checks after each install and update, alerts by email, a daily digest and a dashboard widget.
- AI to draft, change and translate forms and summarize answers, with your own provider, and tools for AI assistants
  through Craft's MCP server. Off until an admin turns it on.
- Imports of forms, notifications, submissions and files from Formie, Freeform, Wheel Form and Contact Form, with a
  dry run first.
- A setup in five steps: uploads, email, the scheduler, other form plugins, and the first form.
- Events, your own field types and integrations, and console commands for the scheduler, health checks and privacy.
- Thirteen permissions, and one for each restricted status.
- Translations into German, French, Spanish and Dutch.

### Security
- A security review before release of every action, endpoint, upload, outgoing request and payment step.
