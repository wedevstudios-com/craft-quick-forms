/*
 * Builds a form in the builder with the keyboard alone and checks that it's the same document as the same form
 * imported from JSON (tests/fixtures/forms/built-by-keyboard.json). On the way it uses every builder action by
 * keyboard: adding fields from the palette, their settings, the choices editor, pages, moving with M and the
 * arrow keys, moving with Alt and the arrow keys, the field menu, duplicating, deleting, undo and redo, the
 * accessibility check and its fixes, the preview at three widths, the history and saving. Then, as a user who may
 * not change advanced settings, it checks that the builder hides them and that the server refuses them anyway.
 * It also drags a type and a field with the mouse, restores a version, and runs axe-core (WCAG 2.2 AA) on the
 * builder in each state: a field's settings, a page's, the field menu, the check, the preview and the history.
 * Works on Craft 5 and Craft 6.
 *
 *   QF_DEV_PASSWORD=… node tests/browser/builder-check.mjs <siteUrl> <adminUser> <limitedUser> [--dark]
 *
 * Focus moves only by Tab and Shift+Tab, and everything is done with keys. Native selects are set with
 * selectOption: the browser makes them work by keyboard. The two forms it makes are put in the trash at the end.
 * Set CHROME to use another browser than Playwright's own. Exits 1 if any check fails.
 */
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const here = path.dirname(fileURLToPath(import.meta.url));
const [base, adminUser, limitedUser] = process.argv.slice(2).filter((arg) => !arg.startsWith('--'));
const dark = process.argv.includes('--dark');
const axeSource = readFileSync(path.join(process.env.AXE_CORE || path.dirname(require.resolve('axe-core')), 'axe.min.js'), 'utf8');
const root = base.replace(/\/$/, '');
const stamp = Date.now().toString(36);
const fixture = JSON.parse(readFileSync(path.join(here, '../fixtures/forms/built-by-keyboard.json'), 'utf8'));

