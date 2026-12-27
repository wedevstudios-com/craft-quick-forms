# Moving to Quick Forms from another form plugin

Quick Forms can copy your forms, notifications, submissions and files from these plugins:

| Plugin | Versions the importer reads | Name in console commands |
|---|---|---|
| Formie | 3 and 4, on Craft 5 | `formie` |
| Freeform | 5 | `freeform` |
| Wheel Form | | `wheelform` |
| Contact Form, with the submissions Contact Form Extensions saved | | `contact-form` |

The import only reads the other plugin's tables. It doesn't change or remove anything of that plugin's, and it
sends no emails and calls no integrations.

The steps are:

1. Back up and check what you need.
2. Install Quick Forms next to the other plugin.
3. Do a dry run, then import.
4. Check the forms, then change your templates.
5. Uninstall the other plugin.

Do all of it on a copy of your site first, then do it on the live site.

## Before you start

1. Back up the database:

   ```bash
   php craft db/backup
   ```

2. Keep the other plugin installed until you've finished. The import reads its database tables, and uninstalling a
   plugin removes its tables. A plugin that's installed but disabled can still be imported.
3. Sign in as an admin. Only admins can open the import screen.

Contact Form doesn't save submissions by itself. The importer reads the table of Contact Form Extensions. If that
table isn't there, there's nothing to import from Contact Form. Make the form in Quick Forms instead.

## Install Quick Forms

1. Install Quick Forms next to the other plugin. See [install.md](install.md).
2. If any form takes file uploads, choose a volume for them:
   1. In Craft's settings, make a volume whose filesystem has no public URLs, outside the web root.
   2. Go to **Forms → Settings**.
   3. Under **Uploads**, choose it as **Volume for uploads**, and save.

Without a volume, a form with a file field can't be imported.

Settings and volumes can only be changed where admin changes are allowed. If your live site has them turned off,
set these up in development and deploy them first.

### Statuses on a site with admin changes turned off

The import adds the statuses your Formie or Freeform submissions have and Quick Forms doesn't. It can't add them
where admin changes are turned off. Those submissions then get the default status.

To keep them, add the statuses first, where admin changes are allowed, under
**Forms → Settings → Submission statuses**. Give them the same handles or names as in the other plugin. Then deploy,
and import.

## Do a dry run

A dry run says what an import would do. It keeps nothing.

### In the control panel

1. Go to **Forms → Settings** and click **Import from another plugin**. The address is
   `quick-forms/settings/import`, after your control panel's address.
2. Each plugin that has tables on your site has its own list of forms. All forms are ticked. Untick the ones you
   don't want.
3. Click **Check what it would do**.

The report has a row per form:

| Column | What it says |
|---|---|
| Form | The form's name in the other plugin |
| Form in Quick Forms | The handle it'll get, that it was imported before, or that it can't be imported |
| Notifications | How many notifications the form gets |
| Submissions | How many would be imported, how many were imported before, and how many are left out as spam, unfinished or in the trash |
| Files | How many files would be copied, and how many would be left out |

