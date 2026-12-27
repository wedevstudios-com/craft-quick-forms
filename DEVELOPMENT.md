# Developing Quick Forms

Notes for working on the plugin. Not shipped (see `.gitattributes`).

## Setup

- **Sites.** The plugin is linked into a Craft 5 site (`../..`, port 8080) and a Craft 6 beta site with the Yii 2
  adapter (`../../craft6`, port 8081) through Composer path repositories. `php tests/dev-site seed craft5|craft6` adds
  the seed project and two users, `qf-admin` and `qf-editor` (password from `QF_DEV_PASSWORD` in `tests/.env`);
  `remove` takes it all away again.
- **Databases for tests.** Copy `tests/.env.example` to `tests/.env`. PostgreSQL runs on the machine; MySQL 8 and
  MariaDB run in Docker on ports 33092 and 33093 (the commands are in the example file). Each needs four databases:
  `quickforms_test`, `quickforms_test6` and the same with `_2`, for the second half of a split run. Every run empties
  them, so their names must contain “test”.
- **Lab site.** `../../qf-lab` (port 8087, database `qf_lab`) has Formie, Freeform, Wheel Form and Contact Form with
  Contact Form Extensions, each with sample forms and submissions, for the importers. How they were made is in
  `qf-lab/fixtures/README.md`.
- **Builder.** The form builder is Preact, built with Vite: `npm install`, then `npm run build` (or `npm run watch`).
  The built files in `src/web/assets/builder/dist` are committed, so sites never need Node; a test fails when they
  are older than the source.

## Running the checks

