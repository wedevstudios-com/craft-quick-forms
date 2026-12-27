# Notifications and email

A notification is an email a form sends when someone submits it: to your team, or to the person who filled it in.
A form can have up to 20.

## Adding a notification

Open the form and choose the **Notifications** tab. Choose **Add notification**, set who gets it and what it says,
then save. Each notification has a name, an **On** switch, recipients, a sender, a subject, a message, a layout,
attachments and a condition.

Changing who gets emails, the sender or the attachments, or adding or removing a notification, needs **Change
advanced form settings**. This stops someone who may edit a form, but not see submissions, from sending the answers
to themselves.

Posts caught as spam send nothing. If you mark one as not spam, its emails go then. See [Spam protection](spam.md).
For a form that takes a payment, the emails of a submission with a waiting payment go once the provider confirms it.
See [Payments](payments.md).

## Recipients

**Send to** takes up to 20 entries, separated by commas, semicolons or spaces:

- an address, such as `team@example.com`;
- an environment variable, such as `$TEAM_EMAIL`, which may hold several addresses;
- the answer to an email field, such as `{field:email}`.

**Also send it to people chosen by an answer** adds recipients by the answer to a dropdown or radio buttons field:
for each choice, give addresses or environment variables. A "Department" field can send sales questions to one team
and support questions to another.

**Reply-To** takes one address, environment variable or email field.

To send a notification only sometimes, choose **Only when…** under **When it's sent** and set conditions on other
fields' answers.

A visitor's address only goes in To or Reply-To. So that a form can't flood someone's inbox:

| Setting | Limit | Default |
|---|---|---|
| Emails to one visitor's address (`confirmationsPerAddress`) | An hour, to one address | 3 |
| Emails to visitors from one connection (`confirmationsPerIp`) | An hour, from one IP address | 10 |

Your team's copy still goes, and the email log says who was left out.

## The sender

Email goes through the mailer in Craft's email settings (**Settings → Email**), from the sender set there. A
notification can have its own **From name** and **From address**.

- The From address is always yours. It can't be a placeholder. To answer the visitor, put their email field in
  **Reply-To**.
- Only admins can put an environment variable or alias in a notification's From name or From address, because the
  value shows in previews and emails.

