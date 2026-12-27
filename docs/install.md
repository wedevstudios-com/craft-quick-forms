# Installing and setting up

This page covers what you need, how to install Quick Forms, and what to set up before your forms go live.

## Requirements

- Craft CMS 5.12 or later, or Craft CMS 6 (6.0.0-beta.5 or later)
- PHP 8.2 or later, with the `dom`, `fileinfo`, `intl`, `json` and `mbstring` extensions
- PostgreSQL, MySQL 8 or MariaDB

On Craft 6 you also need `craftcms/yii2-adapter`.

The "Add to cart" field needs Craft Commerce, and works on Craft 5.

## Install with Composer

On Craft 5:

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

The first line lets Composer run a part of Craft's Yii 2 adapter, and `-W` lets it choose versions of shared packages
that go together. A site that has the adapter already needs neither.

## Install from the Plugin Store

In the control panel, open the Plugin Store, search for "Quick Forms" and install it.

## Licence

Quick Forms is a commercial plugin with one paid edition. There is no free edition and there are no feature
tiers. It's sold under the [Craft License](../LICENSE.md): each licence covers one production environment.

## After you install

The plugin adds a "Forms" section to the control panel.

The first time someone who may manage settings opens it, the section opens **Set up Quick Forms**: five short
steps, each of which you can skip.

