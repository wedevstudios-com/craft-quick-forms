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
| Accessibility of forms on site pages, each theme, with and without the script | `node tests/a11y/front-axe.mjs http://localhost:8080` |
| Spam checks in a real browser: a person passes, planted bots are caught | `node tests/browser/spam-check.mjs http://localhost:8080` |
| The captcha module in a browser, with the captchas' scripts faked (no server needed) | `node tests/browser/captcha-check.mjs` |
| The builder by keyboard alone, drag and drop, the history, limited users, and axe on each of its states | `QF_DEV_PASSWORD=… node tests/browser/builder-check.mjs http://localhost:8080 qf-admin qf-editor [--dark]` |

The form pages of the test site (`tests/_craft/templates/qf`) are linked into both development sites by
`php tests/dev-site update craft5|craft6`: `/qf/form?form=fixtureContact&theme=bootstrap` shows a form in a theme.
The same command imports two forms made from the contact fixture: `fixtureContact`, which takes posts without
JavaScript, for `front-axe.mjs`, and `fixtureSpam`, with the default spam checks and a message for what they catch,
for `spam-check.mjs`.

`QF_TEST_DB` is `pgsql`, `mysql` or `mariadb`. A run installs Craft, Commerce (Craft 5) and the plugin into the test
database, then the seed project, in about a second. `QF_TEST_FRESH=0` reuses the last install while iterating.

Integration tests run in a transaction that is rolled back. A test that sends requests to the test web server
(`Support\Web`) calls `withoutTransaction()` first, because the server only sees committed rows, and cleans up after
itself (`asUser()` does for users). Tests never reach the internet: `Compat::$httpHandler` refuses any request that
wasn't recorded.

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
  before the next key press, because a card moved to another row is drawn again.
- **Size budget:** `builder.js` at most 80 KB (25 KB gzipped), `builder.css` at most 20 KB, checked by
  `tests/js/builder.test.mjs`. At phase 4 they're about 55 KB (19 KB gzipped) and 10 KB.
- **Preview:** the server renders the unsaved document in the plain theme as a whole page, shown in a frame with
  `sandbox=""` (no scripts, no posts) at three widths. Testing conditions in the preview comes with conditions, in
  phase 5.
- **Colours:** Craft 6's control panel variables (`--c-text-default`, `--c-surface-raised`, …) first, then Craft 5's,
  then fixed values, so the builder follows Craft 6's dark theme.
- Decided with the mockups: field settings in a panel on the right; a submission opens both in a slide-out and on its
  own page (phase 8); the only dashboard widget is a small "Needs attention" one (phase 13).

## Repository

The public repository is `wedevstudios-com/craft-quick-forms`, committed with the repository's own WeDevStudios
identity. Nothing is pushed or tagged without asking first.
