# Payments

A form can take a payment when it's sent. The visitor pays on the provider's own page, with your own account. There
are four providers: Stripe, PayPal, Mollie and Square.

No provider script runs on your pages, and card details never reach your site.

For selling Craft Commerce products from a form, see [Add to cart](#add-to-cart-craft-commerce).

## Setting up a provider

Only admins can change payment providers, in an environment where admin changes are allowed. Go to **Quick Forms →
Settings**, choose **Payment providers**, turn a provider on and fill in its settings.

Secrets are environment variables. Type the variable's name, not the value.

```bash
# .env
STRIPE_SECRET_KEY="your-key"
STRIPE_WEBHOOK_SECRET="your-signing-secret"
```

| Provider | Settings | Webhook events to choose | Payments that repeat |
|---|---|---|---|
| Stripe | **Secret key**, **Webhook signing secret** | `checkout.session`, `charge.refunded` and `customer.subscription` events | Yes |
| PayPal | **Client ID**, **Secret**, **Webhook ID**, **Sandbox** | Order and capture events | No |
| Mollie | **API key**, **Event webhook signing secret** (optional) | None to add | No |
| Square | **Access token**, **Location ID**, **Webhook signature key**, **Sandbox**, **Notification URL as registered** (optional) | Payment and refund events | No |

A restricted Stripe key needs write access to Checkout Sessions, and read access to Subscriptions for forms that
take them.

The screen says whether each provider is ready, or whether settings or environment variables are missing.

### Webhook URLs

The screen shows a **Webhook URL** for each provider. Add it in the provider's dashboard, so a payment is confirmed
even when the visitor doesn't come back to your site.

- Mollie is told the URL with each payment. You don't need to add it. It isn't sent for a local site that Mollie
  can't reach.
- Square signs the URL with each notification. If the URL you registered differs from the one shown, behind a proxy
  for example, put the registered one in **Notification URL as registered**.

Each notification is checked (by its signature, or by asking the provider) before it's used. Mollie's classic
notifications aren't signed: they only make your site ask Mollie about the payment.

## Test mode

The plugin has no test switch of its own. What's charged depends on the keys you use.

| Provider | To test |
|---|---|
| Stripe | Use a test key (`sk_test_…`) |
| Mollie | Use a test key (`test_…`) |
| PayPal | Turn on **Sandbox** and use a sandbox app's credentials |
| Square | Turn on **Sandbox** and use sandbox credentials |

Use separate environment variables, or separate values, for development and production.

## The payment field

Add a **Payment** field to the form. A form can have one, outside groups, repeaters and tables. Adding or changing it
takes the "Change advanced form settings" permission.

The field's settings are the provider, the currency, the amount, how often it repeats, a description (which can use
placeholders) and the payer's email field. The email field can't be encrypted.

Not every provider takes every currency. The builder refuses one that the provider doesn't take. With Square, use the
currency of the location in the provider settings.

### How the amount is worked out

The amount is either:

- **fixed**, such as `25` or `19.99`; or
- **from a field**: a number, a dropdown, radio buttons or a calculation.

It's always worked out on the server, from the form and the answers it accepted. An amount sent by the browser is
never used.

- For a dropdown or radio buttons, each choice's value is what it costs, such as `25`. The answer must be one of the
  choices.
- A calculation is worked out again on the server.
- A hidden field can't give the amount, and neither can a calculation that reads a hidden field. A visitor can change
  what a hidden field holds.

When the amount comes from a field, you can set a lowest and a highest amount, for example for a donation. There's no charge when the payment field is
hidden by a condition, when the amount field is empty, or when it comes to zero and there's no lowest amount.

### Payments that repeat

With Stripe, a payment can repeat every week, month or year. Stripe runs the subscription. The submission shows the
first payment and the subscription's status. Later renewal charges aren't recorded in Quick Forms, and you cancel a
subscription in Stripe.

## Rules for forms that take payments

To protect against card testing (trying stolen cards on your form), a payment form must:

- keep its submissions;
- keep the honeypot and the proof of work on;
- wait at least one second before it can be sent;
- take at most 20 posts an hour from one connection;
- not accept posts without the script.

It also **can't let people change their answers**, because the amount was worked out from them.

The builder refuses to save a form that breaks one of these. Two more limits are on the payments settings screen:
payments started from one connection (5 an hour by default) and payment pages opened for one form (100 an hour by
default). One payment can be started 5 times at most. See also [spam.md](spam.md).

## What visitors see

1. The form shows the amount, or which field it comes from, and says they'll pay on the provider's page once they
   send the form.
2. They send the form. Their answers are saved first.
3. They're sent to the provider's page.
4. When they come back, the site asks the provider how it went. A paid form shows its success message or goes to its
   redirect. Otherwise they're sent back to the page the form was on, which says whether the payment is waiting,
   failed or was cancelled.

Where it can still be paid, the form offers a link to try again. The links a visitor gets work for a week. A page
that shows how a payment went isn't cached (see [caching.md](caching.md)).

## Payment states

| State | Meaning |
|---|---|
| Not started | The answers are saved, and no payment page is open yet |
| Waiting for payment | The visitor was sent to the provider, which hasn't confirmed yet |
| Paid | The provider says the money was taken, for at least the right amount in the right currency |
| Payment failed | The provider says it didn't go through |
| Payment cancelled | The payment was cancelled, or its page was left for more than 72 hours without paying |
| Refunded | All of it was refunded |

**Notifications and integrations go only once the payment is paid.** They then go once. A post on a payment form
that was caught as spam never got to pay: marked **Not spam**, it becomes a submission whose payment is "Not
started", and its notifications and integrations aren't sent.

Only what the provider says when asked changes a state. A notification that arrives twice, late or out of order
changes nothing on its own, and a paid payment never goes back to failed.

The provider is asked when a notification comes, when the visitor comes back, and every five minutes by the
scheduler, for waiting payments from the last 30 days. On Craft 5, run the scheduler from cron
(see [install.md](install.md)):

```bash
php craft quick-forms/schedule/payments
```

A submission's page shows the payment's state, amount, provider, reference and any problem, with a **Check with
{provider}** button where it applies. The state and amount are also in the submissions index and in exports.
Messages and notifications can use `{payment.amount}`, `{payment.status}`, `{payment.provider}` and
`{payment.reference}`.

To run your own code when a payment is paid, listen for `Payments::EVENT_AFTER_PAID`
(see [developers.md](developers.md)).

## Refunds

Make refunds in the provider's dashboard. There's no refund button in Quick Forms. The submission shows the amount
refunded, and the state changes to **Refunded** once all of it is refunded.

## Add to cart (Craft Commerce)

The **Add to cart** field puts a Craft Commerce product in the visitor's cart when the form is sent. It's offered
only when Commerce is installed and enabled. Commerce has no Craft 6 release yet, so this is for Craft 5.

This isn't a Payment field. Commerce handles the price, the stock and the checkout.

Field settings:

- the product type to offer, or all of them;
- a placeholder;
- whether to ask how many, and the most (10 by default, 99 at most).

Visitors choose from variants that are on sale now: the product is live, and the variant is enabled, available and
has a price. A post that names anything else is refused.

When the form is sent:

- the chosen variant goes into the visitor's cart;
- the other answers become the line item's options, and the form's name its note. Files, signatures, consent, hidden
  and encrypted fields are left out;
- the submission keeps the order's number and links to the order.

If Commerce doesn't take the product (out of stock, say), the submission is still kept and the failure is written to
Craft's log. Link visitors to your cart page with the form's redirect. See [templates.md](templates.md) for showing
forms.
