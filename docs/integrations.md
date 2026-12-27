# Integrations and webhooks

An integration sends a form's answers somewhere besides the submissions inbox: a webhook, a CRM, a mailing list, a
sheet, a chat, or an entry or user on your own site. Each uses your own account and keys. A form can have 20
integrations at most.

To send emails, see [notifications.md](notifications.md) instead.

## Adding an integration

Open the form in the builder, go to the **Integrations** tab and choose **Add an integration**. Then:

1. Fill in the connection.
2. Map the answers to the service's fields.
3. Choose when to send.
4. Save the form.

You need the "Edit forms" and "Change advanced form settings" permissions, because an integration decides where
answers go. Only admins can add, change or remove the two that create things on your site: **Create an entry** and
**Register a user**.

## Keys and secrets

A secret is always the name of an environment variable, such as `$HUBSPOT_TOKEN`. You can't type the secret itself
into the form. The form, its export, its versions and project config only hold the name.

```bash
# .env
HUBSPOT_TOKEN="your-token"
```

The variable is read when a call is made. If a required one isn't set, the call fails without contacting the
service, and the integration shows as failing.

Secrets and access tokens are replaced with `[secret]` in call results, errors and log lines. Access tokens that a
service gives out are cached encrypted.

## Mapping fields

Each line of the mapping names a field at the service and what fills it. What fills it is fixed text,
placeholders such as `{field:email}`, or both. `{allAnswers}` puts in every answer. An integration can map 100
fields at most.

- Some fields are required by the service, such as the email address for a mailing list.
- Most services also take names you type in, such as a CRM's custom properties.
- Slack and Teams take one message instead of fields.
- Webhooks send every answer when you map nothing. So does Google Sheets.

## Conditions

An integration is sent **Every time the form is sent**, or **Only when…** its conditions hold, for example when a
consent box is ticked. Conditions work like the ones that show and hide fields. They look at other fields' answers.

Nothing is sent for posts caught as spam. If you mark one as not spam, it's sent then. On a form that takes a
payment, integrations wait until the payment is confirmed (see [payments.md](payments.md)).

## Where the data goes

The builder shows one sentence under each integration that says what is sent, to which host, and when. It's built
from the mapping and the conditions, so it stays up to date. For example:

> Email, First name and Last name go to api.hubapi.com (HubSpot, United States or the EU, by account) when “Keep me
> informed” is ticked. Failed calls are tried again for 3 days.

Uploaded files are never sent: a webhook or `{allAnswers}` gets their names only. Encrypted fields are different:
if you map them, or send every answer, their values go to the service. See [privacy.md](privacy.md).

## Webhooks and automation

### Webhook

