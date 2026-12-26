/**
 * The builder's accessibility check: what in a form makes it harder for some people to fill in. It never stops a
 * save; each finding says what to change, and some can be fixed in one click.
 *
 * A finding is `{ id, uid, message, params, fix }`: `uid` is the field it's about (or null for the form), `message`
 * the English text the builder translates, and `fix` a change to make to the field, when there's one.
 */
import { fieldsOf } from './model.js';

/** Labels and handles that say what a one-line answer is, with the `autocomplete` value that matches. */
const PURPOSES = [
  [/\b(first|given|fore)\s*name\b|^first_?name$|^given_?name$|^firstname$/i, 'given-name'],
  [/\b(last|family)\s*name\b|\bsurname\b|^last_?name$|^family_?name$|^lastname$/i, 'family-name'],
  [/^(your\s+|full\s+)?name$|^fullName$/i, 'name'],
  [/\b(company|organi[sz]ation|employer)\b/i, 'organization'],
  [/\bjob\s*title\b/i, 'organization-title'],
  [/\b(post\s*code|postcode|zip(\s*code)?|postal\s*code)\b/i, 'postal-code'],
  [/\b(street\s*)?address\b/i, 'street-address'],
  [/\b(town|city)\b/i, 'address-level2'],
  [/\bcountry\b/i, 'country-name'],
  [/\b(e-?mail)\b/i, 'email'],
  [/\b(phone|telephone|mobile)\b/i, 'tel'],
  [/\b(date of birth|birthday)\b/i, 'bday'],
];

/** Wording that only colour carries. */
const COLOUR_ONLY = /\b(in|marked|shown in|highlighted in|coloured|colored)\s+(red|green|blue|yellow|orange|grey|gray)\b|\b(red|green)\s+(fields?|options?|items?|ones|boxes|answers)\b/i;

/** Marks a message for translation: the builder translates it when it shows the finding. */
const msg = (text) => text;

/** Types whose input takes `autocomplete`. */
const AUTOCOMPLETE_TYPES = ['text', 'email', 'phone', 'website'];

export function check(doc) {
  const findings = [];
  const add = (id, uid, message, params = {}, fix = null) => findings.push({ id: `${id}:${uid ?? 'form'}`, uid, message, params, fix });
  const items = fieldsOf(doc);

  const labels = new Map();
  let headingLevel = 1;
  for (const { field, page } of items) {
    const label = String(field.label ?? '').trim();
    const name = label || field.handle;
    const settings = field.settings ?? {};

    if (label === '') {
      add('label', field.uid, msg('“{name}” has no label.'), { name });
    }
    if (field.hideLabel && settings.placeholder) {
      add('placeholder', field.uid, msg('“{name}” shows only a placeholder, which disappears as people type. Show its label.'), { name }, { hideLabel: false });
    }
    if (AUTOCOMPLETE_TYPES.includes(field.type) && (settings.autocomplete ?? '') === '') {
      const purpose = PURPOSES.find(([pattern]) => pattern.test(label) || pattern.test(field.handle))?.[1]
        ?? { email: 'email', phone: 'tel', website: 'url' }[field.type];
      if (purpose) {
        add('autocomplete', field.uid, msg('“{name}” doesn’t say what it asks for, so browsers can’t fill it in.'), { name, value: purpose }, { settings: { autocomplete: purpose } });
      }
    }
    const words = [label, field.instructions, settings.text, ...(settings.options ?? []).map((option) => option.label)].join(' ');
    if (COLOUR_ONLY.test(words)) {
      add('colour', field.uid, msg('“{name}” uses colour alone to say something. Say it in words too.'), { name });
    }
    if (field.type === 'heading') {
      const level = Number(settings.level ?? 2);
      if (level > headingLevel + 1) {
        add('heading', field.uid, msg('The heading “{name}” skips a level. Use level {level} here.'), { name, level: headingLevel + 1 }, { settings: { level: headingLevel + 1 } });
      }
      headingLevel = Math.min(level, headingLevel + 1);
    }
    if (label !== '' && field.type !== 'heading' && field.type !== 'paragraph' && field.type !== 'hidden') {
      const key = `${page}:${label.toLowerCase()}`;
      if (labels.has(key)) {
        add('duplicate', field.uid, msg('Two fields on one page are called “{name}”. Screen reader users can’t tell them apart.'), { name });
      }
      labels.set(key, true);
    }
  }

  if (doc.settings?.captcha === 'hcaptcha') {
    add('captcha', null, msg('hCaptcha can ask people to solve picture puzzles, which some can’t. Turnstile, Friendly Captcha and reCAPTCHA v3 don’t.'));
  }

  return findings;
}