1. **Files**: choose the volume for uploads and signatures (see [below](#choose-a-volume-for-uploads)).
2. **Email**: who emails come from, whether the sender's domain is set up to send, and a test email to yourself.
3. **Scheduler**: the cron line for your server, and when the scheduler last ran.
4. **Other form plugins**: what Quick Forms found of Formie, Freeform, Wheel Form or Contact Form, and the way to
   import it.
5. **Your first form**: starters to begin from, and how to put a form in a template.

The Overview screen links to the setup until it's been opened, and the Form health screen keeps a link to go through
it again.

After an install or an update, the Overview screen asks people who may manage settings to run the checks. The link
opens the Form health screen, which checks:

- the database tables;
- the scheduler;
- the sender's domain for email;
- whether forms with uploads or signatures have a volume to keep files in;
- whether forms with encrypted fields have their key;
- whether the captchas, spam services, payment providers and integrations your forms use are set up;
- whether live forms show without errors;
- whether the templates of your email layouts exist.

Each check that needs attention has a "Fix it" link where there's a screen to fix it on.

To make your first form, open Forms and make a new one. You can start with a blank form or with a starter. If you're
moving from Formie, Freeform, Wheel Form or Contact Form, see [migrating.md](migrating.md).

## Set up the scheduler

Every five minutes, the scheduler sends emails and integration calls whose job was lost, checks payments that are
waiting, runs scheduled exports, sends the daily digest, deletes old submissions and spam, and looks for problems.

Emails, integration calls and exports run in Craft's queue, so your site also needs a working queue.

On Craft 5, add this line to cron on your server. Run it from your project's folder:

```bash
*/5 * * * * php craft quick-forms/schedule
```

On Craft 6, the plugin adds its task to Craft's scheduler. Add this line to cron instead:

```bash
* * * * * php craft schedule:run
```

The Form health screen shows when the scheduler last ran.

You can run one task by itself:

```bash
php craft quick-forms/schedule/emails
php craft quick-forms/schedule/deliveries
php craft quick-forms/schedule/payments
php craft quick-forms/schedule/exports
php craft quick-forms/schedule/digest
php craft quick-forms/schedule/retention
php craft quick-forms/schedule/cleanup
php craft quick-forms/schedule/health
```

A single task doesn't count as the scheduler having run. See [developers.md](developers.md) for what each does.

For monitoring and deploy scripts, `quick-forms/health/check` exits with an error when something needs attention:

```bash
php craft quick-forms/health/check
php craft quick-forms/health/test-submit <handle>
```

The second command checks sample answers against one form without storing or sending anything.

## Choose a volume for uploads

Forms with file uploads or drawn signatures need a volume. The volume's files must have no public URLs. The
settings screen refuses a volume that has them.

1. Make a filesystem without public URLs, in a folder outside your web root.
2. Make an asset volume that uses it.
3. Open Forms, then Settings, and choose it under "Volume for uploads".

Don't give anyone Craft's permissions for that volume's assets. People download a submission's files through
Quick Forms, which checks that they may see the submission.

Uploads are also limited by PHP, by Craft's `maxUploadFileSize` and `allowedFileExtensions` settings, and on Craft
Cloud to 6 MB a file.

## Permissions

Set these for user groups or users in Craft's user settings, under "Quick Forms". Admins have them all. A nested
permission also needs the permission it sits under. Your users also need Craft's own permissions to use the control
panel and to open the plugin's section.

| Permission | Nested under | What it allows |
|---|---|---|
| View forms | | See the Overview screen and the list of forms |
| Create forms | View forms | Make new forms and copy forms |
| Edit forms | View forms | Change forms in the builder, their settings and their translations |
| Change advanced form settings | Edit forms | Change spam protection, privacy, integrations, payments, redirects and anything that sends data elsewhere, and see hidden fields and the handles of saved fields |
| Delete forms | View forms | Move forms to the trash and restore them |
| View submissions | | See the inbox, each submission, the email log and each form's results |
| Edit submissions, notes and statuses | View submissions | Change submissions, add notes and set statuses |
| Move submissions into and out of "*status*" | Edit submissions, notes and statuses | One permission for each status that's marked as restricted |
| Delete submissions | View submissions | Delete submissions |
| Export submissions | View submissions | Export submissions and use the Exports screen |
| Review the spam folder | View submissions | See the spam folder and act on what's in it |
| Use AI | | Use AI, together with the other permissions each task needs, once an admin has turned it on. See [ai.md](ai.md) |
| Manage Quick Forms settings | | Change the plugin's settings and open the Form health screen |
| Search, export and erase personal data | Manage Quick Forms settings | Use the Privacy screen, which covers every submission of every form. See [privacy.md](privacy.md) |

Importing a form file needs "Create forms", "Edit forms" and "Change advanced form settings".

Only admins can change the settings that send data to other services or name environment variables: captcha and
spam service keys, the virus scanner, the encryption key variables, and the AI and assistant settings. Importing
from another plugin is for admins too.

## The config file

You can fix settings in a config file: `config/quick-forms.php` on Craft 5, `config/craft/quick-forms.php` on
Craft 6. A value in the file takes the place of the one saved from the settings screen.

```php
<?php

return [
    'theme' => 'bootstrap',
    'uploadVolume' => '00000000-0000-0000-0000-000000000000', // the volume's UID
    'alertRecipients' => '$QF_ALERT_RECIPIENTS',
    'turnstileSiteKey' => '$TURNSTILE_SITE_KEY',
    'turnstileSecretKey' => '$TURNSTILE_SECRET_KEY',
];
```

Give secrets as environment variable names, not as the secrets themselves.

| Setting | Default | What it does |
|---|---|---|
| `theme` | `'plain'` | `plain`, `tailwind` or `bootstrap`. See [templates.md](templates.md) |
| `includeCss` | `true` | Whether the plain theme loads its stylesheet |
| `uploadVolume` | `''` | The UID of the volume for uploads |
| `allowSvgUploads` | `false` | Whether upload fields may take SVG images, which are cleaned first |
| `virusScanner` | `''` | A ClamAV daemon, as `tcp://host:port` or `unix:///path`, or an environment variable that holds one |
| `whenScannerFails` | `'refuse'` | `refuse` or `accept` a file when the scanner can't be reached |
| `pendingUploadHours` | `24` | How long an upload waits for its form to be sent |
| `defaultRetentionDays` | `365` | How long new forms keep submissions |
| `storeIpAddresses` | `false` | Whether submissions record the visitor's IP address |
| `deletedUserSubmissions` | `'keep'` | `keep` or `delete` a user's submissions when the account is deleted |
| `encryptionKey` | `'$QF_ENCRYPTION_KEY'` | The environment variable with the key for encrypted fields |
| `previousEncryptionKeys` | `'$QF_ENCRYPTION_KEY_PREVIOUS'` | The environment variable with earlier keys, comma-separated |
| `spamRetentionDays` | `30` | How long the spam folder keeps what it caught |
| `blockedWords`, `blockedEmails`, `blockedDomains`, `blockedIps` | `''` | Block lists, one entry per line |
| `maxLinks` | `3` | The most links in a post; `0` for no limit |
| `detectGibberish` | `true` | Whether answers that look like random letters count as spam |
| `captchaAfterConsent` | `false` | Whether captchas wait for `QuickForms.consent()` |
| `confirmationsPerAddress` | `3` | Emails to one visitor's address in an hour |
| `confirmationsPerIp` | `10` | Emails to visitors from one connection in an hour |
| `attachmentLimit` | `10` | Megabytes of attachments in one email |
| `alertRecipients` | `''` | Who gets alerts: addresses, or an environment variable |
| `sendDigest` | `false` | Whether they also get a daily digest |
| `dkimSelectors` | `''` | Extra DKIM selectors for the sender check |
| `paymentsPerIp` | `5` | Payments one connection can start in an hour |
| `paymentsPerForm` | `100` | Payment pages one form can open in an hour |
| `allowPrivateWebhooks` | `false` | Whether webhooks may call private network addresses and use plain HTTP |

`allowPrivateWebhooks` has no field on the settings screen. You can set it only in the config file. Use it for a
local n8n or a test receiver, and leave it off otherwise.

The other settings are covered where they belong: captcha and service keys in [spam.md](spam.md), `gateways` in
[payments.md](payments.md), and the `ai…` and `mcp…` settings in [ai.md](ai.md). Emails are covered in
[notifications.md](notifications.md), and webhooks in [integrations.md](integrations.md).

## Updating

On Craft 5:

```bash
composer update wedevstudios/craft-quick-forms
php craft up
```

On Craft 6:

```bash
composer update wedevstudios/craft-quick-forms
php artisan craft:up
```

You can also update from the control panel's Updates screen. Afterwards, open the Form health screen.

## Uninstalling

Uninstalling deletes your data. It removes the plugin's database tables, every submission, and the submission
statuses and email layouts in project config. Export what you want to keep first. To keep your forms as files:

```bash
php craft quick-forms/forms/export --folder=forms
```

Files that visitors uploaded stay in the upload volume. Delete them yourself if you no longer need them.

On Craft 5:

```bash
php craft plugin/uninstall quick-forms
composer remove wedevstudios/craft-quick-forms
```

On Craft 6:

```bash
php artisan craft:plugin:uninstall quick-forms
composer remove wedevstudios/craft-quick-forms
```