| What | Command |
|---|---|
| Everything, on all six combinations, with the checks below, and only what matters printed | `tests/quick` |
| The same with all output | `php tests/run-all --with-checks --parts=2` |
| One combination | `QF_TEST_DB=pgsql vendor/bin/pest` (Craft 5) or `QF_TEST_DB=mysql php tests/pest-craft6` (Craft 6) |
| Coding standard | `composer check-cs` (`composer fix-cs` fixes) |
| Static analysis | `composer phpstan` and `composer phpstan:craft6` |
| JavaScript | `npm test` |
| Accessibility of the control panel | `QF_DEV_PASSWORD=… node tests/a11y/cp-axe.mjs http://localhost:8080 qf-editor` |
| Accessibility of forms on site pages, each theme, with and without the script, and the survey one question at a time | `node tests/a11y/front-axe.mjs http://localhost:8080` |
| Spam checks in a real browser: a person passes, planted bots are caught | `node tests/browser/spam-check.mjs http://localhost:8080` |
| The captcha module in a browser, with the captchas' scripts faked (no server needed) | `node tests/browser/captcha-check.mjs` |
| The builder by keyboard alone, drag and drop, the history, limited users, and axe on each of its states | `QF_DEV_PASSWORD=… node tests/browser/builder-check.mjs http://localhost:8080 qf-admin qf-editor [--dark]` |
| The builder's conditions, form rules, formulas, fields inside a repeater and test answers, with axe | `QF_DEV_PASSWORD=… node tests/browser/builder-logic-check.mjs http://localhost:8080 qf-admin` |
| A form of three pages in a browser: rules, a calculation, a repeater, save and resume, the review, the funnel | `FUNNEL_DB=craft_dev node tests/browser/pages-check.mjs http://localhost:8080` |
| The same on a page Blitz serves from its cache (the lab site) | `FUNNEL_DB=qf_lab node tests/browser/pages-check.mjs http://localhost:8087 http://localhost:8087/qf-order` |
| The same on a saved HTML copy of the page, as a CDN would serve it | `SAVED_COPY=copy.html node tests/browser/pages-check.mjs http://localhost:8081 http://localhost:8081/qf-saved-order` |
| Uploads and signatures in a browser, with and without the script, with axe | `node tests/browser/uploads-check.mjs http://localhost:8080` |
| The virus scan against a real ClamAV daemon (skipped without the variable) | `QF_TEST_CLAMD=tcp://127.0.0.1:3310 vendor/bin/pest --filter=ClamAV` |
| A form's notifications in a browser: the insert menus, formatting, the sender check, the preview, saving and a mistake, with axe; sends no email | `QF_DEV_PASSWORD=… node tests/browser/notifications-check.mjs http://localhost:8080 qf-admin` |
| The inbox in a browser: the slide-out by Enter and double-click, a note, a status, the focus on closing, the submission and edit pages, an export downloaded, with axe | `QF_DEV_PASSWORD=… node tests/browser/inbox-check.mjs http://localhost:8080 qf-admin` |
| A form's integrations in a browser: HubSpot added and mapped, the "where the data goes" line, saving and a mistake, a real call (which fails before any request), the status and Constant Contact screens, with axe | `QF_DEV_PASSWORD=… node tests/browser/integrations-check.mjs http://localhost:8080 qf-admin` |
| Payments in a browser: the settings screen (a key typed in refused, the webhook URL), a payment added in the builder (the providers not set up, a choice that isn't an amount, a fixed amount), the form's amount, a payment that can't start and the message where the form was, the submission's payment, with axe | `QF_DEV_PASSWORD=… node tests/browser/payments-check.mjs http://localhost:8080 qf-admin` |
| The privacy centre in a browser: the screen and its retention table, a search that never puts the address in the URL, the ZIP export, the erase dialog from the keyboard refusing a different address and then erasing, the starter forms' links, with axe | `QF_DEV_PASSWORD=… node tests/browser/privacy-check.mjs http://localhost:8080 qf-admin` |
| The survey one question at a time, by keyboard alone: Enter and Next, a required question, Back, a rule adding a question, the count across pages, the score and the poll's results, with axe on each step | `node tests/browser/conversation-check.mjs http://localhost:8080` |
| AI in the control panel, with AI's answers made up in the browser: the builder's "Ask AI" panel (apply, one Undo, discard, an answer to a form that changed meanwhile), a translation's empty boxes filled and undone, a summary, with axe; asks no provider and saves nothing | `QF_DEV_PASSWORD=… node tests/browser/ai-check.mjs http://localhost:8080 qf-admin [formId]` |
| A front end in one page, with only the JavaScript client, draws `fixtureHeadless` from the public GraphQL schema alone and sends it: a submit without a token refused, errors by field, the wait and the proof of work | `node tests/browser/headless-check.mjs http://localhost:8080` (Craft 6: port 8081) |
| The "Add to cart" field with Commerce (Craft 5): the variants with their price, how many, a variant not on sale refused beside the field, the form sent with the script, and the cart's line item with the answers as its options, with axe | `CART_DB=craft_dev node tests/browser/cart-check.mjs http://localhost:8080` |
| The import screen on the lab site: each plugin's forms listed, a dry run of one form and its report, the import in the background and its report, with axe on both | `QF_DEV_PASSWORD=… node tests/browser/import-check.mjs http://localhost:8087 qf-admin` |
| The index and exports with 100,000 submissions, against their budgets (skipped without the variable) | `QF_BENCH=1 vendor/bin/pest tests/Bench`, and the same with `php tests/pest-craft6` |
| What a page loads for each field type, the queries of a page and a post, and a form at the field limit, against their budgets (`QF_WEIGHTS=1` prints the weights) | `vendor/bin/pest tests/Integration/BudgetsTest.php` |
| Real delivery over SMTP into Mailpit, through each way a site sends (skipped without the variable) | `QF_MAILPIT=127.0.0.1:1126:8126 vendor/bin/pest --filter=MailDelivery`, and the same with `php tests/pest-craft6` |

The form pages of the test site (`tests/_craft/templates/qf`) are linked into both development sites by
`php tests/dev-site update craft5|craft6`: `/qf/form?form=fixtureContact&theme=bootstrap` shows a form in a theme.
The same command imports two forms made from the contact fixture: `fixtureContact`, which takes posts without
JavaScript, for `front-axe.mjs`, and `fixtureSpam`, with the default spam checks and a message for what they catch,
for `spam-check.mjs`; `fixtureOrder` (`tests/fixtures/forms/order.json`), a form of three pages for
`pages-check.mjs`; `fixtureClaim` (`tests/fixtures/forms/claim.json`), with upload and signature fields, for
`uploads-check.mjs`; `fixtureSurvey` (`tests/fixtures/forms/survey.json`), one question at a time with ratings, a
quiz and public results, for `conversation-check.mjs`; and `fixtureHeadless`, another copy of the contact fixture,
which it lets the public GraphQL schema describe and send, on every site, for `headless-check.mjs` (it turns
GraphQL on for Craft 6, where it's off by default). Where Commerce is installed, it adds `fixtureTickets`
(`tests/fixtures/forms/tickets.json`), with an "Add to cart" field for any product, for `cart-check.mjs`. It also makes the private `qfUploads` volume (`qf-uploads` beside the site's web folder) and
chooses it for uploads. It keeps the plugin's rows when it makes the tables again, decoding JSON columns first: their
text, inserted as it is, would be stored as a JSON string.

The lab site (`~/craft/qf-lab`, port 8087) has Blitz, with every page cached (`config/blitz.php`), the plugin linked
from this folder, and `templates/qf-order/index.twig`, a page with `fixtureOrder` and no query string, which Blitz
serves as the same HTML to everyone. `php craft quick-forms/forms/import …/order.json` puts the form there. Until
the first release, tables change in the install migration, not in new migrations: after such a change, run
`php craft plugin/uninstall quick-forms`, `php craft plugin/install quick-forms`, the import and
`php craft blitz/cache/clear` there.

`QF_TEST_DB` is `pgsql`, `mysql` or `mariadb`. A run installs Craft, Commerce (Craft 5) and the plugin into the test
database, then the seed project, in about a second. `QF_TEST_FRESH=0` reuses the last install while iterating.

Integration tests run in a transaction that is rolled back. A test that sends requests to the test web server
(`Support\Web`) calls `withoutTransaction()` first, because the server only sees committed rows, and cleans up after
itself (`asUser()` does for users). Tests never reach the internet: `Compat::$httpHandler` refuses any request that
wasn't recorded. Emails never reach a mail server either: `Support\CapturedMail` puts a transport that keeps them in
a list in place of the site's, under Craft 5's mailer (whose test app otherwise writes mail to files) and as
Laravel's default mailer on Craft 6, so they go through the plugin's real sending code.

CI (`.github/workflows/ci.yml`) runs the same on PHP 8.2–8.5 with Craft 5 and PHP 8.5 with Craft 6, each on the three
databases.

## Rules every change keeps

The plan's ground rules, in short:

- **Every action is listed.** Controllers extend `BaseController` and say in `access()` who may use each action
  (`Access::view()`, `change()`, `visitors()` with a reason, `signedIn()` for actions that check the object
  themselves). An action that isn't listed is refused, and `PermissionsTest` sends real requests to every action
  without its permission, as a visitor, and by GET to actions that change something.
- **No Twig on data.** Notifications, messages and redirects use fixed placeholders such as `{field:email}`, never
  Twig from the database.
- **The server decides.** Conditions, calculations and amounts are worked out again on the server; IDs from the
  browser are signed tokens, not trusted.
- **Pages can be cached.** No session, cookie or token in a form's HTML; one uncached endpoint gives what changes.
- **Rows before jobs.** A queue job gets an ID and reads the row; spam costs one insert into the spam table.
- **Private by default.** IP addresses off, retention per form, secrets as environment variables.
- **One codebase.** Anything that differs between Craft 5 and 6, or between databases, goes through `helpers\Compat`.

## What differs, and how it's handled

Learnt on Quick Invoice and Quick SEO, and still true:

- Templates start with an underscore (`_forms/index.twig`), or Craft serves them on the front end.
- Craft reserves the query parameter `token`; links carry `code`.
- CSRF differs: Craft 5.12 adds the token to forms itself (async), Craft 5.13 and 6 check the origin.
- `Plugins::savePluginSettings()` keeps only the settings it's given.
- Craft 6's console takes Symfony options, so commands keep options simple.
- Craft 6's queue runs one job per browser request; tests run jobs themselves.
- PHP 8.2's and 8.3's JIT crashes in CI, so the test web server starts with the JIT off.

### Posts from visitors (phase 2)

- Craft 5.12 checks a token on every post; a page that can be cached has none. `SubmitController` turns Craft's
  check off and checks the origin itself (`Sec-Fetch-Site`, else `Origin`). Browsers that send neither get Craft 5's
  token from the context endpoint, which only then sets Craft's CSRF cookie.
- Craft 6 sends every action request (an `action` parameter or an `actions/` path) through a full session, so each
  visitor would get a session cookie. Its site pages start a session only when something writes to one. So on
  Craft 6 forms post to their own page without an `action`, and `compat/craft6/SitePosts`, a middleware in Craft's
  `craft.web` group placed before its template fallback, takes the post; the context endpoint is a site URL rule
  (`_quick-forms/context`), not an action.
- Craft 6 also notes in the session when a request wrote to the database, so the visitor's next request reads from
  the primary database. `SitePosts` clears that note for the plugin's own writes when the visitor has no session.
- After an action returns null, Craft 5 renders the page the post went to; the Craft 6 adapter only renders URL
  rules and templates, not entries. Posting to the page itself on Craft 6 avoids that.
- A form has an input named `action` on Craft 5, which hides the form's own `action` property in JavaScript: the
  script reads the attribute.

### Spam protection (phase 3)

The checks run in `services/Spam`, called from the pipeline in `services/Submit`, cheapest first. Nothing is created
before they pass; what they catch is one row in `quickforms_spam`, never an element, email or job.

1. **The start stamp** (`services/Tokens`): `time.nonce.signature`, signed with a key derived from Craft's security
   key and bound to the form. The context endpoint gives one when the visitor first moves into the form. A forged
   stamp, or another form's, is spam; one older than a day asks the visitor to reload; a post with none was sent
   without JavaScript, which is spam unless the form accepts that (`acceptWithoutScript`).
2. **The honeypot**: `qf[url]` in a visually hidden, `aria-hidden` wrapper, with `tabindex="-1"` and
   `autocomplete="off"`. Theme templates must keep it hidden.
3. **The time trap**: a post less than `minSeconds` after its stamp was made is spam. The script waits out the rest of
   that time before sending, so a person whose browser fills the form in at once isn't caught.
4. **The proof of work** is ALTCHA's format (SHA-256, number up to 50,000, about a third of a second in a browser).
   The challenge comes with the stamp; its salt carries the stamp's nonce and an expiry, and it's signed, so a
   solution counts only for its own stamp. The script hashes in plain JavaScript: `crypto.subtle` needs HTTPS and is
   slow for many small inputs.
5. **Blocked IP addresses**, then **the rate limit**: a form's `rateLimit` posts an hour from one address (a keyed
   hash of it, never the address). Posts with errors don't count; accepted and caught ones do.
6. Only valid answers get **the content rules** (blocked words, addresses and domains, links, random letters), then
   the form's **captcha** and **content service**, then other plugins' checks (`Spam::EVENT_CHECK`).
7. **Single use**: the stamp's nonce is claimed (`Compat::claimOnce()`) when a post is accepted, so a visitor can fix
   errors and send again, but the same post can't be sent twice.

A caught post goes to the spam folder, at most 20 rows an hour from one address and 300 an hour for a form, kept for
`spamRetentionDays` (Craft's garbage collection deletes older rows). The visitor sees the usual success, or the
form's message if it says so. `Spam::promote()` ("not spam") makes a submission of a row as it was sent.

The optional services (`spam/Providers`) are called only when an admin has added their keys and a form uses them,
at hosts fixed in the code, with a 5-second timeout. Secret keys must be environment variable references, so they
stay out of project config. A service that can't be asked (an error, a timeout, its own fault, reCAPTCHA over its
quota, which answers either with an error or with a score of exactly 0.9 for everyone) doesn't decide: the built-in
checks still apply. The captchas' scripts load from `fields/captcha.js` when the visitor first moves into the form,
or after `QuickForms.consent()` when the site asks for consent first.

### JSON in the database (open item 1)

Tested on Craft 5.12 and Craft 6.0.0-beta.6 with the Yii 2 adapter, on PostgreSQL 18, MySQL 8.4 and MariaDB 12
(`tests/Integration/CompatTest.php`).

- Craft's `jsonExtract()` is there on both versions: in Craft 5's query builders and in the adapter's
  `legacy/db/{pgsql,mysql}/QueryBuilder.php`. It gives `col #>> '{"key"}'` on PostgreSQL, `col ->> '$."key"'` on
  MySQL and `JSON_UNQUOTE(JSON_EXTRACT(...))` on MariaDB. `Compat::jsonValue()` wraps it.
- Keys are quoted, so a key with dots or hyphens (field UIDs) is one key, not a path. A key with a double quote
  would break the path, so submission values are keyed by field UID only.
- **Writing:** always `Compat::json($array)`. Yii encodes a string a second time on PostgreSQL and MySQL (the row
  then holds one JSON string), and MariaDB's `json` is `longtext`, which takes no array.
- **Reading:** `Query::all()` gives the JSON text on all three; decode it with `Json::decode()`.
- **Comparing text:** MySQL gives JSON values a binary collation and MariaDB doesn't, so `Compat::jsonCondition()`
  compares `LOWER()` of both sides: `=`, `!=`, `contains` and `starts` ignore case everywhere. `starts` escapes
  `%`, `_` and `\` itself (Craft 5 has no helper for it). A missing key and an empty string both count as empty.
- **Comparing numbers:** `Compat::jsonNumber()` casts only what looks like a number (`::numeric` on PostgreSQL,
  `DECIMAL(65,10)` on MySQL and MariaDB), so text in a number field gives null instead of an error, and sorts last.
- Telling MariaDB from MySQL: `craft\db\Connection::getIsMaria()` exists on both versions, but Craft 6 declares
  Yii's connection, so `Compat::database()` checks the class first.

### Rate limits (open item 4)

Tested in `tests/Integration/RateLimitTest.php` on the same six combinations.

- Yii's `yii\filters\RateLimiter` is in the adapter's Yii 2 and works in process with Craft's request and response
  on Craft 6: it counts, refuses with `TooManyRequestsHttpException` and sets the `X-Rate-Limit-*` headers. But it
  keeps its allowance on an identity (`RateLimitInterface`), and visitors who submit forms have none, so the plugin
  doesn't use it.
- The plugin counts instead with `Compat::countHit($key, $seconds)`: fixed windows in Craft's cache, one key per
  window. On Craft 6 it's atomic (Laravel's `Cache::add()` then `increment()`); on Craft 5 it's a read and a write,
  which can miss a hit or two under heavy concurrency, enough for spam limits. `Compat::hits()` reads without
  counting.

### Email on Craft 6 (open item 3)

Tested in `tests/Integration/MailDeliveryTest.php`, against a Mailpit container
(`docker run -d --name qf-test-mailpit -p 127.0.0.1:1126:1025 -p 127.0.0.1:8126:8025 axllent/mailpit`).

- Craft 6 deprecates `Craft::$app->getMailer()` (it records a legacy use), so the plugin sends through Laravel:
  `Mail::mailer(EmailSettings::fromProjectConfig()->resolveForSite($siteId)->resolvedMailer())`, the mailer the site
  chose in Settings → Email for the email's site, or the default one.
- A site upgraded from Craft 5 keeps its transport adapter in project config (`email.transportType`). The adapter
  makes it the `craft-transport` mailer, which becomes the default unless the site chose a Laravel mailer
  (`email.mailer`, `MAIL_MAILER`, or `mail.default` other than `log`).
- Delivery over SMTP works through all three: Craft 5's mailer, Craft 6's `craft-transport` mailer and a Laravel SMTP
  mailer, each with the From name and address, Reply-To, UTF-8 text in both parts and a PDF attachment.
- Craft 5's mailer catches the transport's error and only logs it; `compat\craft5\Mail` reads the reason from the
  messages logged during the send, so the log shows what the server said.

## Forms and their documents

- A form is a row in `quickforms_forms` holding one **form document** (`services\Documents`): its pages, rows and
  fields, settings, and later its rules, notifications and integrations. Everything that reads a form reads the
  document. The form's handle and name are copied to columns for lookups; its status (on or off) and group aren't in
  the document, so turning a form off doesn't make a version.
- Form settings are in the document's `settings`, not in a column of their own, so export and versions carry them.
- Documents are checked strictly (`Documents::check()`): unknown keys, wrong types, field types that aren't
  registered, reserved handles (the plugin's request names, Craft's reserved words and the CSRF token name, in any
  case), duplicate handles or UIDs, and the limits in `Documents::MAX_*`. Values of the wrong type are refused,
  not converted, so a broken import is noticed.
- **Key order:** PostgreSQL's `jsonb` and MySQL's `json` store keys in their own order, so `Forms` normalises every
  document it reads. Comparing two documents means comparing `Documents::encode()` of normalised ones.
- Every save that changes the document adds a row to `quickforms_formversions`; restoring a version saves a copy of
  it as the newest. Translations aren't versioned: saving drops texts whose keys are gone.
- Deleting moves a form to the trash (`dateDeleted`); Craft's garbage collection removes it after
  `softDeleteDuration`, with its versions and translations (foreign keys cascade).
- Field types: one class per type in `src/fields`, registered in `services\FieldTypes` (and by others through
  `FieldTypes::EVENT_REGISTER_FIELD_TYPES`). A type describes its settings for `helpers\Schema`; the document
  names the type by its short name, never a class.
- Placeholders (`services\Placeholders`) are a fixed list filled in one pass; nothing is run and nothing filled in is
  read again. Values for addresses are encoded and values for headers lose their line breaks there.
- Files: `services\FormFiles` exports one form with its status, group and translations, and imports by UID
  (`quick-forms/forms/export`, `import`, `import-folder`). The same form gives the same bytes, so files can live in a
  repository and be diffed.
- Project config holds submission statuses (`quickForms.statuses`) and email layouts (`quickForms.emailLayouts`);
  the plugin's settings are Craft's own `plugins.quick-forms.settings`. A rebuild keeps `quickForms` as it is.
- `tests/Integration/InertTest.php` puts Twig, HTML and script into every text property and checks each channel
  that stores, sends or shows it. Every new channel (front end, emails, GraphQL, MCP, exports) adds a case there.

## The builder (phase 4)

- The builder is a Preact app in `builder/src`, built by Vite (`npm run build`) into
  `src/web/assets/builder/dist`, which is committed; `tests/js/build.test.mjs` fails when the committed files are
  older than their source. `BuilderAsset` loads it on the builder screen only.
- It holds nothing of its own on the server. The screen gives it the form, the field types and their settings with
  labels, the limits and every text it shows, translated (`services\Builder::config()`), in `data-builder`. It edits
  the document and posts it back to `quick-forms/builder/save`, which checks and saves it like any other: errors come
  back by path and are shown on their fields; a save over a newer version is refused (409) unless the person chooses
  to overwrite it.
- **Texts:** the builder translates with `t('…')`, and only plain strings, so they can be found. Every one must be in
  `Builder::messages()` as a `$t('…')` line, which the translation check reads; `tests/js/builder.test.mjs` fails
  when one is missing.
- **Limited users:** people without "change advanced form settings" don't see hidden fields, the advanced settings
  sections or the handles of saved fields, and the server refuses those changes whatever is posted
  (`Documents::advancedChanges()`, used by the builder's save, the settings screens and restoring a version).
- **Keyboard:** every action has a key or a menu item. A field's card: Enter opens its settings, M starts a move (the
  arrow keys and Page Up and Page Down move it, Enter puts it down, Escape puts it back), Alt and an arrow key moves
  it one step, Delete deletes it, Ctrl or Cmd+D copies it; its menu has the same actions and moves to other pages.
  Ctrl or Cmd+Z and Shift+Z undo and redo outside text boxes; Ctrl or Cmd+S saves. Focus moves in a layout effect,
  before the next key press, because a card moved to another row is drawn again. The shortcuts' listener is set in
  a layout effect too: set in a plain effect, a key pressed just after a dialog closed still went to the listener
  that thought it open.
- **Size budget:** `builder.js` at most 135 KB (40 KB gzipped) since phase 13, `builder.css` at most 20 KB, checked by
  `tests/js/builder.test.mjs`. At phase 4 they were about 55 KB (19 KB gzipped) and 10 KB; phase 5 added conditions
  and the form's own evaluator, which checks formulas as they're typed: about 83 KB (27 KB gzipped) and 12 KB.
- **Preview:** the server renders the unsaved document in the plain theme as a whole page, shown in a frame with
  `sandbox=""` (no scripts, no posts) at three widths. For a form with rules or calculations, "Try answers" posts
  test answers with the document: the server works out what shows and what the calculations come to, as it would
  for a post, and renders every page at once.
- **Colours:** Craft 6's control panel variables (`--c-text-default`, `--c-surface-raised`, …) first, then Craft 5's,
  then fixed values, so the builder follows Craft 6's dark theme.
- Decided with the mockups: field settings in a panel on the right; a submission opens both in a slide-out and on its
  own page (phase 8); the only dashboard widget is a small "Needs attention" one (phase 13).

## Pages, conditions and calculations (phase 5)

- **One evaluator in each language, one fixture.** `src/logic` (PHP) and `src/web/assets/front/dist/logic.js` read
  the same rules and formulas; `tests/fixtures/logic.json` holds the cases both must agree on, run by
  `tests/Unit/LogicTest.php` and `tests/js/logic.test.mjs`. A change to either evaluator adds its case to the fixture
  first. The builder imports `logic.js` itself to check formulas as they're typed, so the three can't drift.
- **Rules** live in the document's `rules`: `{uid, target, of, action, when, url, status}`, with targets `field`,
  `page`, `submit`, `redirect` and `status`. `when` is `{match: all|any, conditions}`, and a condition is a field, an
  operator and a value, or another group: three levels at most, 50 conditions a rule, 200 rules a form. The
  operators a field offers come from its type's value kind (`FieldType::valueKind()`, `Resolver::OPERATORS`).
  Redirect and status rules are advanced settings. A field or page has one show-or-hide rule at most.
- **The server decides.** `Logic::resolve()` works out what shows and every calculation from the posted answers. A
  hidden field's answer is dropped and not checked; a calculation is worked out again whatever the page sent; a post
  while a rule hides the send button is refused. The front end only mirrors this for the visitor.
- **Calculations:** numbers, `+ - * / % ^`, brackets, comparisons, `and`, `or`, `not`, and a short list of functions
  (`Expression::FUNCTIONS`). No variables of their own, no loops, no strings beyond comparing answers: a formula can't
  run away. They're stored as written and parsed at each use; a formula that depends on itself, directly or not, is
  refused on save.
- **Group, repeater and table** (`fields\Composite`) hold their fields in `settings.fields`. Inner answers post as
  `handle[sub]` or `handle[i][sub]`, and are stored by the inner fields' UIDs. Their wrappers have `data-qf-sub`, not
  `data-qf-field`, so the core and the error summary find them by path. A repeater's template for new items is a
  `<template>` with `__qfi__` for the index and `__qfn__` for the number.
- **Front-end modules** (`dist/fields/pages.js`, `rules.js`, `items.js`, `prefill.js`, and `captcha.js`) load only
  for forms that use them. The core passes each `init(form, api)` its helpers (`request`, `showFormErrors`,
  `clearErrors`, `announce`, `json`, `config`) instead of the module importing the core, because the core's URL has a
  version query and a second import would be a second copy. They talk by events on the form: `qf:submit`
  (cancelable), `qf:errors`, `qf:context`, `qf:rules`, `qf:items`, `qf:setitems`.
- **Weights,** gzipped: the core about 6 KB (at most 7 KB, `tests/js/front.test.mjs`), `logic.js` 7 KB, `pages.js`
  4.6 KB, `rules.js` 2.5 KB, `captcha.js` 2.2 KB, `items.js` 1.7 KB, `prefill.js` 1.3 KB, the stylesheet 1.7 KB. A
  form that uses everything loads under 30 KB.
- **Pages:** all pages are in the HTML; the core hides all but the first at once, and shows them all again if the
  pages module can't load. Next posts the page (`qf[do]=validate`) and the server checks that page only, with the
  same rules as a full post. Focus goes to the new page's title, or to the error summary. Without JavaScript, every
  page shows and the form posts as one.
- **Save and resume:** `services\Drafts`. The token is random (32 bytes), sent in the link's fragment
  (`#qf-resume=<first 8 characters of the form's UID>.<token>`) so it never reaches a server log or a cache, and
  stored only as an HMAC with the site's secret. The answers are encrypted (`Compat::encrypt`). A link works until
  the form is sent (the submission removes it) or the form's `resumeDays` pass; saving again on the same visit keeps
  the link and updates its answers. Emailing the link comes with notifications, in phase 7.
- **Partial entries** (off unless a form asks): the same table, kind `partial`, keyed by a random key the page
  keeps in memory; removed when the form is sent, and by garbage collection after the form's `retentionDays`.
  Listing them in the control panel comes in phase 8.
- **The funnel:** one row per form, day and step (`view`, `start`, `page:<uid>`, `submit`) with a count, and nothing
  about the visitor. View is a beacon when the core enhances the form; start is the form's context request, when
  the visitor first moves into the form or opens a resume link; a page is counted once per visit; submit when the
  submission is stored. `pages-check.mjs` with `FUNNEL_DB` checks that one scripted run adds exactly what it did.
  The report screen comes in phase 8.
- **URL parameters:** a field's `prefill` names the parameter that fills it in (read by `prefill.js`, never by the
  server, so cached pages stay the same for everyone). `captureUtm` and `captureParameters` (an allow-list) keep
  those parameters with the submission, in `meta.parameters`; the page sends them as `qf[params][…]`.

## Uploads, signatures and PDFs (phase 6)

- **One way in for every file.** With the script, `dist/fields/uploads.js` sends each file as it's chosen
  (`qf[do]=upload`, with the form's start stamp, an empty honeypot and the field's handle) and the page keeps only a
  token per file, in `handle[]` hidden inputs; Remove sends `qf[do]=discard`. Without it, the form posts as
  `multipart/form-data` and `Uploads::withFiles()` turns PHP's files into `models\IncomingFile`s among the answers.
  Both go through `Uploads::check()`, and the field's own checks count the files and verify the tokens.
- **The checks, in order:** a volume is chosen; size (the field's limit, PHP's and Craft's, 6 MB on Craft Cloud;
  512 KB for a drawn signature) and upload errors; an extension the field lists that Craft's `allowedFileExtensions`
  allows and `Uploads::TYPES` knows, never one of `Uploads::DENIED`, also not in the middle of the name
  (`invoice.php.pdf`); the content's sniffed type (`finfo`) and the type the browser declared must match the
  extension; images are drawn again with GD (or Imagick), upright as the EXIF orientation said, which drops their
  metadata (GPS position included) and anything after the pixels; SVG only with `allowSvgUploads`, cleaned by
  `enshrined/svg-sanitize` as Craft cleans its own; other files are refused with markup in their first kilobyte,
  where browsers sniff; then the optional virus scan. Each refusal is a sentence the visitor can act on.
- **Storage:** an asset in the chosen volume, which must have no public URLs (`Settings::validateUploadVolume()`),
  in `quick-forms/<form handle>`, named with 32 random hex characters and the extension. The visitor's name is kept
  only in the `quickforms_uploads` row, cleaned of folders, control characters and direction marks. Assets are made
  on the server from a copy in Craft's temp folder, not from Craft's upload action, so guests can upload on both
  Craft versions without asset permissions (open item 2). Don't give anyone Craft's permissions for that volume.
- **Tokens:** `<upload uid>.<HMAC of the upload and the field, with the site's secret>`, so a token works only for
  its field, and a forged or changed one is refused. A row is `pending` until the post that uses it is stored, then
  `attached` to the submission; a pending row expires after `pendingUploadHours`, or as late as a resume link that
  holds it (`Uploads::keepUntil()`). Uploads are rate-limited per form and connection (60 an hour).
- **After errors without the script,** the files that passed their checks are kept as pending uploads and shown
  again as ticked "Keep" boxes holding their tokens; the script turns those into its own list.
- **Signatures** (`fields\Signature`): the pad (`dist/fields/signature.js`) draws with pointer events into a
  600×200 canvas and puts a PNG data URL in a hidden input; a typed name is always offered, and is all there is
  without the script or with drawing off. A drawing goes through the same checks as a PNG upload. A submission keeps
  `{typed}`, `{drawing: <upload uid>}` or both. Resume links and partial entries keep only a typed name.
- **Cleanup:** `Uploads::deleteAbandoned()` with Craft's garbage collection, in batches of 500: expired pending
  uploads, and attached ones whose submission is gone (Craft's garbage collection deletes trashed submissions in
  SQL, which leaves their uploads without one). A submission deleted for good deletes its uploads at once
  (`Submission::beforeDelete()` finds them before Craft deletes the row). It runs every five minutes too, with the
  scheduler (phase 7).
- **Downloads:** `UploadsController::actionDownload()` at `quick-forms/uploads/<uid>` in the control panel needs
  "view submissions" and Craft's view check on the submission, and always answers with `Content-Disposition:
  attachment`, `X-Content-Type-Options: nosniff`, `Content-Security-Policy: default-src 'none'; sandbox` and
  `Cache-Control: private, no-store`, so a file is never shown or run in the control panel's origin.
- **Virus scan** (`services\Scanner`): a ClamAV daemon by `tcp://host:port`, `unix:///path` or an environment
  variable, sent the file with `zINSTREAM` in 8 KB chunks. When it can't be reached, `whenScannerFails` refuses the
  file (the default) or keeps it unchecked. The tests use a fake clamd (`Support\FakeClamd`); the `clamav/clamav`
  image runs on Apple silicon with `--platform linux/amd64`.
- **PDFs** (`services\Pdfs`): Dompdf with remote files, PHP and JavaScript off, and its folders limited to the
  templates, the web root and its own fonts. The template is the form's `pdfTemplate` (a path in the project's
  templates folder) or `_quick-forms/pdf`; it gets `submission`, `form`, `title`, `date` and `fields` (each with its
  label, text, files and signature, a drawing as a data URI). `quick-forms/submissions/<id>/pdf` downloads one; PDFs go
  with notifications as attachments too (phase 7).