The lines under a row are notes. Read all of them. They list what changes and what you need to do by hand.
[Notes in the report](#notes-in-the-report) explains them.

A dry run doesn't open the files or save any submission. A real import can report a few files or submissions that
the dry run counted as fine.

### In the console

1. List what there is to import:

   ```bash
   php craft quick-forms/import
   ```

   It shows each plugin and its forms, with their handles and how many submissions they have.

2. Do a dry run for one plugin. Use `formie`, `freeform`, `wheelform` or `contact-form`:

   ```bash
   php craft quick-forms/import formie --dry-run
   ```

3. To choose forms, give their handles, separated by commas:

   ```bash
   php craft quick-forms/import formie --forms=contactUs,eventRegistration --dry-run
   ```

## Import

### In the control panel

1. On the import screen, tick the forms you want.
2. Click **Import**. The import goes into Craft's queue and runs in the background.
3. Reload the screen. When the import is done, its report shows under **The last import**.

If it still says it's running after a while, check that your queue is running. You can run it yourself:

```bash
php craft queue/run
```

If you have several plugins to import from, do this once for each.

### In the console

The command imports at once, without the queue:

```bash
php craft quick-forms/import formie
```

`--forms` works here too:

```bash
php craft quick-forms/import freeform --forms=requestQuote
```

The command ends with an error code if a form or a submission failed. A console import doesn't show under **The
last import** in the control panel, so keep its output.

### Run it again

You can run an import as often as you like. A second run brings only what's new:

- submissions that came in since the last run are added;
- forms that are there already aren't changed, so your edits in Quick Forms stay;
- changes made in the other plugin to a form, a notification or an imported submission aren't brought over;
- a form you deleted in Quick Forms is made again, but submissions of the deleted form that are still in the
  database aren't imported into the new one;
- submissions you deleted permanently can come back.

Run it once more after you've changed your templates, to bring the submissions sent in between.

## What moves

For every plugin:

- forms, with their fields and whether they're on or off;
- submissions, with the date they were sent;
- uploaded files, copied into your Quick Forms volume. Each file passes the same checks as a new upload.

If a form's handle is taken in Quick Forms, the new form gets a number, such as `contactUs2`.

A field's handle can change too. A handle that Craft or Quick Forms keeps for itself gets `your` in front, so
`name` becomes `yourName`. Characters a handle can't have are removed. A row of more than four fields is split.

Submissions in the trash, spam and unfinished submissions are left behind.

### Formie

| Also moves | Details |
|---|---|
| Layout | Pages, page labels, rows and the label of the send button |
| Form settings | Success message, redirect to an address or an entry, whether IP addresses are kept, how long submissions are kept |
| Notifications | Name, on or off, recipients, reply-to, sender, subject, message as plain text, and whether files are attached |
| Submissions | Date, status, site, user, and the IP address if the form keeps them |

| Formie field | Quick Forms field |
|---|---|
| Single-line text | Text |
| Multi-line text | Paragraph text |
| Email | Email |
| Number, with its minimum and maximum | Number |
| Phone | Phone. Only the number is kept |
| Hidden | Hidden |
| Dropdown | Dropdown, or Checkboxes when it takes several choices |
| Radio buttons | Radio buttons |
| Checkboxes | Checkboxes |
| Agree | Consent |
| Date | Date. A time isn't kept |
| File upload | File upload, with the number of files, the size limit and the allowed kinds |
| Name, one field | Text |
| Name, several fields | A Text field for each part, such as first and last name |
| Heading | Heading |
| HTML | Text block, as plain text |
| Group, Repeater, Table, Categories, Entries, Tags, Users, Products, Variants, Calculations, Address | Paragraph text, with the answers as text |
| Any other field | Paragraph text, with the answers as text |
| Section, Summary | Not imported |
| Captcha, reCAPTCHA, hCaptcha, Turnstile, Friendly Captcha, JavaScript, Honeypot, Duplicate, Snaptcha, Password, Payment, Signature | Not imported, and neither are their answers |

A Dropdown, Radio buttons or Checkboxes field without fixed choices becomes a Text field.

### Freeform

| Also moves | Details |
|---|---|
| Layout | Pages, page labels, rows and the label of the send button |
| Form settings | Success message, redirect to an address, whether submissions and IP addresses are kept. Archived forms are off |
| Notifications | Admin notifications and notifications to an email field, with the subject, message, sender, reply-to and attachments of templates kept in the database |
| Submissions | Date, status, site, user, and the IP address if the form keeps them |

| Freeform field | Quick Forms field |
|---|---|
| Text, Regex | Text. A regex pattern isn't kept |
| Textarea | Paragraph text |
| Email | Email. One address per submission is kept |
| Phone | Phone |
| Website | Website |
| Number, with its minimum and maximum | Number |
| Hidden, Invisible | Hidden |
| Dropdown | Dropdown |
| Radios | Radio buttons |
| Checkboxes, Multiple select | Checkboxes |
| Checkbox | Consent |
| Date and time: date | Date |
| Date and time: time | Text |
| Date and time: both | Date. The time isn't kept |
| Rating | Rating or scale, with stars, 10 at most |
| Opinion scale | Rating or scale, with numbers, 10 at most |
| File upload, File drag and drop | File upload, with the number of files, the size limit and the allowed kinds |
| HTML, Rich text | Text block, as plain text |
| Any other field | Paragraph text, with the answers as text |
| Confirmation, Password, Signature, Stripe, Credit card, reCAPTCHA, Captcha, Submit, Page break | Not imported as fields, and neither are their answers |

A choice field without fixed choices becomes a Text field. A field Freeform encrypted keeps its answers as
encrypted text, which you can't read in Quick Forms. The report names these fields.

A notification template kept as a file isn't imported. The email then lists all the answers. A notification whose
addresses depend on conditions or on an answer may need its addresses added by hand, or may not be imported at all.

### Wheel Form

| Also moves | Details |
|---|---|
| Layout | One page, one field per row |
| Form settings | On or off, and whether submissions are kept |
| Notification | One email, "Email to the team", to the form's address. It lists all the answers |
| Submissions | Date and the form's site. They get the default status |

| Wheel Form field | Quick Forms field |
|---|---|
| text | Text |
| textarea | Paragraph text |
| email | Email |
| number | Number |
| tel | Phone |
| hidden | Hidden |
| date | Date |
| time | Text |
| select | Dropdown, or Checkboxes when it takes several choices |
| radio | Radio buttons |
| checkbox | Checkboxes |
| consent | Consent |
| file | File upload |
| html | Text block, as plain text |
| Any other field, such as list | Paragraph text |

Fields you turned off aren't imported, and neither are their answers. Wheel Form's email template isn't imported.

### Contact Form

Contact Form has no forms of its own. The importer makes one form for each form name in your saved submissions.
Submissions without a form name go into a form called `contact`. A form that never got a submission isn't made.

Each form has these fields:

| In the message | Quick Forms field |
|---|---|
| Sender's name (`fromName`) | Text, "Name" |
| Sender's email (`fromEmail`) | Email, "Email", required |
| `subject` | Text, "Subject" |
| `message`, or `message[body]` | Paragraph text, "Message" |
| Other parts, such as `message[Company]` | Text |

Only the email field is required. Check the other fields and set **Required** where you need it.

The notification goes to the address in Contact Form's settings in project config, with the sender as reply-to and
their subject as the subject. You need to add the address yourself if it's an environment variable, or if the
project config has none, for example because you set it in `config/contact-form.php`.

Submissions keep their dates and get the default status. Spam is left behind. Files aren't imported.

## What doesn't move

- **Conditions.** Rules that show or hide fields and pages, or decide whether an email is sent, aren't imported.
  For Formie and Freeform, the report notes each form that had them. Make them again as rules in the form builder.
- **Integrations.** CRM, email marketing, webhook and other connections aren't imported. Set them up again. See
  [integrations.md](integrations.md).
- **Payments and signatures.** Add these fields again.
- **Spam settings and captchas.** Each imported form starts with Quick Forms' own settings. See
  [spam.md](spam.md).
- **Templates and styles.** Your custom form templates, CSS, JavaScript and email designs aren't imported.
  Notification messages are plain text. See [templates.md](templates.md) and [notifications.md](notifications.md).
- **Other field settings**, such as default values of text and hidden fields, or character limits. Check each form
  in the builder.
- **Translations** of forms.

## Twig and references in texts

The other plugin may have filled in texts with Twig or its own references. Quick Forms doesn't run Twig on imported
text. Where a placeholder means the same thing, the text gets the placeholder:

| In the other plugin | In Quick Forms |
|---|---|
| A field, such as `{field:email}` or `{{ email }}` | `{field:email}`, with the field's new handle |
| All fields, such as `{allFields}` or a loop over them | `{allAnswers}` |
| The form's name and handle | `{form.name}`, `{form.handle}` |
| The submission's ID, UID, date and control panel address | `{submission.id}`, `{submission.uid}`, `{submission.date}`, `{submission.url}` |
| The site's name and address | `{site.name}`, `{site.url}` |

Anything else stays as plain text, and the report quotes it. Visitors or your team would see that text as it is, so
edit it.

In notifications:

- a reference with no placeholder is put in square brackets, such as `[submission:ip]`;
- a sender that came from an answer is replaced by the site's sender;
- an address that isn't an email address or an email field is left out;
- a notification left with no address isn't imported.

A Freeform redirect address written in Twig isn't imported. The form shows its success message instead.

## After the import

### Check the forms

Do this for each form, under **Forms → Forms**.

1. Read the form's notes in the report again.
2. In **Fields**, check the fields and their choices. Add your conditions.
3. In **Settings → Data and privacy**, check **Keep answers for**.

   Quick Forms keeps submissions for 10 years at most (3650 days). Submissions older than the form's period are
   deleted, with their files, by the scheduled tasks. Imported submissions keep their old dates, so this applies to
   them too. If Formie kept a form's submissions for minutes or hours, the form gets 1 day. If `quick-forms/schedule`
   already runs from cron, pause it until you've checked this.
4. In **Notifications**, check the addresses, sender, subject and message of each one. Check the site's email
   settings too. See [notifications.md](notifications.md).
5. In **Settings → Spam protection**, check the settings. If you used a captcha before, add its keys in the plugin
   settings, under **Captchas and spam services**, then choose it as **Captcha** here. See [spam.md](spam.md).
6. In **Settings → After sending**, check the success message and where people go.

### Change your templates

Replace the other plugin's tag with `quickForms()`. Use the handle from the report, which may differ from the old
one. The form must be on.

Formie, before:

```twig
{{ craft.formie.renderForm('contactUs') }}
```

Freeform, before:

```twig
{{ freeform.form('contactUs').render() }}
```

Wheel Form, before:

```twig
{% set form = wheelform.form({ id: 1 }) %}
{{ form.open() }}
    {% for field in form.fields %}
        {{ field.render() }}
    {% endfor %}
{{ form.close() }}
```

Contact Form, before. This is a form you wrote yourself:

```twig
<form method="post">
    {{ csrfInput() }}
    {{ actionInput('contact-form/send') }}
    {# your fields and send button #}
</form>
```

After, for all of them. Replace the whole block with one line:

```twig
{{ quickForms('contactUs') }}
```

For themes, your own templates and other options, see [templates.md](templates.md) and
[developers.md](developers.md). Also look for the old plugin in your other templates and modules, for example
where you list submissions.

### Test each form

1. Open the page with the form, signed out.
2. Fill it in and send it. Wait a few seconds after the page loads, as a person would.
3. Check that you see the success message or the right page.
4. In the control panel, open **Forms → Submissions** and find your test. If it isn't there, look in **Forms → Spam
   folder**.
5. Check under **Forms → Emails** that the emails were sent, and that they arrived.
6. Delete your test submission.

### Uninstall the other plugin

Uninstalling removes the plugin's tables. What you haven't imported is then gone, unless you restore a backup.

1. Run the import once more, to bring the latest submissions.
2. Compare the number of submissions per form in the report with what you expect.
3. Back up the database again.
4. In Craft, go to **Settings → Plugins** and uninstall the old plugin.
5. Remove its package with Composer. Use the one you have:

   ```bash
   composer remove verbb/formie
   composer remove solspace/craft-freeform
   composer remove xpertbot/craft-wheelform
   composer remove craftcms/contact-form
   composer remove hybridinteractive/craft-contact-form-extensions
   ```

## Troubleshooting

### Notes in the report

| The note says | What it means | What to do |
|---|---|---|
| "isn’t imported; Quick Forms has its own" | A field wasn't imported, such as a captcha, password, payment or signature field | Add a Quick Forms field or setting if you need it |
| "is a text field now" | Quick Forms kept the answers as text | Check how the answers read. Change the form for new submissions if you like |
| "took its choices from elsewhere" | The field had no fixed choices | Make a choice field with the choices you want |
| "took a time too" | Only the date is kept | Add a text field if you need the time |
| "was turned off" | A Wheel Form field that was off | Nothing |
| "had HTML; it’s plain text now" | Formatting was removed | Check the text block |
| "Twig that Quick Forms shows as plain text" | The text has Twig no placeholder matches | Edit the text |
| "these references have no placeholder" | The reference is in square brackets now | Edit the notification |
| "the sender is the site’s now" | The sender came from an answer | Use reply-to for the visitor's address |
| "left out" an address or reply-to | It isn't an email address or an email field | Add the right address |
| "not imported, as it had no address to go to" | The notification is missing | Make it again |
| "chose its addresses by conditions" | The addresses may be missing | Add them |
| "only under conditions" | The form showed or sent things under conditions, which aren't imported | Add them as rules in the builder |
| "its template was the file" | The template file wasn't read | Write the message in the notification |
| "A form with the handle … is there already" | The new form got a number | Use the new handle in your template |
| "Its table of answers is missing" | A Freeform form has no submissions table, so none are imported | Restore the table, delete the imported form, and import it again |
| "Added the statuses" | New statuses were made | Check them under **Submission statuses** |
| "Statuses can’t be added here" | Admin changes are off | See [Statuses on a site with admin changes turned off](#statuses-on-a-site-with-admin-changes-turned-off) |
| "No volume for uploads is chosen" | Files weren't copied | See below |
| "A file of submission … isn’t copied" | The file is gone, or an upload check refused it | Keep the original file from the old volume if you need it |
| "Submission … isn’t imported" | That submission failed. The reason follows | Fix the cause and run the import again. It tries the failed ones again |

### Files were left out

A submission that was imported without its files is remembered, so a second run doesn't add them. Deleting the form
in Quick Forms doesn't change that. To get the files:

1. Restore the database backup you made before the import. This also removes everything else added to the site
   since then.
2. Choose a volume for uploads, or fix what the note says.
3. Import again.

This is why it pays to try the import on a copy of your site first. Choose the volume before you import.

### A form can't be imported

The report's note says why. A common cause is a file field with no volume for uploads. Fix it and import again.

### The import stopped

The screen shows "It stopped" with the error, and Craft's logs have more. Fix the cause and run the import again.
What was imported stays, and isn't imported twice.

### There's nothing to import

The other plugin's tables aren't in this database. Check that you're on the right environment, and that the plugin
is still installed. For Contact Form, you need the submissions table of Contact Form Extensions.

### The console says no form matched

`None of the forms named are there.` means no handle in `--forms` matched. Run `php craft quick-forms/import` to
see the handles.