Posts a signed JSON `form.submitted` event to your address, following the
[Standard Webhooks](https://www.standardwebhooks.com/) specification.

- **Address**: an `https://` URL, or an environment variable that holds one.
- **Signing secret**: optional. A secret starting with `whsec_`, in an environment variable.

```json
{
  "type": "form.submitted",
  "timestamp": "2026-01-01T12:00:00+00:00",
  "data": {
    "form": { "uid": "…", "handle": "contact", "name": "Contact" },
    "submission": { "id": 1, "uid": "…", "dateCreated": "…", "url": "…" },
    "site": { "id": 1, "handle": "default", "name": "My site", "language": "en" },
    "answers": { "email": "ada@example.com" }
  }
}
```

`answers` holds every answer by field handle, or only your mapped lines when you map some. `submission` is null when
the form keeps no answers.

Each call has a `webhook-id` and a `webhook-timestamp` header. With a secret it also has `webhook-signature`: `v1,`
followed by the base64 HMAC-SHA256 of `id.timestamp.body`. The ID stays the same when a call is tried again, so
your receiver can ignore a repeat. **Send again** makes a new call with a new ID.

If your receiver answers `410 Gone`, the integration stops until you turn it on again on the integration status
screen.

### Zapier, Make and n8n

These are the signed webhook with a preset for each service.

| Service | What to paste as the address |
|---|---|
| Zapier | A "Catch Hook" URL on `hooks.zapier.com` |
| Make | A "Custom webhook" URL on one of Make's zones, such as `hook.eu1.make.com` |
| n8n | The URL of a "Webhook" node, on n8n's cloud or your own server |

## This site

Both are for admins only, and both run in the background like any other integration.

### Create an entry

Saves an entry in the section and entry type you choose. Map **Title** (required), **Slug** (optional) and custom
fields by their handles. New entries are disabled unless you turn on **Enable the new entries**.

### Register a user

Creates a pending user in the user groups you choose. Map **Email** (required), **Username**, **First name**,
**Last name** and custom user fields by their handles. Without a username, the email address is used. **Send
Craft's activation email** is on by default.

The new user is never an admin and never gets a password from the form. If the address already has an account,
nothing is changed.

## CRM

| Service | What it does | Connection |
|---|---|---|
| HubSpot | Creates or updates a contact, matched by email | **Access token**: a service key or private app token with the `crm.objects.contacts.write` scope |
| Salesforce | Creates a lead or a contact | **My Domain** (such as `acme.my.salesforce.com`), and the **Consumer key** and **Consumer secret** of your own External Client App with the client credentials flow |
| Pipedrive | Finds or creates a person by email and, if you leave it on, adds a lead | **API token** |
| Zoho CRM | Creates or updates a lead or a contact, matched by email | **Data centre**, and the **Client ID**, **Client secret** and **Refresh token** of a Self Client with the `ZohoCRM.modules.ALL` scope |
| Dynamics 365 | Creates a lead or a contact | **Environment** (such as `acme.crm4.dynamics.com`), **Tenant ID**, and the **Application (client) ID** and **Client secret** of an app in your Entra tenant, with an application user in the environment |

Pipedrive takes only Name, Email, Phone and Lead title. The others also take field names you type in.

## Email marketing

All of these need an email address mapped.

| Service | What it does | Connection |
|---|---|---|
| Mailchimp | Adds or updates an audience member, and tags them. Double opt-in is on by default | **API key**, **Audience ID**, optional **Tags** |
| Brevo | Creates or updates a contact, with attributes, on lists | **API key**, optional **List IDs** |
| ActiveCampaign | Creates or updates a contact and can subscribe them to a list. Custom fields go by their IDs | **API address** (such as `acme.api-us1.com`), **API key**, optional **List ID** |
| Klaviyo | Creates or updates a profile and can add it to a list | **Private API key** with the profiles, lists and subscriptions write scopes, optional **List ID** |
| Campaign Monitor | Adds or updates a subscriber. Custom fields go by their keys | **API key**, **List ID**, **Consent to track** |
| Constant Contact | Creates or updates a contact on lists. Custom fields go by their IDs | **API key (client ID)**, **Refresh token**, **List IDs** |
| MailerLite | Creates or updates a subscriber, with fields, in groups | **API token**, optional **Group IDs**, and whether new subscribers are unconfirmed (the default) or active |
| Kit | Creates or updates a subscriber and can add them to a Kit form or tag | **API key (v4)**, optional **Kit form ID** and **Tag ID** |

Check two things before you turn these on:

- Campaign Monitor leaves people who unsubscribed as they are, unless you turn on **Subscribe again people who
  unsubscribed**. Then add a consent field and a condition on it, as for Klaviyo.
- Klaviyo's **Subscribe them to email marketing** setting needs a list. The plugin doesn't check for consent itself,
  so add a consent field and a condition on it.

### Connecting Constant Contact

Constant Contact gives a refresh token only through a browser sign-in (OAuth with PKCE, so there's no client
secret). An admin does this once:

1. Create an app in Constant Contact's developer portal, set to "Authorization Code Flow and Implicit Flow", with
   PKCE and long-lived refresh tokens.
2. Put the app's API key in an environment variable, such as `CONSTANT_CONTACT_CLIENT_ID`.
3. In the control panel, open the **Integrations** screen and choose **Connect Constant Contact**. Add the redirect
   address shown there to your app.
4. Copy the refresh token into your environment, such as `CONSTANT_CONTACT_REFRESH_TOKEN`. It's shown once and
   isn't saved.

If calls start failing with `invalid_grant`, connect again.

## Sheets, databases and chat

| Service | What it does | Connection |
|---|---|---|
| Google Sheets | Adds a row | **Service account key** (the JSON key, or the same in base64), **Spreadsheet ID**, **Sheet** (`Sheet1` by default). Share the sheet with the service account's address as an editor |
| Airtable | Adds a record, by field names | **Personal access token** with the `data.records:write` scope, **Base ID**, **Table** |
| Notion | Adds a page to a database, by property names | **Integration secret** of an internal integration, **Database ID**. Share the database with the integration |
| Slack | Posts a message to a channel | **Webhook address** of an incoming webhook, in an environment variable |
| Microsoft Teams | Posts a message to a channel | **Workflow address** of a "Post to a channel when a webhook request is received" workflow, in an environment variable |

Google Sheets writes the columns in the order of your mapping lines. With no mapping, it writes the date sent and
then every answer. Values go in as text, so an answer is never read as a formula.

Slack and Teams addresses work like passwords, which is why they must be environment variables. Answers are escaped,
so a visitor can't mention a channel or slip in a disguised link.

## Deliveries, retries and the log

Sending a form never waits for an integration. Each one that applies becomes a delivery, sent by a job in Craft's
queue. A slow or failing service doesn't affect the visitor.

A call that works is **Done**. What happens otherwise:

| Answer | What happens |
|---|---|
| No answer, or `408`, `425`, `429` or `5xx` | Tried again: after 1, 5 and 15 minutes, then 1, 3, 6 and 12 hours, then twice more, a day apart. 10 attempts, about three days |
| `410` | The integration stops until you turn it on again |
| Any other error | Fails at once |

The plugin waits up to 15 seconds for an answer and doesn't follow redirects. A retry carries on from the step it
reached, so a contact that was already created isn't created twice.

The **Integrations** screen in the control panel shows how each form's integrations are doing, their calls, and each
service's API version. The builder's Integrations tab shows recent calls too.

- Seeing calls takes "View submissions", because a call holds answers.
- **Try now** and **Send again** take "Edit submissions, notes and statuses".
- **Turn on again**, for a stopped integration, takes "Edit forms" and "Change advanced form settings".

Finished calls are deleted after 30 days. For a form that keeps no answers, what a call carried is cleared as soon
as the call finishes, so it can't be sent again.

On Craft 5, run the scheduler from cron so lost jobs are queued again (see [install.md](install.md)). You can also
run `php craft quick-forms/schedule/deliveries`.

## Private network addresses

Integrations only call `https://` addresses on the public internet. An address is refused if any IP its name
resolves to is private, loopback, link-local or otherwise reserved. The connection is then held to the address that
was checked.

If your n8n or other receiver is inside your own network, allow it in the config file. There's no setting for this
in the control panel.

```php
// config/quick-forms.php (config/craft/quick-forms.php on Craft 6)
return [
    'allowPrivateWebhooks' => true,
];
```

This also allows plain `http://`. It applies only to the webhook integrations (Webhook, Zapier, Make and n8n), not to
the other services.

## Your own integration

A module or plugin can add a service by registering a class that extends `integrations\Provider`. See
[Your own integration](developers.md#your-own-integration) in developers.md.
