# Performance

Quick Forms loads only the form a page shows, and only the script that form needs. The figures below are budgets:
the test suite fails when they are exceeded, on Craft 5 and Craft 6 and on PostgreSQL, MySQL and MariaDB. The
times were measured on a developer laptop (Apple silicon) and are given for comparison, not as a promise for every
server.

## What a page with a form loads

Every page with a form loads the core script, **6.9 KB** gzipped, and the plain theme's stylesheet, **2.3 KB**
gzipped (not loaded with the Tailwind or Bootstrap theme, or when you turn the plugin's CSS off). A form loads a field's extra script only when
it has that field, as a module, after the page has loaded. Nothing loads on pages without a form.

| Field type | Script in all (gzipped) | Extra modules | Markup of the field |
|---|---|---|---|
| Text, paragraph, email, number, phone, website, date | 6.9 KB | — | 0.7–1.1 KB |
| Dropdown, radio buttons, checkboxes | 6.9 KB | — | 1.3–1.6 KB |
| Scale | 6.9 KB | — | 2.5 KB |
| Consent, hidden, heading, text block | 6.9 KB | — | 0.2–1.0 KB |
| Group | 6.9 KB | — | 1.6 KB |
| Payment, product | 6.9 KB | — | 0.6–1.0 KB |
| Repeater, table | 8.6 KB | items | 2.8–4.0 KB |
| File upload | 9.3 KB | uploads | 1.7 KB |
| Signature | 8.4 KB | signature | 2.0 KB |
| Calculation, or any field with conditions | 16.1 KB | rules, logic | 1.4 KB |
| Several pages, saving for later, changing answers by link, conversational | +8.9 KB | pages, prefill, conversation | — |
| Pre-filling from the address, or noting where visitors came from | +1.2 KB | prefill | — |
| A captcha | +2.1 KB, plus the captcha service's own script | captcha | — |

The budgets are **30 KB** of script, gzipped, for a form with any one kind of field, **35 KB** for a form that
uses every module (32.6 KB today), and **6 KB** of markup per field.
`tests/Integration/BudgetsTest.php` renders a form with each field type, finds the modules it asks for as the
script does, and checks both; `QF_WEIGHTS=1` prints this table from the build.

## Database queries

| | Budget | Measured |
|---|---|---|
| Showing a form on a page | 5 | 2 |
| Taking a submission (stored, with a notification queued) | 40 | 9–29 |
| The submissions index in the control panel, however many rows it shows | 30 | 21 (Craft 5), 24 (Craft 6) |

Notifications, integrations and what follows a payment run in the queue, not while the visitor waits. A form that
asks AI to screen posts waits for the answer, up to 15 seconds, and takes the post if none comes.

## A form at the field limit

A form can have **500 fields** at most. Above that, PHP's default `max_input_vars` of 1,000 would silently drop
answers from posts (checkboxes, repeaters and tables send several values each), which is how other form plugins
have lost data. A form with 500 fields over five pages:

| | Budget | Craft 5, PostgreSQL | Craft 5, MySQL | Craft 6, MariaDB |
|---|---|---|---|---|
| Checking the form | 500 ms | 8–27 ms | 23 ms | 25 ms |
| Saving it | 2 s | 36–63 ms | 45 ms | 53 ms |
| Showing it (230 KB of markup) | 2 s, 5 queries | 34–71 ms, 2 queries | 68 ms, 2 queries | 61 ms, 2 queries |
| Taking a submission | 3 s, 40 queries | 16–43 ms, 13–21 queries | 42 ms, 21 queries | 23 ms, 9 queries |

## 100,000 submissions

`QF_BENCH=1 vendor/bin/pest tests/Bench` copies a submission to 100,000 rows and times the submissions index, its
filters and an export against budgets. Times in milliseconds (2026-12-26):

| | C5 pgsql | C5 mysql | C5 mariadb | C6 pgsql | C6 mysql | C6 mariadb | Budget |
|---|---|---|---|---|---|---|---|
| Index page (100 rows, over HTTP) | 217 | 328 | 297 | 372 | 661 | 571 | 1,500 |
| Index count (over HTTP) | 179 | 445 | 320 | 332 | 522 | 372 | 1,000 |
| Newest first | 44 | 124 | 120 | 49 | 130 | 534 | 750 |
| A status | 35 | 64 | 60 | 42 | 56 | 61 | 300 |
| An answer equals | 100 | 427 | 1,021 | 133 | 260 | 1,038 | 1,500 |
| A page far in | 85 | 136 | 129 | 184 | 269 | 326 | — |
| Export, slowest step of 1,000 | 122 | 145 | 105 | 224 | 456 | 123 | — |
| Export, all 100,000 (seconds) | 8.5 | 8.6 | 6.4 | 10.9 | 22.1 | 9.3 | — |

Exports run in steps of 1,000 submissions in the queue, each well inside Craft Cloud's 15-minute limit, and carry
on from where they stopped if a step is interrupted. With a million submissions on PostgreSQL the index page took
2.4 s and the export 204 s, its last steps no slower than its first.

## The form builder

The builder is one script of at most **135 KB** (40 KB gzipped) and a stylesheet of at most 20 KB, loaded only on
the builder's screens. `tests/js/builder.test.mjs` checks both.