- **Direct uploads** to a cloud filesystem (Craft 5.13's) aren't used yet: `Compat::directUploads()` says no, and
  every file goes through the checks on the server.

## Notifications and email (phase 7)

- **In the document.** A form's `notifications` are a list in its document, checked with the rest
  (`Notifications::check()`): at most 20, each with at most 20 addresses and 100 routes. A notification has a name,
  `to` (addresses, `$ENV` variables and `{field:handle}` of email fields), optional `routes` (a dropdown or radio
  buttons field and the addresses for each answer), `replyTo`, `fromName` and `fromEmail` (never a placeholder:
  the From address is always the site's), `subject`, `body`, `layout`, `attachPdf`, `attachFiles` and `when` (a
  group of conditions, as in rules). Who gets emails is an advanced setting: changing `to`, `routes`, `replyTo`,
  From or attachments, or adding or removing a notification, needs "change advanced form settings", so an editor
  who may not see submissions can't send the answers to themselves.
- **Placeholders, not Twig.** Subjects and messages use the placeholders of phase 1, plus `{allAnswers}` (a table in
  HTML, lines in text) and `{submission.url}`. The message is a small Markdown: `**bold**`, `_italic_`,
  `[links](https://…)` and lines that start with `- `, made into HTML by the plugin, with the answers put in
  afterwards and escaped, so an answer is never read as formatting, a link or a placeholder. A link's address must
  be `http(s)` or `mailto` once filled in; answers in it are URL-encoded. Headers are one line: the subject, and
  visitors' addresses, which must be one valid address and nothing else.
- **Layouts.** A layout is a site template (Settings → Email layouts, in project config) rendered in Craft's Twig
  sandbox (`Compat::renderSandboxedSiteTemplate()`), with `subject`, `body` (the message as markup), `formName`,
  `siteName`, `siteUrl` and `language`. Without one, `_quick-forms/email` is used. A layout that fails marks its email
  failed with a plain reason.
- **Rows before jobs.** Each notification of a submission is a row in `quickforms_emails`, written when the
  submission is stored, then a queue job (`Tasks` `sendEmail`). The job claims its row atomically
  (`UPDATE … SET state = 'sending' WHERE id = ? AND state = 'queued'`), so a job that runs twice sends once. A
  refused email is tried three times in all, 5 and then 10 minutes apart, then marked failed. Every five minutes
  `Emails::sweep()` queues again rows whose job was lost (queued for 15 minutes) and marks rows stuck in `sending`
  for 15 minutes as failed, without sending them again: they may have gone. Rows of no submission (tests, alerts)
  are deleted after 30 days; the others go with their submission.
- **Nothing for spam.** Posts caught as spam create no rows. Marking one "not spam" stores the submission and queues
  its notifications then.
- **Visitors' addresses.** A visitor's address goes only in To or Reply-To. Emails to one address are capped
  (`confirmationsPerAddress`, 3 an hour) and so are emails to visitors from one connection (`confirmationsPerIp`,
  10 an hour), so a form can't flood someone's inbox; the team still gets its copy, and the row says who was left
  out.
- **Forms that keep nothing.** With `storeData` off, the row keeps no copy: once its email has gone or failed, the
  subject, bodies, Reply-To and visitors' addresses are cleared, and it can't be sent again. Such forms can't attach
  anything.
- **Attachments.** The submission's PDF and its uploaded files, up to `attachmentLimit` MB in all; what doesn't fit is
  left out and the row says so. Tests from the builder have no attachments.
- **Control panel.** The Notifications tab of a form (`builder/src/components/Notifications.jsx`): a list, an editor
  with insert menus and a formatting bar for the message, the sender check, a preview in a sandboxed `<iframe>` with
  a recent submission's answers (for people who may see submissions) or made-up ones, and "Send a test to me" (only
  to the user's own address, at most 10 an hour). Emails (`quick-forms/emails`) lists every email with its state and
  shows one with its message in a sandboxed frame; "Send again" (with "edit submissions") queues a copy as it was.
  People only see emails of submissions they may see.
- **Sender check** (`services\SenderCheck`): SPF (one record, not `+all`), DMARC (with its policy) and DKIM under the
  usual selectors and those in `dkimSelectors`, looked up in DNS and cached for an hour, as a verdict in plain words.
  Tests give it records through `SenderCheck::$resolver`.
- **Alerts and the digest** (`services\Alerts`): the addresses in `alertRecipients` hear when a notification fails,
  once an hour at most, and with `sendDigest`, each morning from 7 o'clock site time, how many submissions and how
  much spam each form had the day before, which emails failed, and which forms went quiet.
- **Scheduler.** `Plugin::runScheduled()` sweeps emails, sends the digest, and deletes expired spam, drafts and
  abandoned uploads. Craft 6 runs it every five minutes with Laravel's scheduler (`php artisan schedule:list` shows
  `quick-forms`). Craft 5 has no scheduler: add `*/5 * * * * php craft quick-forms/schedule` to cron. Without it,
  Craft's garbage collection still sweeps emails, but lost jobs wait longer and the digest doesn't go.
