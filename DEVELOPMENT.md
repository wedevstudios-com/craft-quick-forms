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
  `qf-lab/fixtures/README.md`. The main dev sites stay free of other form plugins' data.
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

## Repository

The public repository is `wedevstudios-com/craft-quick-forms`, committed with the repository's own WeDevStudios
identity. Nothing is pushed or tagged without asking first.
