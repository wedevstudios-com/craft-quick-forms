# Forms in your templates

This page covers how to put a form on a page, change how it looks, and what the front-end script does. The full
Twig API and the events are in [developers.md](developers.md).

## Put a form on a page

Use the form's handle:

```twig
{{ quickForms('contact') }}
```

This does the same:

```twig
{{ craft.quickForms.render('contact') }}
```

A form that doesn't exist, is off or is in the trash prints nothing. To show something else then, check first:

```twig
{% if craft.quickForms.form('contact') %}
  <h2>Contact us</h2>
  {{ quickForms('contact') }}
{% endif %}
```

The form shows in the current site's language, where it has translations. You can put the same form on a page
more than once. Each copy gets its own IDs.

The plugin adds its script and stylesheet to the page the way Craft adds other asset bundles, so your layout needs
a normal `<head>` and `<body>`.

## Options

Both functions take the same options:

```twig
{{ quickForms('contact', {
  theme: 'bootstrap',
  classes: {button: 'btn btn-dark'},
  templates: '_my-forms',
}) }}
```

| Option | What it does |
|---|---|
| `theme` | `plain`, `tailwind` or `bootstrap`. The default is the theme in the plugin's settings |
| `classes` | Class names by part, in place of the theme's |
| `templates` | A folder in your templates folder with your own form templates |
| `includeCss` | Whether to load the plain theme's stylesheet. The default is the plugin's setting. The other themes never load it |
| `includeJs` | `false` leaves out the front-end script. Read [Turning off the CSS or the script](#turning-off-the-css-or-the-script) first |
| `display` | `standard` or `conversational` (one question at a time), whatever the form's own setting says |

Developers can also change options from code with the `beforeRender` event. See [developers.md](developers.md).

## Themes

A theme is a map of class names, one for each part of a form.

- **Plain** uses the plugin's `qf-` classes and its small stylesheet.
- **Tailwind** uses Tailwind CSS classes. Your site has to build or load Tailwind.
- **Bootstrap** uses Bootstrap classes. Your site has to load Bootstrap.

Choose the default under Forms, then Settings, or with `theme` in [the config file](install.md#the-config-file).

Tailwind only builds the classes it finds in the files it scans. The classes of the `tailwind` theme are in
`vendor/wedevstudios/craft-quick-forms/src/services/Themes.php`, so add that file to the sources Tailwind scans.

### Changing classes

Give the parts you want to change. A value takes the place of the theme's classes for that part; it isn't added to
them. Parts you leave out keep the theme's classes.

```twig
{{ quickForms('contact', {
  theme: 'tailwind',
  classes: {
    input: 'block w-full border px-3 py-2',
    button: 'px-5 py-2 font-semibold border',
  },
}) }}
```

Common parts are `root`, `form`, `row`, `field`, `label`, `help`, `error`, `input`, `textarea`, `select`,
`choice`, `button`, `secondaryButton`, `summary` and `success`. The full list is `PARTS` in
`src/services/Themes.php`.

Keep a class that hides content visually in `visuallyHidden`. It hides the spam trap field and text meant for
screen readers.

### Styling the plain theme

Every rule in the plain stylesheet is inside `:where()`, so any rule of your own wins. You can also set its
variables:

```css
.qf-root {
  --qf-text: #111;
  --qf-muted: #444;
  --qf-border: #666;
  --qf-error: #a11;
  --qf-success: #165c2c;
  --qf-focus: #1d4ed8;
  --qf-radius: 2px;
}
```

The default colours meet WCAG 2.2 AA contrast on white. Check your own. See [accessibility.md](accessibility.md).

## Overriding templates

The form's templates are in the plugin's `src/templates/_front/`. To change one, copy it to
`templates/_quick-forms/` in your project, with the same name. A template you don't copy stays the plugin's.

| File | What it draws |
|---|---|
| `form.twig` | The form |
| `field.twig` | One field, with its label, instructions and error |
| `inputs/*.twig` | The input of each kind of field |
| `success.twig` | What replaces the form after it's sent without the script, and after paying |
| `results.twig` | A poll's results |

To use other templates for one form only, put them in a folder of your own and name it:

```twig
{{ quickForms('contact', {templates: '_my-forms'}) }}
```

With this, `_my-forms/field.twig` is used if it exists. Otherwise the usual template is.

Keep these things when you change a template:

- the `data-qf-…` attributes, which the script uses to find the parts;
- `formAttributes`, `hiddenInputs` and the other attribute strings, printed with `|raw` as the originals do;
- the field named `qf[url]`, hidden. It's a spam trap: a post that fills it in counts as spam;
- labels, legends, error messages and the error summary. See [accessibility.md](accessibility.md).

With the script, the success message and a poll's results are built in the browser, so changes to `success.twig`
and `results.twig` don't show there. Their classes still apply.

After a plugin update, compare your copies with the plugin's templates.

## Turning off the CSS or the script

To style the plain theme yourself, turn off "Include the plain theme's stylesheet" in the settings, or for one
form:

```twig
{{ quickForms('contact', {includeCss: false}) }}
```

`includeJs: false` leaves the script out:

```twig
{{ quickForms('contact', {includeJs: false}) }}
```

Without the script, the form behaves as it does for a visitor without JavaScript. By default such posts go to the
spam folder. Read [Forms without JavaScript](#forms-without-javascript) before you use this.

## What the script does

Each page with a form loads one small ES module with no dependencies. It:

- asks the server for a start token when the visitor first moves into the form;
- solves the form's proof of work while the visitor fills it in;
- sends the form without loading a new page;
- shows errors next to fields and in a summary, and moves the focus to it;
- counts views of the form for its funnel, without cookies.

It loads more modules only when a form needs them: pages, conditions and calculations, repeaters and tables,
uploads, signatures, pre-filling and captchas. Nothing loads on pages without a form. The sizes are in
[performance.md](performance.md).

If you add a form to the page later, for example by Ajax, enhance it:

```js
window.QuickForms.init();
```

The HTML you load has to bring the script with it, or the page must have loaded it already.

If a form's captcha waits for consent, call this from your cookie banner once the visitor agrees:

```js
window.QuickForms.consent();
```

See [spam.md](spam.md) for captchas and [caching.md](caching.md) for cached pages.

## Forms without JavaScript

A form posts to the page it's on, and that page shows the errors or the success message.

Some things need the script:

- **Spam checks.** The script fetches the start token and solves the proof of work. A post without them goes to the
  spam folder, unless you turn on "Accept posts from browsers without JavaScript" in the form's spam protection
  settings. Then such posts skip the time trap and the proof of work.
- **Payments and captchas.** Forms that take payments need the script. So do forms with a captcha.
- **Conditions and calculations.** They don't update as the visitor types. The server works them out when the form
  is sent. A field or page that a condition hides at first stays hidden.
- **Repeaters and tables** show their least number of items, and at least one. Visitors can't add more.
- **Signatures** can be typed, not drawn.

A form with several pages, or shown one question at a time, shows everything at once.

## Other Twig functions

`craft.quickForms.forms()` lists the forms that are on:

```twig
<ul>
  {% for form in craft.quickForms.forms() %}
    <li>{{ form.name }}</li>
  {% endfor %}
</ul>
```

There are also `craft.quickForms.publicSubmissions()` and `craft.quickForms.publicSubmissionCount()`, for forms
whose submissions may show on the site. [developers.md](developers.md) describes them all.

If your front end draws the forms itself, see [headless.md](headless.md).

## Right-to-left languages

Forms mirror in right-to-left languages. The plain stylesheet uses logical properties (`margin-inline-start` and
so on), so it follows the direction of your page. Set it in your layout:

```twig
<html lang="{{ currentSite.language }}" dir="{{ craft.app.locale.orientation }}">
```

Text inputs and textareas take the direction of what the visitor types (`dir="auto"`).

The plugin's own texts on forms come in English, German, Spanish, French and Dutch. Translate your forms' labels and
messages on each form's Translations screen.