- **Translations:** since phase 12 a notification's subject and message are translated with the rest of the form
  (`Translations::NOTIFICATION_TEXTS`); recipients and senders stay the same on every site.

## The inbox, approvals and exports (phase 8)

- **One way in.** `services\Inbox` does everything the team does with a submission: its status, its assignee, notes,
  replies to the person who sent it, approval steps, changes to the answers, and the activity log
  (`quickforms_activity`, names and labels only, never answers). The submission screen, its slide-out, the index's
  bulk actions (`elements\actions\*`) and the console all call it, so permissions are checked in one place, on the
  server.
- **Status permissions.** A status marked `restricted` (Settings → Statuses) gets a permission of its own,
  `quick-forms:setstatus:<uid>`, under "edit submissions". Moving a submission into or out of such a status needs
  it (`Inbox::canSetStatus()`); the screens only offer the statuses a person may use, and the server refuses the
  others, one by one in bulk actions too. Approval steps set statuses as the workflow, whatever the approver's
  permissions.
- **Approval steps.** A form has up to five (`approvalSteps` in its document), each with up to 20 approvers (users
  who must also be able to see submissions). A new submission starts at step 1 and its approvers get an email;
  approving moves on to the next step, rejecting ends it, and either end can set a status (`approvedStatus`,
  `rejectedStatus`). Admins may decide any step. The index has a "Waiting for my approval" source.
