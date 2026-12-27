# Accessibility conformance report

This report covers **Quick Forms 1.0** against the **Web Content Accessibility Guidelines (WCAG) 2.2, levels A and
AA**. It lists every criterion of those levels, 55 in all; 4.1.1 Parsing was removed in WCAG 2.2.

The report was written on 27 December 2026, before the first release.

## What it covers

- **The forms the plugin prints on your site**, as the plugin ships them:
  - the plain theme, with its own stylesheet;
  - the Tailwind and Bootstrap themes, whose markup and classes the plugin prints and whose look comes from your
    site's own stylesheet;
  - every field type, single and multi-page forms, the review step, error messages, success messages, saved
    answers, uploads and signatures.
- **The plugin's control panel screens**, which are part of Craft's control panel: the forms, the builder,
  submissions, emails, exports, integrations, payments, the privacy centre and the settings.

A form is only part of a page: the page around it, its title, its navigation, its language and its colours outside
the form are your site's. Where a criterion depends on them, the result says **"The site's part"**.

Your own templates, CSS and wording can change any of these results. The plugin can't check what you change.

## How it was checked

- **Automated checks with axe-core 4.14.1** (rule sets wcag2a, wcag2aa, wcag21a, wcag21aa, wcag22aa and best
  practices), on Craft 5 and Craft 6, at 1280 and 390 CSS pixels:
  - the front end: 39 states on each version, across the three themes and four forms (the contact form, a form of
    three pages with a repeater, rules and a review step, a form with uploads and a signature, and a form with
    every remaining field type). The states include errors shown by the script and errors from a post without
    JavaScript. **None had a violation of any impact.** Colour and target-size rules apply to the plain theme only,
    because the other two take their look from your site;
  - the control panel: 29 screens on each version, in light mode. **None had a serious or critical violation.**
- **A width of 320 CSS pixels**, for every state of the form with every field type in the plain theme: the page
  doesn't scroll sideways.
- **Scripted browser checks** of the builder, pages, uploads, notifications, the inbox, integrations, payments and
  the privacy centre. They use the keyboard where people do: focus moves, the Escape key, the builder's keyboard
  alternative to dragging, and the erase dialog opened with Enter.
- **Tests on the server** of labels, fieldsets and legends, descriptions, error links and the required-field note.
- **A review of the markup and scripts** for what tools can't judge: wording, focus order, timing and motion.

**Not done yet:** tests with screen readers and with people with disabilities. Automated tools find only part of
what WCAG asks for. Each result below says what it rests on.

## Results

These words describe each result:

- **Supports:** the default output meets the criterion.
- **Partially supports:** some parts don't meet it; the remarks say which.
- **Not applicable:** the forms have nothing the criterion is about.
- **The site's part:** the criterion is about the page around the form.

### Level A

