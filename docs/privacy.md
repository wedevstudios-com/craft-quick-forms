# Privacy and data

This page says what Quick Forms stores, how long it keeps it and where it sends it. What your law requires of you is
for you, as the site's owner, to decide.

## What's stored

For each submission:

- the answers, and uploaded files and signatures;
- the form and its version, the site, language, status and date;
- the path of the page it was sent from;
- the signed-in user, if there is one (not for [headless](headless.md) posts);
- a title for lists: the first email address, else a name or a line of text, never from an encrypted field;
- the URL parameters the form is set to keep (`utm_` ones and any you list);
- the IP address, only if you turn that on;
- for some forms: a quiz score, payment records, and a note that a visitor's browser said an AI agent sent it.

Added to it over time: notes, replies and an activity log, copies of the emails sent, and records of integration
calls.

Also stored, apart from submissions:

| Data | Kept until |
|---|---|
| Consent records | See [Consent](#consent) |
| Caught spam | 30 days by default. See [Spam protection](spam.md) |
| Answers saved to continue later | The link expires (30 days by default) or the form is sent |
| Unfinished answers, if the form keeps them | The form is sent, or they're as old as the form keeps answers, or the form's last day has passed |
| Uploads whose form wasn't sent | 24 hours by default (`pendingUploadHours`) |

With **Store answers** off (`storeData`), a form makes no submissions. It sends its notifications, and the email log
drops what they said. See [Notifications](notifications.md#the-email-log).

## IP addresses

IP addresses aren't stored by default. To keep them, turn on **Store IP addresses** in both places:

1. the Quick Forms settings (`storeIpAddresses`);
2. the form's settings, under **Data and privacy** (`storeIp`).

The rate limits count posts by a hash of the address in Craft's cache, for an hour. Captchas and spam services you
turn on can receive the address. Your web server's logs are outside the plugin.

## How long answers are kept

Each form has its own period, in its settings under **Data and privacy**:

- **Keep answers for** (`retentionDays`): 1 to 3650 days. New forms start with `defaultRetentionDays`, 365 unless you
  change it. Changing the default doesn't change existing forms.
- **Or keep them until** (`retentionUntil`): a date, for a form with an end. All its submissions are deleted the day
  after.

Older submissions are deleted for good, with their files, including ones in the trash. The scheduler does this, up
to 200 submissions a run. Without the scheduler nothing is deleted. Craft 6 runs it from Laravel's scheduler; on
Craft 5, add it to cron:

```bash
*/5 * * * * php craft quick-forms/schedule
```

To run only the deletion now:

```bash
php craft quick-forms/schedule/retention
```

**Quick Forms → Privacy** shows each form's period, its oldest submission, how many will be deleted at the next run
and when the last run was.

### Deleted user accounts

**Quick Forms → Privacy** also sets what happens to a user's submissions when their account is deleted
(`deletedUserSubmissions`): keep them without the link to the account (the default), or delete them.

## Encrypted fields

For sensitive answers, turn on **Encrypt in the database** in a field's **Checks** settings. The answer is encrypted
with AES-256-GCM, using a key that stays in an environment variable. A copy of the database alone can't be read.

### Set the key

```bash
php craft quick-forms/privacy/new-key
```

The command prints a new key to your terminal. Put it in your environment as `QF_ENCRYPTION_KEY`, and keep a copy
somewhere safe. Don't commit it. Without the key, encrypted answers can't be recovered.

A key must be at least 32 bytes; the `base64:` form the command makes is accepted. The settings `encryptionKey` and
`previousEncryptionKeys` name the variables (`$QF_ENCRYPTION_KEY` and `$QF_ENCRYPTION_KEY_PREVIOUS` by default).
They hold variable names, never keys.

Without a key, you can't save a form with an encrypted field. If the key goes missing later, those forms refuse
posts rather than store plain text.

### What is and isn't encrypted

Encrypted:

- the field's answers in submissions and caught spam;
- on a form with any encrypted field: its emails' subjects, messages, recipients and Reply-To, its integration
  calls' data, and reply notes.

Not covered:

- other fields, and the contents of uploaded files;
- what leaves your site. Emails, integrations and content spam services get the answer in plain text.

Encrypted answers can't be filtered or sorted in the list of submissions. Search by email address in the privacy
screen still finds them.

### Change the key

1. Move the current key to `QF_ENCRYPTION_KEY_PREVIOUS`. It can hold several, separated by commas.
2. Put a new key in `QF_ENCRYPTION_KEY`.
3. Run:

```bash
php craft quick-forms/privacy/rotate-key
```

4. When it says nothing is left with an earlier key, remove the previous key. If it reports values whose key isn't
   set, add that key and run it again.

## Finding, exporting and erasing a person's data

**Quick Forms → Privacy** searches by email address across every form. It needs **Search, export and erase personal
data**, under **Manage Quick Forms settings**. This gives access to every submission of every form.

It finds answers that are a whole email address, in any field, plus payments by the payer's address, emails by
recipient or Reply-To, and consent records. It doesn't find an address written inside a longer text, or a person you
only know by name or phone number. The address is posted, not put in the URL, and isn't kept. The log records that a
search, export or erase happened, and how much it found.

**Export everything (ZIP)** gives `person.json`, with submissions (encrypted answers read back), saved drafts, caught
spam, consent records, payments and emails, and a `files/` folder with uploads. It doesn't include notes.

**Erase** asks you to type the address again, then:

- deletes the person's submissions for good, with their files, notes, emails and log;
- deletes their saved drafts, caught spam and other emails to them;
- deletes every export of the forms concerned, as an earlier file could still hold them;
- takes the address off consent records and payments, which keep their wording, dates and amounts.

It can't be undone. It doesn't reach data already sent to other services, your database backups or your mailboxes.
Each form's **Integrations** tab says what went where.

### Requests from the people

Two starter forms help people ask you: **Data request (GDPR)** and **Complaint (UK)**, linked from the privacy screen.
To correct an answer, open the submission and choose **Change the answers**; some field types, such as files and
repeaters, can't be changed there.

## Consent

A **Consent** field has the text people agree to and a **Version of the notice**, such as `v3` or `2026-12`. When
someone ticks it, the plugin records the wording they saw, the version, the form and its version, the language, the
date and a hash of their email address. Change the version when you change what people agree to. A form with
**Store answers** off keeps nothing, so it keeps no record of consent either.

The records are in the privacy export. When the submission is deleted, the record stays with its wording and date,
without the link to the person once the scheduler has run.

## What goes to other services

Nothing goes to another service until you set it up, apart from your mail.

| Service | Receives | When |
|---|---|---|
| Your mail service | The emails | A notification or reply is sent |
| [Integrations](integrations.md) | The answers you map, or for some, such as webhooks without a mapping, every answer | A form that has one is sent |
| [Captchas and spam services](spam.md#what-they-receive) | The captcha's answer, or the post's text, email and IP address | A form that uses one is sent |
| [Payment providers](payments.md) | What's needed to take the payment | A form that takes payments |
| [AI](ai.md) | Answers from the fields on the form's list for AI | Screening or summaries, once AI is on |
| AI assistants on Craft's MCP server | Submissions' dates and statuses; answers only with `mcpAnswers` on | An assistant asks |

For AI, only the fields on a form's **Fields AI may read** list are sent. Encrypted fields, files, signatures and
payments never go, whatever the list says. Drafting and translating a form with AI sends your description, file or
the form's texts, not submissions. AI assistants never get encrypted fields.

The sender check looks up your domain's DNS records.

## Uploads

Files and drawn signatures go to the volume you choose in the settings (**Volume for uploads**, `uploadVolume`). It
must be a volume whose files have no public URLs; the settings refuse one that has them. Put its folder outside the
web root.

- Files are downloaded through the control panel, by people who may see the submission.
- Don't give anyone Craft's asset permissions for that volume.
- SVG images are refused unless `allowSvgUploads` is on.
- A ClamAV daemon can check each file (**Virus scanner**, `virusScanner`).
