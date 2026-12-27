<p align="center"><img src="src/icon.svg" width="100" height="100" alt=""></p>

# Quick Forms for Craft CMS

Forms for Craft CMS, built for the people who make and answer them: a builder editors can use, an inbox for what
comes in, emails that arrive, spam protection that doesn't annoy visitors, payments, integrations and privacy
settings that start private. One edition, with everything in it.

## Features

**Building forms**

- A drag-and-drop builder that also works with the keyboard alone, with field settings in a panel beside the form, a
  preview and a history of changes. Starters for contact, feedback, event, newsletter, data request and complaint forms.
- 23 field types: text, paragraph, email, phone, website, number, date, dropdown, radio buttons, checkboxes, consent,
  rating and scale, file upload, signature, hidden, group, repeater, table, calculation, heading, text block, payment
  and Commerce product.
- Pages with a progress bar, conditions that show or hide fields, pages and buttons, and calculations for quotes and
  totals. Forms can save a draft and come back to it, or ask one question at a time.
- Forms in every site's language: translate them on a screen or with XLIFF and CSV files.

**On your site**

- One line in a template: `{{ quickForms('contact') }}`. Plain, Tailwind and Bootstrap themes, or your own
  templates.
- About 7 KB of compressed JavaScript for a simple form, loading more only for the fields that need it. Forms can be
  sent without JavaScript too.
- Made for cached pages: static caching, Blitz and Craft Cloud keep working, and the form fetches what's per visitor.
- Accessible to WCAG 2.2 AA, checked with axe-core and in right-to-left languages.
- Headless: GraphQL, JSON endpoints and a small client for front ends of your own.

**What comes in**

- An inbox across forms, with statuses, assignments, notes, approvals and a history of each submission. Submissions
  open beside the list or on a page of their own.
- Exports to CSV, Excel and JSON, now or on a schedule, and a PDF of each submission.
- Results for surveys and quizzes: each choice and rating counted, with averages, bars and scores.

**Email**

- Notifications to your team and confirmations to visitors, with placeholders, layouts, attachments and conditions.
- Sent in the queue and tried again, with a log of every email, a check of the sender's domain, and an alert when
  something fails or a busy form goes quiet.

**Spam**

- Invisible checks first: a honeypot, timing, a proof of work and rate limits. Then content rules, and if you want
  them, Turnstile, reCAPTCHA, hCaptcha or Friendly Captcha, Akismet, CleanTalk or OOPSpam.
- A spam folder to check what was caught, and to send back what wasn't spam.

**Payments**

- Stripe, PayPal, Mollie and Square, for fixed amounts, amounts from the answers, donations and Stripe
  subscriptions. Emails and integrations wait until the payment is paid.
- Craft Commerce: a form can put a product in the visitor's cart.

**Integrations**

- HubSpot, Salesforce, Dynamics 365, Pipedrive, Zoho CRM, Mailchimp, Klaviyo, Brevo, Kit, MailerLite, Campaign
  Monitor, Constant Contact, ActiveCampaign, Google Sheets, Airtable, Notion, Slack, Teams, Zapier, Make, n8n,
  webhooks, and Craft entries and users.
- Each sends only the fields you map, in the queue, and tries again for three days.

**Privacy**

- IP addresses aren't kept unless you turn that on. Each form keeps its answers for as long as you say.
- Answers can be encrypted in the database. Search, export and erase one person's data across every form.

**For editors and developers**

- Thirteen permissions, and one for each restricted status, down to who may change settings that send data
  elsewhere.
- Moves forms, notifications, submissions and files from Formie, Freeform, Wheel Form and Contact Form, with a dry
  run first.
- AI to draft and translate forms and summarize answers, with your own provider, off until an admin turns it on.
- Events, your own field types and integrations, console commands, and forms kept as files in your repository.
- In English, German, French, Spanish and Dutch.

## Requirements

- Craft CMS 5.12 or later, or Craft CMS 6 with Craft's Yii 2 adapter (`craftcms/yii2-adapter`)
- PHP 8.2 or later, with `dom`, `fileinfo`, `intl` and `mbstring` (Craft 6 requires PHP 8.5)
- PostgreSQL, MySQL 8 or MariaDB

## Installation

From the control panel: **Settings → Plugins → Plugin Store**, search for *Quick Forms*, and install it. Or, in
your project's folder:

```bash
composer require wedevstudios/craft-quick-forms
php craft plugin/install quick-forms
```

On Craft 6:

```bash
composer config allow-plugins.yiisoft/yii2-composer true
composer require craftcms/yii2-adapter wedevstudios/craft-quick-forms -W
php artisan craft:plugin:install quick-forms
```

Then open **Forms** in the control panel. **Set up Quick Forms** takes you through uploads, email, the scheduler and
your first form, and [Moving from another form plugin](docs/migrating.md) brings along what you have.

## Documentation

All of it is in [docs](docs/README.md).

## Support

Report bugs and ask questions in the [issue tracker](https://github.com/wedevstudios-com/craft-quick-forms/issues),
or write to support@wedevstudios.com. Report security problems privately, as [SECURITY.md](SECURITY.md) says.

## Licence

Quick Forms is commercial software, released under the [Craft License](LICENSE.md). It's free to try on development
sites; production sites need a licence from the Craft Plugin Store.
