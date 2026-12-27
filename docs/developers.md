# Extending Quick Forms

This page is for developers who write modules or plugins around Quick Forms. It covers the events you can
listen for, the Twig API, the console commands and how Quick Forms works with Blitz. Headless sites are
covered in [headless.md](headless.md).

The classes named here are in the `wedevstudios\quickforms` namespace. The plugin's services are reached
through `Plugin::getInstance()`, for example `Plugin::getInstance()->getSubmit()`.

## Events

Listen with Yii's class-level events, for example in a module's `init()`:

```php
use wedevstudios\quickforms\events\ValidateEvent;
use wedevstudios\quickforms\services\Submit;
use yii\base\Event;

Event::on(Submit::class, Submit::EVENT_VALIDATE, function(ValidateEvent $event) {
    if ($event->form->handle === 'contact' && str_ends_with((string)$event->value('email'), '@example.com')) {
        $event->addError('email', Craft::t('site', 'Use your work address.'));
    }
});
```

Answers are keyed by field UID in `values`. To read an answer by the field's handle, use `$event->value('handle')`
where the event offers it. You can also look the field up with `Plugin::getInstance()->getDocuments()->fieldByHandle($document, 'handle')`.

| Class and constant | Event | When | What you can change |
|---|---|---|---|
| `services\Submit::EVENT_VALIDATE` | `events\ValidateEvent` | After a post's rules and validation, before the spam checks that ask a service. Only when the whole form is sent: steps between the pages of a multi-page form don't fire it | Add errors by field handle with `addError()`. They show beside the field, as the built-in ones do. A field that's hidden by a rule can't get an error |
| `services\Spam::EVENT_CHECK` | `events\SpamCheckEvent` | After the built-in spam checks on valid answers | Add to `reasons` to send the post to the spam folder, or empty `reasons` to let it through |
| `services\Submit::EVENT_AFTER_SUBMIT` | `events\SubmitEvent` | A post the form accepted: after it's kept, and before its payment, emails and integrations. Spam doesn't fire it | Nothing; `submission` is null when the form keeps no answers |
| `services\Payments::EVENT_AFTER_PAID` | `events\PaymentEvent` | Once, when the payment provider says a payment is paid, before the form's emails and integrations | Nothing |
| `services\Notifications::EVENT_BEFORE_NOTIFY` | `events\NotifyEvent` | A notification's email is put together, before it's queued | Change `email` (its `recipients`, `replyTo`, `fromName`, `fromEmail`, `subject`, `html` and `text`), or set `isValid` to false to send nothing. Recipients that aren't valid addresses are dropped. The email log keeps the email as the event leaves it |
| `services\Renderer::EVENT_BEFORE_RENDER` | `events\RenderEvent` | Before a form is drawn on a page | Change `options` as `quickForms()` takes them |
| `services\Forms::EVENT_AFTER_SAVE_FORM` | `events\FormEvent` | After a form is saved, from any source: the builder, the console, an import or a restore | Nothing; `isNew` says whether it was just made |
| `services\Forms::EVENT_AFTER_DELETE_FORM` | `events\FormEvent` | After a form is moved to the trash | Nothing |
| `services\FieldTypes::EVENT_REGISTER_FIELD_TYPES` | `events\RegisterFieldTypesEvent` | When the field types are listed | Add classes that extend `fields\FieldType` to `types` |
| `services\Integrations::EVENT_REGISTER_INTEGRATIONS` | `events\RegisterIntegrationsEvent` | When the integrations are listed | Add classes that extend `integrations\Provider` to `types`. A handle that's already taken is ignored |
| `services\Importers::EVENT_REGISTER_IMPORTERS` | `events\RegisterImportersEvent` | When the importers are listed | Add classes that extend `importers\Importer` to `importers` |

Submissions are Craft elements (`elements\Submission`), so Craft's own element events fire for them too.

### Your own field type

A field type extends `fields\FieldType`. Its static methods describe it:

- `type()`, `displayName()` and `group()`;
- `hasValue()`;
- `valueKind()`: one of `text`, `number`, `date`, `choice`, `list`, `bool` or `none`. It decides what conditions can ask of the field; `none` keeps the field out of conditions;
- `settings()` with `validateSettings()`;
- `inputTemplate()`: the template in `_quick-forms/inputs/` that draws it.