Use a From address at a domain your mail service is allowed to send for. See [Deliverability](#deliverability).

## Subject and message

Subjects and messages use placeholders, not Twig. An answer is never read as formatting, a link or another
placeholder.

The message has a little formatting:

```markdown
**Bold**, _italic_ and [a link](https://example.com).

- A list line
- Another one

{allAnswers}
```

A blank line starts a new paragraph. Links must be `http`, `https` or `mailto` addresses. The email goes out with an
HTML part and a plain text part.

Subjects and messages can be translated on the form's **Translations** screen. Each email goes out in the language
of the site the form was sent from.

### Placeholders

| Placeholder | Becomes |
|---|---|
| `{field:handle}` | The answer to the field with that handle |
| `{allAnswers}` | Every answered field, as a table in HTML and lines in text. Messages only |
| `{form.name}`, `{form.handle}` | The form's name and handle |
| `{site.name}`, `{site.url}` | The name and address of the site the form was sent from |
| `{submission.id}`, `{submission.uid}` | The submission's number and unique ID |
| `{submission.date}` | When the form was sent |
| `{submission.url}` | The submission in the control panel |
| `{submission.editUrl}` | A link to change the answers |
| `{submission.score}`, `{submission.maxScore}` | For quizzes: the score, and the most that could be scored |
| `{payment.amount}`, `{payment.status}` | The amount, and whether it's paid |
| `{payment.provider}`, `{payment.reference}` | The payment provider, and its ID of the payment |

A field without an answer becomes nothing. The builder refuses a placeholder that doesn't exist.

`{allAnswers}` and `{field:handle}` include answers from encrypted fields, in plain text. Don't put them in an email
if the answer shouldn't travel by email.

## Email layouts

A layout is a template of your site that wraps the message, for example to add a logo. Add one under **Quick Forms →
Settings → Email layouts** with a name, a handle and a template path, such as `_emails/form.twig`, then choose it in a
notification.

Layouts are kept in project config (`quickForms.emailLayouts`). The template file isn't, so deploy it with your
code. Layouts are rendered in Craft's Twig sandbox and get `subject`, `body` (the message as HTML), `formName`,
`siteName`, `siteUrl` and `language`.

```twig
<!doctype html>
<html lang="{{ language }}">
<head>
  <meta charset="utf-8">
  <title>{{ subject }}</title>
</head>
<body>
  {{ body }}
  <p><a href="{{ siteUrl }}">{{ siteName }}</a></p>
</body>
</html>
```

A notification without a layout uses the plugin's own. So does one whose layout or template is missing, with a
warning in the log. The health check lists layouts whose templates are missing.

## Attachments

A notification can attach **A PDF of the answers** and the **Uploaded files**. One email takes at most
`attachmentLimit` megabytes in all (default 10). Files past that are left out, and the email log names them. A form
with **Store answers** off can't attach anything.

A form's PDFs use the template in its **PDF template** setting, or the plugin's own.

## Previews and tests

**Preview** shows the email with the latest submission's answers, if you may see submissions, or made-up ones.
**Send a test to me** sends it to your own account's address, up to 10 an hour, without attachments.

## The email log

**Quick Forms → Emails** lists every email with its status (Waiting, Sending, Sent, Failed, Not sent). Open one to see
its recipients, its message and what went wrong. It takes **View submissions**, and you only see emails of
submissions you may see.

Emails are sent by queue jobs, so Craft's queue has to run.

- An email the mail server refuses is tried three times in all, 5 and then 10 minutes apart, then marked failed.
- An email whose job was lost is queued again.
- An email that stopped while it was being sent is marked failed and not sent again by itself, since it may have
  gone.
- **Send again** queues a copy as it was. It needs **Edit submissions, notes and statuses**.

Emails of a submission are deleted with it. Tests and alerts are deleted after 30 days. For a form with **Store
answers** off, the subject, message, Reply-To and visitors' addresses are cleared once the email has gone or failed,
and it can't be sent again.

To hear about failures, set **Who gets alerts** (`alertRecipients`) in the settings. **Send a daily digest**
(`sendDigest`) adds a morning summary of submissions, spam, failed emails and quiet forms.

## The scheduler

Retries of lost emails, the digest and clean-up run every five minutes. Craft 6 runs them from Laravel's scheduler,
which needs `php artisan schedule:run` in cron. On Craft 5, add this to cron:

```bash
*/5 * * * * php craft quick-forms/schedule
```

## Replying from a submission

When a submission has an email field with a valid address, its screen has **Reply to**. Write a subject and message,
with the same formatting and placeholders as notifications. The reply goes from the site's sender, with your
account's address as Reply-To, and is kept with the submission. It needs **Edit submissions, notes and statuses**. A
user can send 20 replies an hour.

## Links to change answers

Turn on **Let people change their answers** in the form's settings, under **Inbox**, and set **Days the link works**
(1 to 90, default 7). Then put the link in the email to the person who sent the form:

```markdown
[Change your answers]({submission.editUrl})
```

The link opens the page the form was sent from, with a signed `#qf-edit=` part after the address, so it doesn't reach
server logs. That page has to show the same form and run its script.

- Anyone with the link can change the answers, so don't put it in emails to other people. The email log and previews
  hide the signed part.
- Files, signatures and products keep what was first sent.
- Forms that take a payment, or keep no answers, can't be changed this way.

## Deliverability

Mail servers decide whether to accept your email by checking your domain's DNS records.

- **SPF** lists the servers that may send mail for your domain. Have exactly one SPF record, include your mail
  service in it, and don't end it with `+all`.
- **DKIM** signs each email with a key whose public half is in your DNS. Turn it on in your mail service and add the
  record it gives you.
- **DMARC** tells servers what to do with mail that fails those checks, and where to send reports. A starting record
  at `_dmarc.example.com`:

```text
v=DMARC1; p=none; rua=mailto:dmarc@example.com
```

With `p=none` you only get reports. Once your real mail passes, move to `quarantine` or `reject`.

### Use a mail service

Don't send through the web server's own mail command. In **Settings → Email**, choose SMTP, or a transport added by
your mail service's plugin that sends through its API. On Craft 6, the plugin sends through the mailer the site has
chosen. Then use a From address at a domain you've verified with that service.

### The sender check

The Notifications tab checks the sender's domain and gives a verdict:

| Verdict | Means |
|---|---|
| Good | One SPF record without `+all`, a DMARC record whose policy isn't `none`, and a DKIM key |
| Fair | SPF and DMARC, but no DKIM key found or a `none` policy |
| Poor | No usable SPF record, or no DMARC record |

It reads DNS records only; it doesn't send a test email. Results are kept for an hour. DKIM keys sit under a
selector that only your service knows. The check tries common ones; if yours is different, add it to **DKIM
selectors** (`dkimSelectors`), separated by commas. Not finding a key isn't proof there is none.

### The health check

```bash
php craft quick-forms/health/check
```

It exits with an error when something needs attention. It checks the database tables, the scheduler, the site
sender's domain, the upload volume, the encryption key, captcha and spam service keys, payment providers,
integration settings, that live forms render and that email layout templates exist. It also lists open alerts, such
as emails or integration calls that fail and forms that have gone quiet.

The sender check there is for the site's sender, not a notification's own From address.