- **The index.** Sources by form and status, "Assigned to me" and "Waiting for my approval"; columns for the
  assignee, the approval, the site and each field the form has; condition rules for the form, the assignee, the
  approval and an answer (equals, contains, includes); and bulk actions to change the status, assign, mark as spam
  and send the notifications again. On Craft 6 the columns per form come from `compat\craft6\IndexColumns`, as
  `defineSourceTableAttributes` isn't bridged.
- **The submission.** On its own page and in a slide-out (`cp.js`, `QuickForms.inbox`), opened by a click, Enter or
  a double-click on a row: the answers, the status and assignee, notes (up to 10,000 characters), a reply by email
  to the address the person gave (20 an hour per user, sent through the plugin's email log), the approval, and the
  activity. Escape closes it and the focus goes back to the link that opened it. The edit page changes answers,
  checked as a post to the form would be against the form as it is now; files, signatures, groups, repeaters and
  tables keep what they were.
- **Edit links.** With `allowEditing`, `{submission.editUrl}` in a notification is the page the form was sent from
  with a token in the fragment (never in a server's log or a cache): the submission's ID and an expiry
  (`editDays`, up to 90) signed with the site's key and the submission's UID. The front-end script reads it, loads
  the answers and posts them back with the token.
- **Public submissions.** With `publicSubmissions`, `craft.quickForms.publicSubmissions('handle', {limit, offset})`
  lists submissions whose status is marked `public`, newest first, with only the answers to `publicFields`, as text.
  Files and signatures never show.
- **Exports** (`services\Exports`, `exports\*Writer`). CSV, Excel (`.xlsx`, when PHP has `ZipArchive`) and JSON, of
  a form's submissions filtered by status, dates or a selection in the index. Each export is a row in
  `quickforms_exports` and a queue job (`Tasks` `exportStep`) that writes 1,000 submissions, in order of ID after the
  last one written, to `storage/quick-forms/exports/<uid>.<ext>.part`, records how far it got and how many bytes it
  wrote, and queues itself again. A step that stops is started again by the sweep after 10 minutes, cuts the file
  back to the bytes recorded and carries on, so an interrupted export resumes without a row twice. CSV cells that
  start with `=`, `+`, `-`, `@`, a tab or a carriage return, and aren't numbers, get a `'` in front; Excel cells are
  text or numbers, never formulas. Files are kept for 24 hours (7 days for scheduled ones) and downloaded only by their owner, an admin or a
  recipient who may still export, with `no-store`.
- **Saved exports.** Settings of an export can be saved with a name, run again from the list, and run daily, weekly
  or monthly by the scheduler, to up to 20 users who get an email with the link; "only what's new since the last
  run" exports what was sent after the previous run.
- **Speed.** `QF_BENCH=1 vendor/bin/pest tests/Bench` (or `php tests/pest-craft6 tests/Bench`; `QF_BENCH_ROWS` for
  another number, 100,000 by default) copies a submission to that many rows and times the index and an export
  against budgets for 100,000 rows (`BENCH_BUDGETS`, scaled for other numbers), and saves the times in
  `.test-runs/bench-craft{5,6}-{db}-{rows}.json`. `QF_BENCH_QUERIES=1` prints the index page's repeated queries;
  `QF_BENCH_SQL=1` on Craft 6 prints each query, its time and its plan. Times in ms on this Mac with 100,000
  submissions (2026-12-26):

  | | C5 pgsql | C5 mysql | C5 mariadb | C6 pgsql | C6 mysql | C6 mariadb |
  |---|---|---|---|---|---|---|
  | Index page (HTTP, 100 rows) | 217 | 328 | 297 | 372 | 661 | 571 |
  | Index count (HTTP) | 179 | 445 | 320 | 332 | 522 | 372 |
  | Newest first (query) | 44 | 124 | 120 | 49 | 130 | 534 |
  | A status | 35 | 64 | 60 | 42 | 56 | 61 |
  | An answer equals | 100 | 427 | 1021 | 133 | 260 | 1038 |
  | A choice includes | 146 | 232 | 487 | 152 | 494 | 1172 |
  | A page far in | 85 | 136 | 129 | 184 | 269 | 326 |
  | Export, slowest step of 1,000 | 122 | 145 | 105 | 224 | 456 | 123 |
  | Export, all 100,000 (s) | 8.5 | 8.6 | 6.4 | 10.9 | 22.1 | 9.3 |

  The index page makes 21 queries on Craft 5 and 24 on Craft 6, however many rows it shows: the assignees' names
  are looked up once per page (`Inbox::userNames()`). Submissions are ordered by their own table's `dateCreated`
  with an index on `(formId, dateCreated)`, not by `elements.dateCreated`. Craft 6 on MariaDB still starts its join
  from `elements_sites` and sorts, about 500 ms; on MySQL it doesn't. Answer filters read the JSON of every
  submission of the form, about a second on MariaDB at 100,000.
- **A million submissions (open item 9).** Run once on Craft 5 with PostgreSQL (`QF_BENCH_ROWS=1000000`,
  2026-12-26): the index page 2.4 s over HTTP and its count 1.4 s, newest first 442 ms, a status 389 ms, an answer
  equals 978 ms, a choice includes 1.2 s, a page far in 607 ms; the export of all of them took 204 s in 1,001 steps
  (136 MB of CSV), its steps no slower at the end (69 ms) than at the start (66 ms), the slowest 484 ms. Big sites
  are usable; answer filters are the slow part, and would need an index of answers to go further.
- **Craft 6's index.** The element index is a Vue screen that renders no template markup and runs no template
  JavaScript (`{% js %}` waits for `Craft.whenReady`, which never fires there), so `cp.js` starts the inbox itself
  on the submissions path, and the Export button isn't in the header. Craft 6 follows a row's link itself as the
  button is pressed and released, so `cp.js` listens on the window, in the capture phase, before it. There is no
  `Craft.elementIndex` to refresh: after a change in the slide-out, closing it reloads the page and puts the focus
  back on the same submission's link.
- **The queue.** Exports and emails are queue jobs. Craft 6's development site has no worker: run
  `php artisan queue:work --stop-when-empty` (or `queue:listen`) to see an export finish.

## Integrations and webhooks (phase 9)

- **Where they live.** A form's integrations are a list in its document (`integrations`: `uid`, `name`, `enabled`,
  `type`, `settings`, `mapping` of `{to, from}`, `when`), checked by `services\Integrations::check()` with the rest
  of the document. Any change to them is an advanced change (`Documents::advancedChanges()`), and adding, changing
  or removing an entry or user integration needs an admin (`Documents::adminChanges()`, refused by the builder's
  save, version restore and import alike).
- **Providers.** One class per service in `integrations\providers`, extending `integrations\Provider`: its handle,
  name, group, region, pinned API version, documentation link, fixed host, settings, the fields it fills (`targets`,
  with `customTargets` for services whose own fields can be named), and `send(Call)`, which returns an `Outcome`
  (`ok`, `retry`, `fail` or `stop`). A provider only calls URLs it builds from its own fixed host; `Call::request()`
  sends every request through `Deliveries::guard()`. `Provider::tokenData()` reads an OAuth token answer and throws
  `Answered` with the right outcome when there's no token.
- **Secrets.** A secret setting must be an environment variable reference (`$HUBSPOT_TOKEN`); the form, its
  export, its versions and project config only ever hold the name. `Integrations::resolveSettings()` reads them when
  sending, and a missing one fails the call (and marks the integration as failing) without a request. Access tokens
  a service gives (Salesforce, Zoho, Dynamics, Constant Contact, Google) are cached encrypted
  (`Compat::encrypt()`) under a key made from the settings, and `Call::redact()` takes every secret and token out of
  each summary, error and log line.
- **Deliveries.** Submitting (`Submit`, step 7) and marking a post as not spam (`Spam::promote()`) call
  `Integrations::queue()`, which applies the mapping and the conditions and writes one row per integration to
  `quickforms_deliveries`, then a `Tasks` `deliver` job with the row's ID. Nothing of the call runs in the visitor's
  request, and a broken integration can't fail a submission (both calls are in `try`). `Deliveries::send()` claims the
  row, reads the integration's settings as they are now, and records the outcome: `done`, `retrying` (after 1, 5 and
  15 minutes, then 1, 3, 6 and 12 hours and two days: about three days, `MAX_ATTEMPTS` 10), `failed`, `stopped` or
  `skipped`. `progress` keeps what a provider already did (a contact's ID), so a retry carries on instead of starting
  again. Forms that keep no answers have the payload forgotten once a row is final. The scheduler's sweep queues
  lost jobs again, fails rows stuck while sending, and deletes final rows after 30 days.
- **Standard Webhooks.** The webhook provider (and its Zapier, Make and n8n presets) posts JSON with `webhook-id`,
  `webhook-timestamp` and, with a `whsec_` secret, `webhook-signature` as the
  [specification](https://www.standardwebhooks.com/) says (tested against its example vector). A `410 Gone` stops
  the integration (`quickforms_integrationstate.stoppedAt`) until someone turns it on again on the status screen.
- **Private addresses.** `Deliveries::guard()` resolves the host and refuses it if any of its addresses is private,
  reserved, loopback, link-local, shared or for documentation, in IPv4 and IPv6 (and IPv4 written as IPv6), then
  pins the connection to the address it checked (`CURLOPT_RESOLVE`), so DNS can't change between the check and the
  request. Redirects aren't followed. `allowPrivateWebhooks` (config only) lets webhooks, and only webhooks, call a
  private network, for sites whose automation runs inside it.
- **Entries and users.** `CreateEntry` saves an entry (disabled unless the integration enables them) in a chosen
  section and entry type, with the title, slug and custom fields mapped. `RegisterUser` creates a pending, non-admin
  user in the chosen groups and sends Craft's activation email; it skips an address that already has an account.
  On Craft 6 the adapter's `sendActivationEmail()` sends the email verification instead, so
  `compat\craft6\Users` calls `Users::sendActivationEmail()`, which queues Laravel's `ActivationNotification`.
- **Recorded responses.** No account was connected while building this. `tests/fixtures/integrations/*.json` hold,
  per provider, the settings and mapping, and cases of attempts with the exact requests the plugin must send and the
  responses each service documents (from its API reference's examples), including refusals, rate limits, expired
  tokens and per-record errors. `ProvidersTest` replays them with Guzzle's mock handler: a request that differs in
  method, URL, a header or the body fails the test. `*` in a fixture matches any value (a timestamp, a signature).
  The Google Sheets case makes its own service account key and checks the JWT it signs. A fixture exists for every
  provider that calls a service.
- **Screens.** The builder's Integrations tab (`builder/src/components/Integrations.jsx`, config from
  `Builder::integrationsConfig()`) lists the form's integrations with how each is doing, adds one from a dialog of
  services, edits its connection, mapping and conditions, and asks the server
  (`builder/integration-summary`) for the "where the data goes" line of the unsaved form. The status screen
  (`IntegrationsController`, `quick-forms/integrations`) shows each service's API version and last good call to
  everyone who may edit forms or see submissions, each form's integrations to form editors, and the calls (with
  their answers) only to people who may see submissions, filtered by what they may view. A call's page has
  "Try now" (a row waiting to retry) and "Send again", for people who may edit submissions.
- **Constant Contact.** It only gives refresh tokens through a browser sign-in, so `quick-forms/integrations/
  constant-contact` (admins only) runs the PKCE flow with the site's own Constant Contact app (its API key in an
  environment variable; no client secret) and shows the refresh token once, with `no-store`, for the site's
  environment. Nothing is saved. The redirect address to register is shown on that screen.
- **Checks.** `tests/browser/integrations-check.mjs <site> <admin>` adds HubSpot to a copy of the contact form,
  maps it, saves, makes a real submission whose call fails before any request (its variable isn't set), and opens
  the call, the status screen and the Constant Contact screen, with axe on each (`SCREENSHOTS=<folder>` keeps a
  picture of each).

## Payments (phase 10)

- **Where the amount comes from.** A form has one payment field at most (`fields\Payment`, type `payment`, at the
  top level), with the provider, the currency, a fixed amount or the field it comes from (a number, dropdown, radio
  buttons or calculation: never a hidden field, which a visitor can change; a choice's values must be amounts,
  checked on save), limits, how often it repeats (Stripe
  only), the payer's email field and a description with placeholders. `Payments::due()` works the amount out in the
  visitor's request after `Logic::resolve()`, from the answers that count: a choice's value must be one of its
  options, and a calculation is worked out again on the server, so a changed post can't change the amount. Amounts
  are integers in the currency's smallest unit (`helpers\Money`, ISO digits from moneyphp's list, no floats).
- **The flow.** `Submit` keeps the submission with `paymentState` `new`, writes a `quickforms_payments` row and sends
  the visitor (or the script, as `redirect`) to `quick-forms/payments/pay?t=…`; notifications and integrations wait.
  `pay` reuses the payment page that's open (after asking the provider about it), else calls the gateway's
  `createCheckout()` with an idempotency key of the payment's UID and attempt (Square takes a hash of it). The
  provider sends the visitor to `return`, which asks the provider and then goes to the form's redirect, or back to the
  page the form was on with `?qf-payment=…`, where the form shows how the payment went (`Payments::shownAfterPaying()`,
  `success.twig` with a link to pay again). Visitors' links are `uid.expires.hmac` tokens, valid for a week.
- **What counts.** Only what the provider says when asked (`Gateway::fetchPayment()`) changes a payment, through
  `Payments::apply()`, whose every move is one conditional `UPDATE`: to `paid` only from `new`, `pending`, `failed`
  or `cancelled`, and only when the provider took at least the amount, in the currency; to `refunded` only from
  `paid`, once all of it is refunded; to `failed` or `cancelled` only from `new` or `pending`. The request whose update
  moved the row to `paid` queues the notifications and integrations, with the form as the visitor saw it
  (`Forms::versionDocument()`), and logs `paid` on the submission. The submission's `paymentState` follows, and is
  written only by the payments service (`Submission::afterSave()` sets it on insert only).
- **Notifications.** `quick-forms/payments/webhook?gateway=…` turns Craft's token check off for itself from
  `beforeAction()`, which Craft 6's `LegacyAwarePreventRequestForgery` honours too. The gateway checks the
  signature (Stripe and Square HMAC, Mollie's signed events or a classic `id=tr_…` that is then fetched, PayPal's
  verify-webhook-signature) and returns a `WebhookNotice` naming a payment, a subscription or nothing. Each event is
  claimed once in `quickforms_paymentevents` (unique on gateway and event ID); a failed one can be sent again by the
  provider (503). The answer is 200, 400 (not genuine), 404 (provider off) or 503.
- **The scheduler.** `Plugin::runScheduled()` calls `Payments::reconcile()`: payments still waiting from the last 30
  days are asked about, and pages never paid are cancelled after 72 hours.
- **Card testing.** `Payments::check()` refuses to save a payment form without stored submissions, the honeypot,
  the time check (at least a second), the proof of work, a rate limit of 1–20 an hour, or with posts accepted
  without the script. `paymentsPerIp` (5 an hour) counts payments a connection starts, `paymentsPerForm` (100 an
  hour) the pages a form opens, and `Payments::MAX_ATTEMPTS` (5) the pages one payment opens.
- **Settings.** `Settings::$gateways` holds each provider's settings by handle in project config; a secret must be
  an environment variable reference (`Settings::validateGateways()`). The screen is `quick-forms/settings/payments`
  (admin changes only), with each provider's pinned API version and webhook URL.
- **Hosted pages.** Every provider's own page is used, with a redirect: no provider script on the site's pages, so
  they stay private and cacheable. Stripe's Payment Element and PayPal's JS SDK on the form itself are a possible
  later addition, as are refunds from the control panel and a choice of provider for visitors.
- **Recorded responses.** No provider account was connected while building this. `PaymentsTest` plays each
  provider's API back from responses shaped as their API references show (`tests/Support/FakeProvider.php`), with
  the provider's state changed by the test: paid, declined, expired, refunded in part and in full, a different
  amount, repeated, late and forged notifications, subscriptions. `PaymentsWebTest` posts notifications over HTTP on
  both versions. For end-to-end runs, put sandbox keys in environment variables and set the providers up on the dev
  site.
- **Checks.** `tests/browser/payments-check.mjs <site> <admin>` uses the Payments screen and adds a payment to a copy
  of the contact form in the builder, then sends the form as a visitor. Stripe's variables are left unset, so the
  payment stops before any request and the form says so; the submission's page shows it, with the reason. It raises
  the limit of payments per connection while it runs and puts the screen's settings back at the end.

## Privacy and accessibility (phase 11)

- **Who an address is.** `quickforms_people` holds a keyed hash (`Privacy::hash()`: HMAC-SHA256 of the lower-cased
  address, keyed from the site's security key) for every answer that is a whole email address, whatever the field
  type, with the submission, draft or caught post it's in (each a cascading foreign key). `Submission::afterSave()`,
  `Drafts::write()` and `Spam::store()`/`demote()` keep it current. `Privacy::find()` starts from it and adds
  payments by payer and emails by recipient or reply-to, so encrypted answers are found too.
- **Erase.** `Privacy::erase()` takes the address off consent records and payments first (they keep their wording,
  dates and amounts), hard-deletes the submissions through the elements service (files, notes, emails, calls and
  Craft's search index go with them), then deletes the other emails, the drafts with their pending files, the caught
  posts, every export of the forms concerned (a file made earlier could hold the person) and the hashes.
  `PrivacyTest` checks that no table, Craft's `searchindex` and `elements_sites` included, still has the address or
  its hash afterwards. The log keeps counts only.
- **Retention.** `retentionDays` is chosen when a form is made (`FormsController::actionCreate()`, or "nothing" for
  `storeData` off); `retentionUntil` deletes everything the day after a date. `Privacy::sweep()` runs from
  `Plugin::runScheduled()`, 200 submissions at a time, and then takes the hash off consent records whose submission
  has gone.
- **Encryption.** `services\Encryption`: AES-256-GCM through OpenSSL, values stored as
  `qfenc:v1:<key id>:<base64 iv|tag|cipher>` of their JSON. The key is `Settings::$encryptionKey`, an environment
  variable reference (`$QF_ENCRYPTION_KEY`, 32 bytes or more, `base64:` allowed); `$previousEncryptionKeys` lists
  older ones, comma-separated, for reading. A value is read by its own prefix and key id, whatever the form says
  now, and reads as null without its key. A field's `encrypt` setting encrypts its answers in submissions and caught
  posts; a form with any encrypted field also encrypts its emails' subject, bodies, reply-to and recipients, its
  calls' payloads and its reply notes. Saving such a form needs the key; posting to it without the key is refused
  rather than storing plain text. Encrypted fields stay out of the title, answer filters and the payer's email.
  `Encryption::rotate()` (`quick-forms/privacy/rotate-key`) writes every value made with another key again.
- **Deleted users.** `Elements::EVENT_BEFORE_DELETE_ELEMENT` notes a user's submissions (a hard delete would clear
  the link first) and `EVENT_AFTER_DELETE_ELEMENT` unlinks or deletes them, as `deletedUserSubmissions` says. Craft
  6 bridges both events.
- **The screen.** `quick-forms/privacy` (`PrivacyController`) needs "Search, export and erase personal data", which
  sits under "Manage Quick Forms settings". Its forms post to the screen's own address: on Craft 6, a form on a
  screen that a post rendered would otherwise go to that post's action.
- **Accessibility.** The builder's check (`builder/src/check.js`) adds wording that relies on position or shape,
  vague link text, choices without words and answers asked for twice (WCAG 1.3.3, 2.4.4, 1.3.1 and 3.3.7). Forms
  with a required field say once what the asterisk means. `tests/fixtures/forms/fields.json` (`fixtureFields`) has
  the field types the other fixtures lack, and `front-axe.mjs` checks it in each theme and, in the plain theme, at
  320 pixels for reflow. `docs/accessibility.md` is the conformance report: update it when the output changes.

## Multi-site, headless, conversational mode and surveys (phase 12)

- **Translations.** `services\Translations` keys each text by a UID and a property: `<field>.label`,
  `<field>.settings.<name>`, `<field>.options.<value>`, `<form>.settings.<name>`, `<page>.label`, and now
  `<notification>.subject` and `.body`. `forSite()` takes the site's own texts, then its language's, then the
  language alone; `forDocument()` gives the document in a site's language, and every path that renders or sends
  for a submission uses it (`Submit::submit()`, `Spam::promote()`, `Payments`' paid notification).
  `services\TranslationFiles` lists the texts with what each one is, for the screen
  (`TranslationsController`, "Edit forms") and for files: XLIFF 1.2 (read with `LIBXML_NONET`, and refused with a
  DOCTYPE, so no entity is ever expanded) and CSV (UTF-8 with a byte-order mark; a cell that a spreadsheet would
  take for a formula gets a `'` that is taken off again on import). A file fills in texts and replaces them; keys
  the form no longer has are counted and left out. Saving texts or a form clears GraphQL's cache
  (`Forms::changed()`).
- **Headless.** `services\Headless` is the only code behind both APIs: `schema()` (a whitelist of form settings,
  `Logic::spec()` rules, options without scores), `start()` (also behind the page script's context), `submit()` and
  `upload()`. A submit without a token is refused (400) unless the form has a captcha and its answer came; otherwise
  it's `Submit::submit()` with the token as `qf[stamp]`. Without a token, `captchaForStamp` lets the post through
  the early checks without a stamp, and `Spam::late()` then needs the captcha's yes: a captcha that can't be asked
  catches the post, where a page's post with a stamp would go through on its other checks.
  - The JSON endpoints are at `_quick-forms/headless/<action>` on both versions. Craft 5: a site URL rule to
    `HeadlessController`, with CSRF validation off. Craft 6 checks where every post comes from
    (`PreventRequestForgery`, by `Origin` and `Sec-Fetch-Site`), which refuses other origins and server-side
    clients, so `compat\craft6\HeadlessRoutes` registers Laravel routes with Craft's middleware groups without
    that check, as Craft 6's own GraphQL route does.
  - GraphQL: `gql\Types` makes the types through `craft\gql\GqlEntityRegistry` (both versions have it), and
    `gql\Schema` gives the queries, mutations and scopes. Craft 5 takes them through `craft\services\Gql`'s
    events. The Craft 6 adapter bridges only the scopes event (and validation and execution events), not queries
    or mutations, so `compat\craft6\GqlQuery` and `GqlMutation` go into Craft 6's `GqlQueries` and `GqlMutations`
    registries.
  - **Open item 8 (mutation scopes on the public schema).** Scopes are per form, `quickForms.<uid>:read` and
    `quickForms.<uid>:submit`, chosen like any other on a schema, the public one included. Tested on both versions
    (`HeadlessTest`): a schema without them has neither the queries nor the mutations, a read scope alone gives no
    mutations, and a form outside the scope reads as null and can't be started. Two things learned: without debug
    mode Craft 5 answers a field the schema lacks with empty data rather than an error, and both versions refuse a
    schema that hasn't the site's own scope ("Schema doesn't have access to the … site").
  - The client (`src/web/assets/client/quick-forms-client.js`) has its own SHA-256 for the proof of work, as the
    page script does, since `crypto.subtle` needs HTTPS. `tests/js/client.test.mjs` covers both transports with a
    fake `fetch`; `headless-check.mjs` runs it against the real sites.
- **One question at a time.** The `display` setting (or the `display` render option) marks the form
  `data-qf-conversation` and each row `data-qf-row`. `fields/conversation.js` groups rows into steps (a row that
  asks something, with the headings and text before it) and works inside `fields/pages.js`: Next asks the server
  to `validate` the page and keeps only the errors of the step's fields. Without the script every row shows.
- **Surveys.** The `scale` field type (`fields\Scale`) stores a number. Choice options take a `score`; when the form
  has `scoring` on, `Results::score()` works out `score` and `maxScore` from the fields that showed, on the server,
  and `Submit` keeps them in the submission's meta. `Results::of()` counts choice and scale answers in PHP, 1,000
  submissions at a time by ID, leaving out the trash; visitors' results are cached for two minutes by form version,
  with the post just sent added, and show only once `resultsMinimum` submissions exist. The control panel's Results
  screen needs "View submissions" and counts afresh.

## Form health, assistants and AI (phase 13)

- **Health.** `services\Health` keeps open problems in `quickforms_alerts` (one row per kind and subject, opened
  once and resolved once) and small values in `quickforms_state`. `check()` runs on every scheduler run: failed
  emails and integration calls of the last day, and the scheduler itself (late after an hour, also checked when the
  overview, the health screen or the widget opens). The slow checks run at most hourly: quiet forms (a form that usually gets at least
  seven submissions in the days looked at, now getting at most a fifth of its rate of the 28 days ending a week ago,
  well again from half) and the sender's SPF and DMARC. A new problem is emailed once to `alertRecipients`
  (`Alerts`); a resolved one isn't. `checks()` is the after-upgrade screen (tables, keys, volumes, payments,
  integrations, templates, live forms that render); after each install or update the overview points admins to
  it until they've seen it. `Overview` gives the figures, from
  the plugin's own rows. `console\controllers\HealthController` exits 1 when something needs attention;
  `test-submit` runs `Submit::dryRun()`, which checks answers as a post would and stores nothing.
- **MCP.** `mcp\Tools` holds every tool, with Craft 5's and Craft 6's `RequiresPermission` attributes side by side
  (each PHPStan config ignores the other's missing class). `compat\craft5\Mcp` and `compat\craft6\Mcp` register
  the class and hide a tool from a user without its permission or setting (`Tools::shows()`); `run()` checks the
  permission again, so a hidden tool called anyway is refused. `mcpWriteTools` and `mcpAnswers` are off by default
  and admin-only (`Settings::ADMIN_ONLY`). Forms made or changed by a tool are versions with the source `mcp`.
  `AssistantsTest` lists the tools for users with each permission.
- **WebMCP.** With `agentTool` on, the form gets `toolname` and `tooldescription`, and fields with instructions get
  `toolparamdescription`; never `toolautosubmit`, so the visitor sends it. The script answers an agent's submit
  with `respondWith()` and sends `qf[agent]=1`, kept as `meta.agent` only for such forms.
- **AI.** `services\Ai` is the only way to a provider. `problem()` says why AI can't be used (off first), and
  `ask()` checks it, the "Use AI" permission and the limits (under a mutex, in `quickforms_ai_usage` by day, user,
  site and feature), then calls the `ai\Generator`: `compat\craft6\ai\TaskGenerator` (Craft 6's AI tasks
  `quick-forms:build`, `:screen` and `:summarize`, registered with `AiTasks`) or `ai\HttpGenerator` (Craft 5, with
  the key from an environment variable; a compatible service's address must be HTTPS on a public address, pinned as
  integration calls are). Calls that failed for reasons outside the request (setup, key, model, quota, busy) aren't
  counted. Forms go out and come back as an `ai\Outline` with a strict JSON schema; `Outline::apply()` keeps the
  UIDs, settings and option values of fields that stay, keeps fields an outline can't describe, and checks the
  result with `Documents::check()`. Drafts and changes are only shown; saving is the person's (`AiController`, a
  new version with the source `ai`, the form off). `allowedFields()` is the allow-list for anything with answers
  (screening, summaries): the form's `aiFields`, never encrypted fields, files, signatures, payments or fields with
  fields inside. Screening runs after the other spam checks, for 15 seconds at most, and lets the post through
  without an answer. `AiTest` covers all of it with `Support\FakeGenerator`, and the request shapes of each
  provider with recorded HTTP.
- `cp.js` starts the inbox at once and listens on the document for the AI buttons, as Craft 6 puts a bridged
  screen's HTML in the page after the script has run.

## Importers, Commerce and the developer platform (phase 14)

- **Importers.** `importers\Importer` is the base of the four importers (`Formie`, `Freeform`, `WheelForm`,
  `ContactForm`); each reads the other plugin's tables through an `importers\Source` (`DatabaseSource` on a site,
  `tests\Support\FixtureSource` in tests) and gives `ImportedForm`s: a checked document, notes, the statuses the
  submissions had, and a closure that yields the submissions in batches. `services\Importers::run()` makes the forms
  (a taken handle gets a number), adds missing statuses, and keeps each submission in its own transaction through
  `Submit::import()`, which keeps the source's dates and sends nothing. `quickforms_imports` remembers what was
  imported by source key, so a second run brings only what's new, and a form deleted since is made again. A dry run
  does all the checks and keeps nothing. Twig the source evaluated becomes a placeholder where one says the same, and
  plain text with a note otherwise; Twig never runs on imported text. The CP screen
  (`controllers\ImportController`, admins only) queues the import as the `import` task; the console command runs it
  at once.
- **Fixtures.** `tests/fixtures/importers/*.json` are the lab's tables, captured by
  `php tests/fixtures/importers/capture.php ~/craft/qf-lab` (the lab has Formie, Freeform, Wheel Form and Contact Form
  with sample forms and submissions; see the lab's README). `ImportersTest` imports each and checks the counts
  against the source.
- **Commerce.** `commerce\Cart` is the only class that touches Commerce: the product types, the variants on sale
  with their price, and `add()`, which puts a variant into the visitor's cart under Commerce's order mutex.
  `fields\Product` ("Add to cart", offered only with Commerce) keeps the variant, how many, and its name, SKU and
  price as they were. Its value kind is `none`, so conditions and calculations don't see it. After a submission is
  kept, `Submit::addToCart()` adds each chosen product, with the other answers (not files, signatures, consents,
  hidden, payment or encrypted fields) as the line item's options and the form's name as its note, and keeps the
  order's number in `meta.cart`. `CartTest` runs where Commerce is installed (Craft 5); PHPStan for Craft 6 ignores
  Commerce's classes, as Commerce has no Craft 6 release yet, and `phpstan.neon` checks them.
- **Events and Twig.** The events, the Twig API and the console commands are listed for developers in
  `docs/developers.md`. Each event is fired only when something listens. `EventsTest` and `TwigApiTest` cover them;
  the Twig API is tested on a page of the test site (`tests/_craft/templates/qf/twig-api.twig`).
- **Scheduler.** `Plugin::scheduledTasks()` names each task; `runScheduledTask()` runs one, which each
  `quick-forms/schedule/<task>` command does, and `runScheduled()` runs them all in order and counts as the
  scheduler's run on the health screen.
- **Blitz.** `cache\Blitz` is the only class that knows Blitz's API, and does nothing when it isn't installed. The
  renderer tags each page with `quick-forms` and `quick-forms:<form ID>` and turns caching off for a page that shows a
  post's answer or a payment's outcome; `Forms::changed()` refreshes the form's tag. PHPStan reads
  `tests/phpstan/blitz.php` for the few Blitz classes it calls. Checked on the lab: the order page is tagged, and
  saving the form makes the page again with the change.

## Security, budgets and right-to-left languages (phase 15)

- **Security review.** Three read-only reviews covered every controller action, route, GraphQL resolver, MCP tool,
  importer, upload, outgoing request and payment step. Each finding was fixed with a test or accepted with a reason;
  the record, with the accepted ones, is `Quick Form security review.md` beside the development plan. What came of
  it:
  - an AI draft is always saved as a new form;
  - a notification's sender takes an environment variable only from an admin, and previews and test emails are
    checked as a save is;
  - files kept after a failed post count against the hourly limit, at most the field's `maxFiles`;
  - a product answer must be one the field sells;
  - payment forms can't let people change their answers, and an amount can't come from a hidden field;
  - the scanner, keys and payment providers are admin-only, and `allowPrivateWebhooks` comes only from the config
    file;
  - Teams messages escape Markdown, the address guard decodes IPv4 inside IPv6, and redaction ignores case;
  - `helpers\Bounded` caps unchecked answers in drafts and spam rows, and draft writes are capped per hour;
  - headless posts keep no user, and edit links lose their token in the email log and previews;
  - export profiles belong to their maker, restoring by import needs Delete forms, and the MCP read tool hides
    notifications and integrations from people who can't edit forms;
  - a provider's refusal is kept for the log, not shown, and unsigned Mollie notices are capped.
- **Markup everywhere.** `MarkupEverywhereTest` puts `Inert::PAYLOAD` (a script, an image with `onerror`, a link to
  `javascript:` and Twig) in every field type's label, instructions and options, in the answers, a note and an email.
  It crawls every control panel screen it can reach from the section (40 and more, and the slide-out) on Craft 5 and
  Craft 6, and the site's page, and fails if any of it runs or is drawn as markup. It found the edit page printing
  labels raw on Craft 5, whose field macros print `label` as HTML: `Compat::cpFieldLabel()` encodes them there.
- **Foreign keys.** `PluginLifecycleTest` uninstalls another plugin (Commerce on Craft 5; Craft 6's uninstall events
  and project config otherwise) and checks the plugin's foreign keys are all still there.
- **Budgets.** `BudgetsTest` renders a form of each field type and finds the scripts it loads as `modulesOf()` does;
  checks the queries of showing a form (5) and taking a post (40); and saves, shows and takes a form at the 500-field
  limit in time and with the same queries. Weights go to `.test-runs/front-weights.json` (`QF_WEIGHTS=1` prints the
  table); `docs/performance.md` publishes them with the 100,000-submission figures. `front.test.mjs` keeps every
  module together under 35 KB gzipped. The field limit stays at 500: PHP's default `max_input_vars` of 1,000 would
  drop answers above it.
- **Interface text.** `InterfaceTextTest` fails on text in a Twig template that doesn't go through `|t` (Twig tags,
  `{% js %}` blocks and code samples left out), and `builder.test.mjs` on text written into the builder's JSX; both
  were clean. On Craft 6 the slide-out's words now come from a `{% js at head %}` block (`inboxWords`), as Craft 6
  holds end-of-body scripts on its element index until `Craft.whenReady`, which never fires there: before, the
  slide-out was in English for everyone on Craft 6. `inbox-check.mjs` checks the words arrive on both.
- **Right-to-left.** Every stylesheet uses logical sides (`margin-inline-start`, `inset-inline-end`,
  `text-align: start`, `float: inline-end`), and `InterfaceTextTest` fails on a physical left or right. The slide-out
  opens from the left, with its shadow mirrored. In the builder, Alt+← and Alt+→ and the menu's "Move left" and
  "Move right" follow what's on screen (`onScreen()` in `model.js`). Text inputs and answers have `dir="auto"`, and
  paths and IP addresses are isolated with `<bdi>`, so a line in another script reads the right way. Checked with
  screenshots of a form, the builder and the slide-out with `dir="rtl"` and Craft's `rtl` body class.
- **Not covered.** No Craft Cloud sandbox was available; cached pages are covered by the Blitz lab and Craft 6.

## Setup and documentation (phase 16)

- **Setup.** `SetupController` shows five steps (`uploads`, `email`, `scheduler`, `import`, `form`) under
  `quick-forms/setup/<step>`, for "Manage Quick Forms settings". The first time such a person opens the section,
  `SectionController` sends them there; opening any step stores the plugin's version as `setupSeen` in
  `quickforms_state`, so it happens once. The overview links to it while it hasn't been seen, and the health screen
  always does. The uploads step posts to the settings' own save action, so it has the same checks (no volume with
  public URLs, no change where admin changes are off). The test email goes to the person who asked, from the site's
  sender, through `Compat::sendEmail()`; a failure is logged, never shown.
- **Fixes the documentation turned up.** Content spam services never get answers from encrypted fields, nor an email
  address or name from one (`Spam::post()`). Campaign Monitor resubscribes people who unsubscribed only when its new
  `resubscribe` setting is on, as Mailchimp never does. Klaviyo's subscribe setting says to put a condition on a
  consent field, which is what decides it. The importers note a Formie form whose fields, pages or notifications had
  conditions, and a Freeform form with rules (`freeform_rules_*`), since conditions aren't imported. Help texts now
  say that blocked IP addresses apply to every form, and that Friendly Captcha gets no IP address. A caught post on
  a payment form that's marked "Not spam" (`Spam::promote()`) becomes a submission whose payment is "Not started",
  with no notifications or integrations, since it never paid. Unfinished answers (`Drafts::savePartial()`) expire
  by the form's last day when it has one (`retentionUntil`), as its submissions do.
- **Docs.** `docs/README.md` is the index the store links to. Each page was checked against the code: bold
  interface terms, backticked names, console commands and permission names exist, and setting defaults match
  `models\Settings`.
- **Fresh sites.** A copy of the lab site with Quick Forms uninstalled moved from Formie by the docs alone: install,
  the setup's five steps (a test email reached the mail catcher), a dry run and an import from the import screen,
  the form on a page by `{{ quickForms() }}`, a visitor's post with a file and its notification, then Formie
  uninstalled. A Craft 6 site from the dev site's code, with an empty database and without the adapter, took the
  README's three commands, and `pages-check.mjs` passed on a saved HTML copy of a page with `fixtureOrder`. Only
  `composer require` from Packagist couldn't be followed as written: the package came from the local path repository.
- **Files chosen early.** The upload module takes the file input's name away when it loads, so a file chosen before
  then (a slow connection, or a test that's quick) was neither posted nor uploaded. `enhance()` now sends what the
  input already holds; `uploads-check.mjs` holds the module back while it chooses a file.

## Repository

The public repository is `wedevstudios-com/craft-quick-forms`, committed with the repository's own WeDevStudios
identity. Nothing is pushed or tagged without asking first.