The instance methods work on the answer: `normalizeValue()`, `checkValue()` (what's wrong with an answer that
isn't empty; the required check comes first), `valueAsText()` and `logicValue()`. Look at the built-in types in `src/fields/` for examples.

### Your own integration

An integration extends `integrations\Provider` and has `handle()`, `name()`, `group()` and `send(Call $call)`.

- `send()` returns an `integrations\Outcome`: `Outcome::ok()`, `Outcome::fail()`, or `new Outcome(Outcome::RETRY, …)`
  to try again later, or `Outcome::STOP` when the receiver is gone. A network error that's thrown is tried again.
- Settings come from `settings()`, and secrets are read from environment variables.
- Deliveries run in the queue and are tried again with a backoff. The plugin keeps a log of each one, which the
  integration status screen shows.

## Twig

| | What it gives |
|---|---|
| `quickForms('handle', options)` | The form, ready to print. Options: `theme` (`plain`, `tailwind` or `bootstrap`), `classes` (class names by part), `templates` (a folder of your own form templates), `includeCss` and `includeJs` |
| `craft.quickForms.render('handle', options)` | The same as `quickForms()` |
| `craft.quickForms.form('handle')` | The form, if it's on: its `id`, `uid`, `handle`, `name` and `groupName`. Otherwise null |
| `craft.quickForms.forms()` | The forms that are on |
| `craft.quickForms.publicSubmissions('handle', {limit, offset})` | Submissions the form lets the site show. A submission shows only when it has a public status, and only the fields the form lists are given. Each has an `id`, a `date` and `answers` (text, by field handle) |
| `craft.quickForms.publicSubmissionCount('handle')` | How many there are, for paging |

The page a form is on can be cached, by Blitz, a CDN or Craft Cloud. The form is the same for every visitor. The
start token comes from a request of the page's script, and the links to resume or change answers carry them after
the `#`, which never reaches the server.

To change how fields are drawn, copy the plugin's templates from `src/templates/_front/` to
`templates/_quick-forms/` in your project, or to a folder you name with the `templates` option. A template you
don't copy stays the plugin's.

## Console commands

| Command | What it does |
|---|---|
| `quick-forms/forms` | Lists the forms |
| `quick-forms/forms/export <handle>` | Exports a form as JSON to the screen or a file. With `--folder`, exports every form to a folder |
| `quick-forms/forms/import <file>` | Imports a form. A form with the file's UID is updated; otherwise a form is made |
| `quick-forms/forms/import-folder <folder>` | Imports every `.json` file in a folder, for deploying forms kept in a repository |
| `quick-forms/import` | Lists what can be imported from Formie, Freeform, Wheel Form and Contact Form |
| `quick-forms/import <plugin> [--forms=a,b] [--dry-run]` | Imports forms, notifications, submissions and files from one of those plugins. Running it again imports only what's new |
| `quick-forms/health/check` | Lists what needs attention, and exits with an error when something does: for monitoring and deploy scripts |
| `quick-forms/health/test-submit <handle>` | Checks sample answers against a form without sending anything |
| `quick-forms/privacy/new-key` and `quick-forms/privacy/rotate-key` | Make the key for encrypted fields, and change it |
| `quick-forms/schedule` | Runs every scheduled task. On Craft 5, run it from cron every five minutes (`*/5 * * * * php craft quick-forms/schedule`); Craft 6 runs it itself |
| `quick-forms/schedule/emails` | Sends emails whose job was lost, marks stuck ones as failed, and deletes old ones that belong to no submission |
| `quick-forms/schedule/deliveries` | The same for integration deliveries |
| `quick-forms/schedule/payments` | Asks payment providers about payments that are still waiting |
| `quick-forms/schedule/exports` | Runs scheduled exports, queues lost export jobs again, and deletes old exports with their files |
| `quick-forms/schedule/digest` | Sends yesterday's digest of new submissions, once a day, when the digest is on |
| `quick-forms/schedule/retention` | Deletes submissions that are older than their form keeps them |
| `quick-forms/schedule/cleanup` | Deletes expired spam, saved drafts, abandoned uploads and old AI usage counts |
| `quick-forms/schedule/health` | Checks the plugin's health and opens incidents for problems |

Only `quick-forms/schedule` counts as the scheduler on the health screen. A single task run on its own doesn't hide a
scheduler that has stopped.

## Blitz

When [Blitz](https://putyourlightson.com/plugins/blitz) is installed, Quick Forms works with it on its own:

- **Pages are tagged.** A page that shows a form is tagged `quick-forms` and `quick-forms:<form ID>`.
- **Changes refresh them.** Saving a form, changing its translations, or moving it to the trash refreshes just the
  pages that show it, as Blitz's refresh mode says.
- **A visitor's own state is never cached.** A page that shows the answer to a post, or how a payment went, is left
  out of the cache. Blitz never caches posts, and with Blitz's defaults it doesn't cache pages with a query string
  either. Quick Forms doesn't rely on either.

To refresh every page with a form, for example after changing the form templates, refresh the `quick-forms` tag:

```bash
php craft blitz/cache/refresh-tagged quick-forms
```
