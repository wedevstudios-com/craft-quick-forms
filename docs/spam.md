# Spam protection

Every new form is protected by checks that need no keys and send nothing off your site. You can add a captcha or a
content service if a form needs more.

## The built-in checks

| Check | What it does | Form setting | Default |
|---|---|---|---|
| Honeypot | A hidden field that only bots fill in | Honeypot | On |
| Time trap | A post sent sooner than this after the visitor started the form is spam. A signed stamp carries the start time, so it can't be made up or moved to another form | Time trap | 3 seconds |
| Single use | A stamp that was accepted once can't be used again, so the same post can't be sent twice | Always on | |
| Proof of work | The visitor's browser solves a small puzzle. They don't see it | Proof of work | On |
| Rate limit | Posts an hour from one IP address | Rate limit | 10 |
| Content rules | Blocked words, email addresses and domains, too many links, random letters | Content rules | On |

The script waits out the rest of the time trap before it sends, so a person whose browser fills the form in at once
isn't caught. A visitor whose stamp is older than a day is asked to reload the page.

Posts with validation errors don't count against the rate limit. Accepted and caught posts do. A visitor over the
limit is told to try again later. The plugin counts with a hash of the address, not the address.

Forms stay cacheable with these checks on. See [Caching](caching.md).

## Content rules

The lists are in the Quick Forms settings, under **Spam protection**. They apply to every form. Write one entry per
line.

| Setting | Matches |
|---|---|
| Blocked words (`blockedWords`) | Words and phrases in any answer, as whole words, in any case |
| Blocked email addresses (`blockedEmails`) | The exact address in an email field |
| Blocked domains (`blockedDomains`) | The domain, and its subdomains, in an email field, a website field or a link in an answer |
| Blocked IP addresses (`blockedIps`) | Addresses and ranges, such as `203.0.113.0/24` or `2001:db8::/32` |
| Most links in a post (`maxLinks`) | More links than this in all the answers. Default 3; 0 for no limit |
| Catch random letters (`detectGibberish`) | One-line text answers that look like random letters. Default on |

Blocked IP addresses are checked on every post, even for forms with **Content rules** off.

## Per-form settings

Open a form's settings and choose **Spam protection**. You need the **Change advanced form settings** permission.
Besides the checks above, a form has:

- **Accept posts from browsers without JavaScript** (`acceptWithoutScript`, off). A post sent without the script has
  no stamp. With this off, it goes to the spam folder. With it on, it skips the time trap and the proof of work.
- **What a caught visitor sees** (`spamResponse`). The usual success message (the default), so a bot can't tell it
  was caught, or your own message.
- **Message for caught visitors** (`spamMessage`), used with the second choice.
- **Captcha** and **Content check**, below.

## The spam folder

A caught post makes no submission, no email and no integration call. It goes to **Quick Forms → Spam**, which shows
what was sent and why it was caught.

- **Not spam** makes a submission from the post, as it was sent. The answers aren't checked again. The form's
  notifications and integrations go then, and approval steps start. Files sent with the post don't come back. On a
  payment form, nothing is sent, as the payment was never made. See [Payments](payments.md).
- **Delete** removes it.
- Posts are deleted after 30 days (`spamRetentionDays`, 1 to 365). The scheduler does this. See
  [Notifications](notifications.md#the-scheduler).

So that a flood stays small, a form's folder takes at most 20 posts an hour from one address and 300 an hour in all.
Caught posts past that are dropped. For a form with **Store answers** off, the folder keeps no answers.

You can also move submissions to the spam folder with the **Move to the spam folder** action. Their answers go to
the folder; the submissions, with their files, notes and history, are deleted for good.

### Permission

Seeing and working the spam folder takes **Review the spam folder** (`quick-forms:managespam`), which sits under
**View submissions**. **Move to the spam folder** also needs **Delete submissions**.

## Captchas and content services

These are optional. A service is called only when its keys are in the settings and a form chooses it.

| Captcha | Settings |
|---|---|
| Cloudflare Turnstile | `turnstileSiteKey`, `turnstileSecretKey` |
| Google reCAPTCHA v3 | `recaptchaSiteKey`, `recaptchaSecretKey`, `recaptchaMinScore` |
| hCaptcha | `hcaptchaSiteKey`, `hcaptchaSecretKey` |
| Friendly Captcha | `friendlyCaptchaSiteKey`, `friendlyCaptchaApiKey` |

| Content service | Setting |
|---|---|
| Akismet | `akismetApiKey` |
| CleanTalk | `cleantalkApiKey` |
| OOPSpam | `oopspamApiKey` |

Secret keys and API keys must be environment variables, so they stay out of project config. Site keys are public and
may be written out. Only admins can change keys.

```bash
# .env
TURNSTILE_SITE_KEY=""
TURNSTILE_SECRET_KEY=""
```

Enter `$TURNSTILE_SITE_KEY` and `$TURNSTILE_SECRET_KEY` in the settings, or set them in `config/quick-forms.php`
(`config/craft/quick-forms.php` on Craft 6):

```php
<?php

return [
    'turnstileSiteKey' => '$TURNSTILE_SITE_KEY',
    'turnstileSecretKey' => '$TURNSTILE_SECRET_KEY',
];
```

`recaptchaMinScore` is the lowest score that passes, from 0 to 1. The default is 0.5.

hCaptcha can ask people to solve picture puzzles, which some can't. See [Accessibility](accessibility.md).

### When they run

Captchas and services run last, after the other checks pass and the answers are valid. The content service isn't
asked when the captcha has already caught the post.

If a service can't be asked (a network error, an error on its side, a problem with your keys, reCAPTCHA over its
quota), it doesn't decide. The built-in checks still apply. A form whose captcha or service has no keys uses the
other checks only; the health check lists such forms. [Headless](headless.md) posts that send a captcha in place of a
start token are different: there the captcha has to answer yes.

A post that arrives without the captcha's answer is caught.

### When captchas load

A captcha's script loads when the visitor first moves into the form, not with the page.

To load it only after consent, turn on **Load captchas only after consent** (`captchaAfterConsent`). Then call this
from your cookie banner once the visitor agrees:

```js
window.QuickForms.consent();
```

Until you do, nothing loads from the captcha service, and a form with a captcha isn't sent. The visitor is told why.

### What they receive

| Service | Receives |
|---|---|
| Turnstile, reCAPTCHA, hCaptcha | The widget's answer and the visitor's IP address |
| Friendly Captcha | The widget's answer |
| Akismet | Text and paragraph answers, name, email address, IP address, browser name and the site's address |
| CleanTalk | Text and paragraph answers, name, email address and IP address |
| OOPSpam | Text and paragraph answers, email address and IP address |

Answers from fields set to **Encrypt in the database** are never sent, nor is an email address or name from one. The
others are: don't use a content service on a form whose answers must not leave your site. See [Privacy](privacy.md).

## AI screening

If an admin has turned AI on, a form can also ask AI whether a post is spam. In the form's settings, choose **AI**,
pick the **Fields AI may read** and turn on **Screen posts for spam**.

- It runs after the other checks pass.
- Only the listed fields are sent. Encrypted fields, files, signatures and payments never are.
- If AI can't answer within 15 seconds, or the site has used its monthly limit, the post goes through.
- Changes a visitor makes to answers they sent before aren't screened.

See [AI](ai.md) for setup and limits.

## Your own checks

A module or plugin can add or remove reasons with the `Spam::EVENT_CHECK` event. It runs on posts that have valid
answers. See [Developers](developers.md).