| Criterion | Result | Remarks |
| --- | --- | --- |
| 1.1.1 Non-text Content | Supports | The signature pad is an image named by its label and by its state ("empty" or "signed"); a typed name always works in its place. Uploaded files are listed by name. Forms have no other images or icons. |
| 1.2.1 Audio-only and Video-only (Prerecorded) | Not applicable | Forms have no audio or video. |
| 1.2.2 Captions (Prerecorded) | Not applicable | As above. |
| 1.2.3 Audio Description or Media Alternative (Prerecorded) | Not applicable | As above. |
| 1.3.1 Info and Relationships | Supports | Each input has a `label`. Groups, choices, addresses and consent sit in a `fieldset` with a `legend`. Instructions and errors are linked with `aria-describedby`. Required fields carry `required`. Tables of items have column headers. The error summary is a list of links. |
| 1.3.2 Meaningful Sequence | Supports | The reading order of the markup is the visual order; rows and columns stack in order on narrow screens. |
| 1.3.3 Sensory Characteristics | Supports | No instruction of the plugin's own relies on shape, place or colour. The builder warns when a form's wording does, such as "the round button on the right". |
| 1.4.1 Use of Color | Supports | Errors are written out and start with "Error:" for screen readers. Required fields have an asterisk, explained once above the fields. Links in the plain theme keep their underline. |
| 1.4.2 Audio Control | Not applicable | Forms play no sound. |
| 2.1.1 Keyboard | Supports | All controls are native buttons, inputs and links. A signature can be typed instead of drawn. Items of a repeater or table are added and removed with buttons. |
| 2.1.2 No Keyboard Trap | Supports | Nothing in the form holds focus. Captcha frames from other services can be left with Tab. |
| 2.1.4 Character Key Shortcuts | Not applicable | The front end has no keyboard shortcuts. |
| 2.2.1 Timing Adjustable | Supports | A form has no time limit while someone fills it in. The minimum time of the spam checks makes a post wait, never fail. Files sent before the form is posted are kept for 24 hours by default, beyond the criterion's 20-hour exception; the setting can be lowered to one hour, which you shouldn't do. Resume links last for days. |
| 2.2.2 Pause, Stop, Hide | Not applicable | Nothing moves, blinks or updates on its own. |
| 2.3.1 Three Flashes or Below Threshold | Not applicable | Nothing flashes. |
| 2.4.1 Bypass Blocks | The site's part | A form is one block of a page; skip links belong to the page. |
| 2.4.2 Page Titled | The site's part | The page's title is your template's. The pages of a multi-page form are steps within one page, each with its own heading. |
| 2.4.3 Focus Order | Supports | Focus follows the reading order. After an invalid post, focus moves to the error summary; after a page change, to the new page's heading; after a good post, to the success message; after an item is added or removed, to the item or the list. |
| 2.4.4 Link Purpose (In Context) | Supports | The error summary's links say which field and what is wrong. The builder warns when a form's own text has a link that says only "here" or "more". |
| 2.5.1 Pointer Gestures | Supports | Only the signature pad takes a path, and typing a name works in its place. |
| 2.5.2 Pointer Cancellation | Supports | Native buttons act when the pointer is released. |
| 2.5.3 Label in Name | Supports | Each control's name begins with its visible label. A Remove button adds the item's name after its visible text. |
| 2.5.4 Motion Actuation | Not applicable | Nothing responds to moving the device. |
| 3.1.1 Language of Page | The site's part | The page's `lang` is your template's. The form's own texts follow the site's language. |
| 3.2.1 On Focus | Supports | Focus never submits a form, opens a window or moves to another page. |
| 3.2.2 On Input | Supports | Choosing an answer never submits the form. Conditions show or hide fields in place, after the control that changed them, without changing the context. |
| 3.2.6 Consistent Help | The site's part | Forms have no help mechanism of their own; contact details on your pages are your site's. |
| 3.3.1 Error Identification | Supports | Each error is shown as text beside its field and in the summary at the top, and the field is marked `aria-invalid`. Errors are the same with or without JavaScript. |
| 3.3.2 Labels or Instructions | Supports | Every field has a label; the builder warns when one is missing or hidden behind a placeholder. Upload fields say which files they take and how large. A note above the fields says what the asterisk means. |
| 3.3.7 Redundant Entry | Supports | Answers stay when people go back a page, after an error, and in saved drafts. The review step shows them instead of asking again. The builder warns when a form asks for the same answer twice. |
| 4.1.2 Name, Role, Value | Supports | The form uses native controls. The progress bar is a labelled `progress` element. The signature pad and the error summary have names; disabled buttons say so with `aria-disabled`. |

### Level AA