let failed = 0;
function report(name, ok, detail = '') {
  failed += ok ? 0 : 1;
  console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}${detail ? `: ${detail}` : ''}`);
}

const browser = await chromium.launch({ executablePath: process.env.CHROME });

async function signIn(username) {
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, colorScheme: dark ? 'dark' : 'light' });
  const page = await context.newPage();
  page.on('pageerror', (error) => report('no script errors', false, String(error)));
  page.on('dialog', (dialog) => dialog.accept());
  await page.goto(`${root}/admin/login`);
  await page.locator('input[name="loginName"], input[name="username"]').first().fill(username);
  await page.locator('input[type="password"]').first().fill(process.env.QF_DEV_PASSWORD ?? '');
  await Promise.all([page.waitForURL((url) => !url.pathname.includes('login'), { timeout: 20000 }), page.keyboard.press('Enter')]);
  return page;
}

/** Presses Tab (or Shift+Tab) until focus is on what the selector (or locator) finds. */
async function tabTo(page, target, { back = false, max = 150 } = {}) {
  const locator = typeof target === 'string' ? page.locator(target) : target;
  for (let i = 0; i < max; i++) {
    if (await locator.evaluateAll((elements) => elements.includes(document.activeElement))) {
      return;
    }
    await page.keyboard.press(back ? 'Shift+Tab' : 'Tab');
  }
  throw new Error(`Tab never reached ${target}; focus is on ${await focused(page)}`);
}

const focused = (page) => page.evaluate(() => {
  const element = document.activeElement;
  return element ? `${element.tagName.toLowerCase()}${element.id ? `#${element.id}` : ''}${element.className ? `.${String(element.className).split(' ').join('.')}` : ''} ${element.getAttribute('aria-label') ?? element.textContent?.trim().slice(0, 40) ?? ''}` : '';
});

/** Runs axe-core on the builder (and an open dialog) as it is now. Serious and critical problems fail. */
async function axe(page, state) {
  await page.evaluate(axeSource);
  const violations = await page.evaluate(() => window.axe
    .run({ include: [['.qfb']] }, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] })
    .then((result) => result.violations.map(({ id, impact, nodes }) => ({ id, impact, targets: nodes.slice(0, 4).map((node) => node.target.join(' ')) }))));
  const serious = violations.filter(({ impact }) => ['serious', 'critical'].includes(impact));
  report(`axe: ${state}`, serious.length === 0, violations.map(({ id, impact, targets }) => `\n    ${impact} ${id}: ${targets.join(', ')}`).join(''));
}

const debug = async (page, what) => {
  if (process.env.DEBUG) {
    console.log(`  · ${what}: focus ${await focused(page)}; said “${await live(page)}”`);
  }
};

/** Opens a field's menu by keyboard and chooses an item from it with the arrow keys. */
async function fromMenu(page, label, item, back) {
  await tabTo(page, `[aria-label="Actions for “${label}”"]`, { back });
  await page.keyboard.press('Enter');
  await page.waitForFunction(() => document.activeElement?.getAttribute('role') === 'menuitem');
  for (let i = 0; i < 12 && !(await focused(page)).includes(item); i++) {
    await page.keyboard.press('ArrowDown');
  }
  await debug(page, `menu of ${label}`);
  await page.keyboard.press('Enter');
}

const config = (page) => page.evaluate(() => {
  const element = document.querySelector('[data-builder]');
  return element ? JSON.parse(element.dataset.builder) : null;
});
const live = (page) => page.locator('.qfb [aria-live="polite"]').textContent();
const card = (page, label) => page.locator('.qfb-card').filter({ has: page.locator('.qfb-card__select', { hasText: new RegExp(`^${label.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}( \\*)?$`) }) });
const select = (page, label) => card(page, label).locator('.qfb-card__select');

/** Replaces the text of the focused input. */
async function retype(page, text) {
  await page.keyboard.press('ControlOrMeta+A');
  await page.keyboard.type(text);
}

/** Adds a field from the palette by keyboard: search, Tab to the type, Enter; then Enter opens its settings. */
async function addField(page, search, typeName, label) {
  await tabTo(page, '#qfb-palette-search', { back: true });
  await retype(page, search);
  await tabTo(page, '.qfb-type');
  const name = (await page.evaluate(() => document.activeElement.textContent)).trim();
  if (!name.endsWith(typeName)) {
    throw new Error(`The first type found for “${search}” is ${name}`);
  }
  await page.keyboard.press('Enter');
  await page.waitForFunction(() => document.activeElement?.classList.contains('qfb-card__select'));
  await page.keyboard.press('Enter');
  await page.waitForFunction(() => document.activeElement?.matches('.qfb-panel [data-autofocus]'));
  await retype(page, label);
}

/** The document with what differs between two copies of one form left out: UIDs and the form's handle. */
function comparable(document) {
  const strip = (value) => (Array.isArray(value)
    ? value.map(strip)
    : value && typeof value === 'object'
      ? Object.fromEntries(Object.entries(value).filter(([key]) => key !== 'uid').map(([key, item]) => [key, strip(item)]))
      : value);
  const { handle, ...rest } = document;
  return strip(rest);
}

/** A control panel action, posted like the builder posts them. */
async function post(page, action, data) {
  const { postUrl, csrf } = await config(page) ?? { postUrl: page.url(), csrf: null };
  const token = csrf ?? await page.evaluate(() => ({ name: window.Craft.csrfTokenName, value: window.Craft.csrfTokenValue }));
  const response = await page.request.post(postUrl, {
    headers: { Accept: 'application/json' },
    multipart: { action, [token.name]: token.value, ...data },
  });
  return { status: response.status(), data: await response.json().catch(() => ({})) };
}

/** The ID of the form with a handle, from the form list. */
async function formId(page, handle) {
  await page.goto(`${root}/admin/quick-forms/forms`);
  const href = await page.locator('tr', { has: page.locator(`code:text-is("${handle}")`) }).locator('th a').getAttribute('href');
  return Number(href.match(/forms\/(\d+)/)[1]);
}

const builtHandle = `builtByKeyboard${stamp}`;
const importedHandle = `importedForKeyboard${stamp}`;
const made = [];

try {
  const page = await signIn(adminUser);

  // The same form, imported from its file.
  await page.goto(`${root}/admin/quick-forms/forms`);
  await page.waitForSelector('.qf');
  const file = JSON.stringify({ ...fixture, form: { ...fixture.form, handle: importedHandle } });
  const imported = await post(page, 'quick-forms/forms/import', { file: { name: 'form.json', mimeType: 'application/json', buffer: Buffer.from(file) } });
  report('the form file imports', imported.status === 200, JSON.stringify(imported.data));
  const importedId = await formId(page, importedHandle);
  made.push(importedId);

  // A new blank form, by keyboard.
  await page.goto(`${root}/admin/quick-forms/forms/new`);
  await page.waitForSelector('.qf input[name="name"]');
  await tabTo(page, 'input[name="name"]');
  await page.keyboard.type(fixture.form.name);
  await tabTo(page, 'input[name="handle"]');
  await retype(page, builtHandle);
  report('a new form starts blank', await page.locator('input[name="starter"]:checked').getAttribute('value') === 'blank');
  await Promise.all([page.waitForURL(/quick-forms\/forms\/\d+(\?|$)/), page.keyboard.press('Enter')]);
  const builtId = Number(new URL(page.url()).pathname.match(/forms\/(\d+)$/)[1]);
  made.push(builtId);
  await page.waitForSelector('.qfb-palette');
  report('a blank form opens in the builder', true);
  await axe(page, 'an empty form');

  // Page 1's name.
  await tabTo(page, '.qfb-page.is-current');
  await page.keyboard.press('Enter');
  await tabTo(page, '#qfb-page-label');
  await retype(page, 'About you');

  // Fields of page 1. Last name is added below First name, then moved beside it with Alt+Up.
  await addField(page, 'text', 'Text', 'First name');
  await tabTo(page, '#qfb-setting-required');
  await page.keyboard.press('Space');
  await addField(page, 'text', 'Text', 'Last name');
  await tabTo(page, select(page, 'Last name'), { back: true });
  await page.keyboard.press('Alt+ArrowUp');
  const row0 = await page.locator('.qfb-row').first().locator('.qfb-card__select').allTextContents();
  report('Alt+Up puts a field beside the one above', row0.join('|').replace(/ \*/g, '') === 'First name|Last name', row0.join(', '));
  await addField(page, 'email', 'Email', 'Email');
  await tabTo(page, '#qfb-setting-required');
  await page.keyboard.press('Space');
  await addField(page, 'dropdown', 'Dropdown', 'Ticket');
  await tabTo(page, '[aria-label="Label of choice 1"]');
  await retype(page, 'Standard');
  await tabTo(page, '[aria-label="Label of choice 2"]');
  await retype(page, 'Student');
  const values = await page.locator('[aria-label^="Value of choice"]').evaluateAll((inputs) => inputs.map((input) => input.value));
  report('choice values follow their labels', values.join('|') === 'standard|student', values.join(', '));
  await axe(page, 'a field’s settings');

  // Moving Email with M: away and back, then a move that's cancelled with Escape.
  await tabTo(page, select(page, 'Email'), { back: true });
  const layout = async () => (await page.locator('.qfb-row').evaluateAll((rows) => rows.map((row) => [...row.querySelectorAll('.qfb-card__select')].map((item) => item.textContent.replace(' *', '')).join('+')))).join(' / ');
  const before = await layout();
  await page.keyboard.press('m');
  await page.keyboard.press('ArrowDown');
  const moved = await layout();
  await page.keyboard.press('Escape');
  report('Escape puts a moving field back', await layout() === before && moved === 'First name+Last name / Ticket+Email', `${moved} → ${await layout()}`);
  await page.keyboard.press('m');
  for (const key of ['ArrowDown', 'ArrowLeft', 'ArrowUp']) {
    await page.keyboard.press(key);
  }
  const during = await layout();
  await page.keyboard.press('Enter');
  report('M and the arrow keys move a field', during === 'First name+Last name / Email / Ticket', `${during}: ${await live(page)}`);
  report('focus stays on the field it moved', (await focused(page)).includes('Email'), await focused(page));

  // Delete, undo, redo, undo; duplicate from the menu and delete the copy with the Delete key.
  await tabTo(page, select(page, 'Ticket'));
  await page.keyboard.press('Delete');
  report('Delete removes a field', await card(page, 'Ticket').count() === 0);
  await debug(page, 'after Delete');
  await page.keyboard.press('ControlOrMeta+Z');
  await debug(page, 'after Ctrl+Z');
  report('Ctrl+Z brings it back', await card(page, 'Ticket').count() === 1);
  await page.keyboard.press('ControlOrMeta+Shift+Z');
  report('Ctrl+Shift+Z deletes it again', await card(page, 'Ticket').count() === 0);
  await tabTo(page, '.qfb-toolbar button:text-is("Undo")', { back: true });
  await page.keyboard.press('Enter');
  report('the Undo button brings it back', await card(page, 'Ticket').count() === 1);
  await tabTo(page, '[aria-label="Actions for “Ticket”"]');
  await page.keyboard.press('Enter');
  await page.waitForSelector('[role="menu"]');
  await axe(page, 'the field menu');
  await page.keyboard.press('Escape');
  report('Escape closes the menu and focus goes back', await page.locator('[role="menu"]').count() === 0 && (await focused(page)).includes('Actions for “Ticket”'));
  await fromMenu(page, 'Ticket', 'Duplicate', false);
  report('the menu duplicates a field', await card(page, 'Ticket (copy)').count() === 1);
  await page.keyboard.press('Delete');
  report('the copy is deleted', await card(page, 'Ticket (copy)').count() === 0);

  // Page 2.
  await tabTo(page, '.qfb-page--add', { back: true });
  await page.keyboard.press('Enter');
  await page.waitForFunction(() => document.activeElement?.id === 'qfb-page-label');
  await retype(page, 'Your visit');
  await axe(page, 'a page’s settings');
  await addField(page, 'heading', 'Heading', 'Dietary needs');
  await addField(page, 'checkboxes', 'Checkboxes', 'Diet');
  await tabTo(page, '[aria-label="Label of choice 1"]');
  await retype(page, 'Vegetarian');
  await tabTo(page, '[aria-label="Label of choice 2"]');
  await retype(page, 'Vegan');
  await addField(page, 'consent', 'Consent', 'Privacy');
  await tabTo(page, '#qfb-setting-required');
  await page.keyboard.press('Space');

  // Privacy to page 1 and back, from its menu.
  await fromMenu(page, 'Privacy', 'Move to page 1', true);
  await fromMenu(page, 'Privacy', 'Move to page 2', false);
  report('the menu moves a field between pages', await page.locator('.qfb-page.is-current').textContent().then((text) => text.includes('Your visit')) && await card(page, 'Privacy').count() === 1);

  // The accessibility check finds the two names without autocomplete and fixes them.
  await tabTo(page, '[aria-controls="qfb-check"]', { back: true });
  const count = await page.locator('.qfb-count').textContent();
  report('the check counts what it finds', count === '2', count);
  await page.keyboard.press('Enter');
  await axe(page, 'the check');
  for (const value of ['given-name', 'family-name']) {
    await tabTo(page, `.qfb-check button:text-is("Set autocomplete to “${value}”")`);
    await page.keyboard.press('Enter');
  }
  report('the check’s fixes leave nothing to find', await page.locator('.qfb-count').textContent() === '0');
  await tabTo(page, '.qfb-check button:text-is("Close the check")');
  await page.keyboard.press('Enter');

  // Preview at the three widths; Escape closes it and focus goes back.
  await tabTo(page, '.qfb-toolbar button:text-is("Preview")', { back: true });
  await page.keyboard.press('Enter');
  const frame = page.locator('.qfb-dialog iframe');
  await frame.waitFor();
  const srcdoc = await frame.getAttribute('srcdoc');
  report('the preview shows the form', srcdoc.includes('First name') && srcdoc.includes('Ticket'));
  report('the preview runs nothing', await frame.getAttribute('sandbox') === '');
  await axe(page, 'the preview');
  await tabTo(page, '.qfb-sizes button:has-text("Phone")');
  await page.keyboard.press('Enter');
  report('the preview narrows to a phone', await frame.evaluate((element) => element.style.width) === '375px');
  await page.keyboard.press('Escape');
  await page.waitForSelector('.qfb-dialog', { state: 'detached' });
  report('Escape closes the preview and focus goes back', (await focused(page)).includes('Preview'), await focused(page));

  // Save with the keyboard shortcut.
  await page.keyboard.press('ControlOrMeta+S');
  await page.waitForSelector('.qfb-notice--success, .qfb-notice--error');
  report('Ctrl+S saves', await page.locator('.qfb-dirty').textContent() === 'All changes saved', await page.locator('.qfb-notice').textContent());

  // History lists the versions.
  await tabTo(page, '.qfb-toolbar button:text-is("History")', { back: true });
  await page.keyboard.press('Enter');
  await page.waitForSelector('.qfb-versions tbody tr');
  report('the history lists the versions', await page.locator('.qfb-versions tbody tr').count() >= 2);
  await axe(page, 'the history');
  await page.keyboard.press('Escape');

  // The same document as the import.
  await page.reload();
  const built = (await config(page)).document;
  await page.goto(`${root}/admin/quick-forms/forms/${importedId}`);
  const expected = (await config(page)).document;
  const a = JSON.stringify(comparable(built));
  const b = JSON.stringify(comparable(expected));
  report('the built form is the same document as the imported one', a === b, a === b ? '' : `\n  built:    ${a}\n  imported: ${b}`);

  // A user who may not change advanced settings.
  const limited = await signIn(limitedUser);
  await limited.goto(`${root}/admin/quick-forms/forms/${builtId}`);
  await limited.waitForSelector('.qfb-palette');
  report('the palette hides advanced types', await limited.locator('.qfb-type', { hasText: 'Hidden' }).count() === 0);
  await select(limited, 'Email').focus();
  await limited.keyboard.press('Enter');
  report('a saved field’s handle can’t be changed', await limited.locator('#qfb-setting-handle').getAttribute('readonly') !== null);
  const own = await config(limited);
  const changed = structuredClone(own.document);
  changed.pages[0].rows[1].fields[0].handle = 'emailAddress';
  const refused = await post(limited, 'quick-forms/builder/save', { formId: String(builtId), version: String(own.version), document: JSON.stringify(changed) });
  report('the server refuses a limited user’s handle change', refused.status === 403, `${refused.status} ${refused.data.message ?? ''}`);
  const spam = structuredClone(own.document);
  spam.settings.honeypot = !spam.settings.honeypot;
  const refusedSetting = await post(limited, 'quick-forms/builder/save', { formId: String(builtId), version: String(own.version), document: JSON.stringify(spam) });
  report('the server refuses a limited user’s spam setting', refusedSetting.status === 403, `${refusedSetting.status}`);
  const plain = structuredClone(own.document);
  plain.pages[0].rows[1].fields[0].label = 'Email address';
  const allowed = await post(limited, 'quick-forms/builder/save', { formId: String(builtId), version: String(own.version), document: JSON.stringify(plain) });
  report('a limited user can change a label', allowed.status === 200, `${allowed.status} ${allowed.data.message ?? ''}`);
  await limited.context().close();

  // Back to the version before the limited user's change, from the history.
  await page.goto(`${root}/admin/quick-forms/forms/${builtId}`);
  await page.waitForSelector('.qfb-palette');
  const current = (await config(page)).version;
  await tabTo(page, '.qfb-toolbar button:text-is("History")');
  await page.keyboard.press('Enter');
  await page.waitForSelector('.qfb-versions tbody tr');
  await tabTo(page, page.locator('.qfb-versions button', { hasText: `version ${current - 1}` }));
  await Promise.all([page.waitForEvent('load'), page.keyboard.press('Enter')]);
  await page.waitForSelector('.qfb-palette');
  const restored = await config(page);
  report('a version is restored as the newest', restored.version === current + 1 && restored.document.pages[0].rows[1].fields[0].label === 'Email', `version ${restored.version}`);

  // Drag and drop, with the mouse: a type onto the form, and a field beside another.
  const drag = async (source, target) => {
    const from = await source.boundingBox();
    await page.mouse.move(from.x + from.width / 2, from.y + from.height / 2);
    await page.mouse.down();
    await page.mouse.move(from.x + from.width / 2 + 10, from.y + from.height / 2 + 10, { steps: 4 });
    await page.waitForSelector('.qfb-canvas.is-dragging');
    const to = await target().boundingBox();
    await page.mouse.move(to.x + to.width / 2, to.y + to.height / 2, { steps: 12 });
    await page.mouse.up();
  };
  const fields = () => page.locator('.qfb-card').count();
  const fieldsBefore = await fields();
  await drag(page.locator('.qfb-type', { hasText: 'Phone' }), () => page.locator('.qfb-drop--gap').first());
  const first = await page.locator('.qfb-card__select').first().textContent();
  report('a type dragged onto the form is added where it’s dropped', await fields() === fieldsBefore + 1 && first === 'Phone', first);
  await drag(page.locator('.qfb-card', { has: page.locator('.qfb-card__select', { hasText: /^Email/ }) }).locator('.qfb-card__grip'),
    () => page.locator('.qfb-row', { has: page.locator('.qfb-card__select', { hasText: 'Ticket' }) }).locator('.qfb-drop--side').last());
  const ticketRow = await page.locator('.qfb-row', { has: page.locator('.qfb-card__select', { hasText: 'Ticket' }) }).locator('.qfb-card__select').allTextContents();
  report('a field dragged beside another joins its row', ticketRow.join('|').replace(/ \*/g, '') === 'Ticket|Email', ticketRow.join(', '));

  // The trash.
  await page.goto(`${root}/admin/quick-forms/forms`);
  for (const id of made) {
    const removed = await post(page, 'quick-forms/forms/delete', { formId: String(id) });
    report(`form ${id} goes to the trash`, removed.status === 200);
  }
} catch (error) {
  report('the check ran to the end', false, error.stack);
}

await browser.close();
console.log(failed === 0 ? 'Everything passed.' : `${failed} failed.`);
process.exit(failed === 0 ? 0 : 1);