| Criterion | Result | Remarks |
| --- | --- | --- |
| 1.2.4 Captions (Live) | Not applicable | Forms have no audio or video. |
| 1.2.5 Audio Description (Prerecorded) | Not applicable | As above. |
| 1.3.4 Orientation | Supports | Nothing locks the orientation. |
| 1.3.5 Identify Input Purpose | Supports | Fields can carry `autocomplete` values. Starter forms set them. The builder suggests the value for fields whose label says what they ask for, such as name, email, phone and postcode. |
| 1.4.3 Contrast (Minimum) | Supports | The plain theme's text, errors and buttons pass. With the Tailwind and Bootstrap themes, the colours are your site's. |
| 1.4.4 Resize Text | Supports | The plain theme sizes text in `rem` and doesn't fix heights, so text can grow to 200%. |
| 1.4.5 Images of Text | Not applicable | Forms have no images of text. |
| 1.4.10 Reflow | Supports | At 320 CSS pixels, rows stack and nothing scrolls sideways (tested). |
| 1.4.11 Non-text Contrast | Supports | In the plain theme, input borders (#6b6b6b, 5.3:1 on white), checkboxes, radio buttons and the focus outline (#1f5fbf) have at least 3:1 contrast with what is around them. |
| 1.4.12 Text Spacing | Supports | No text box has a fixed height, so wider spacing doesn't cut text off. |
| 1.4.13 Content on Hover or Focus | Not applicable | Forms show nothing on hover or focus alone. |
| 2.4.5 Multiple Ways | The site's part | This is about how people find pages. |
| 2.4.6 Headings and Labels | Supports | The error summary, pages and review step have headings. Labels are your wording; the builder warns about missing and duplicate labels on a page and about skipped heading levels. |
| 2.4.7 Focus Visible | Supports | The plain theme draws a 3-pixel outline on focus. The Tailwind and Bootstrap themes use the frameworks' focus styles. |
| 2.4.11 Focus Not Obscured (Minimum) | Supports | Forms have nothing fixed or sticky that could cover the focus. A sticky header on your page could. |
| 2.5.7 Dragging Movements | Supports | Only the signature is drawn, and typing works in its place. Nothing else needs dragging. |
| 2.5.8 Target Size (Minimum) | Supports | Buttons and inputs in the plain theme are at least 24 by 24 pixels. Checkboxes and radio buttons are 20 pixels, with spacing that meets the criterion, and their labels take the click too. |
| 3.1.2 Language of Parts | The site's part | Forms are in one language at a time. Mixed-language wording is your text. |
| 3.2.3 Consistent Navigation | The site's part | This is about navigation across pages. Within a form, Back, Next and Send stay in the same place. |
| 3.2.4 Consistent Identification | Supports | The same functions have the same names throughout the form: Next, Back, Send, Remove and Add. |
| 3.3.3 Error Suggestion | Supports | Messages say what to enter: the format, the limit, the file types or the number of choices. |
| 3.3.4 Error Prevention (Legal, Financial, Data) | Partially supports | Turn on a form's review step and people can check and change their answers before sending. It is off by default; turn it on for forms that make a commitment. Payments are confirmed on the provider's own page. The site's wording decides what a form commits people to. |
| 3.3.8 Accessible Authentication (Minimum) | Not applicable | Forms don't sign people in. Of the captchas, hCaptcha can ask for a picture puzzle; the builder says so and suggests Turnstile, Friendly Captcha or reCAPTCHA v3, which don't. |
| 4.1.3 Status Messages | Supports | Sending, checking and saving answers, and files being sent, sent, removed or refused, are announced in the form's `role="status"` region without moving focus. The message with a resume link is a `role="status"` region too. Errors after a post move focus to the summary instead. |

## The control panel

The plugin's screens follow Craft's control panel and use its components. Axe finds nothing serious or critical on
any of them, on Craft 5 or Craft 6. The builder:

- moves fields with the keyboard as well as by dragging (2.1.1, 2.5.7);
- keeps field settings in a panel beside the form, reached by Tab;
- announces moves and changes in a live region (4.1.3);
- undoes and redoes with buttons as well as Ctrl or Cmd shortcuts;
- uses single-key shortcuts (M to move, Delete to remove) only while a field has focus, as 2.1.4 allows.

Slide-outs return focus to the link that opened them, and Escape closes them. The privacy centre posts a person's
address instead of putting it in the URL, announces what a search found, and asks for the address to be typed
again before an erase.

## Known gaps

- **The review step is off by default** (3.3.4). Turn it on for forms that order, book, pay or sign people up to
  something.
- **The hCaptcha puzzle** can block people who can't solve it. Choose a captcha that doesn't ask for one.
- **The Tailwind and Bootstrap themes** take their colours, sizes and focus styles from your site, so those
  criteria depend on your stylesheet.
- **No screen reader or user testing yet.** Please report anything that stops someone filling in a form.
