/**
 * What the builder does to a form document, as functions that return a new document and never change the one
 * they're given. The document is the one the server checks and saves (see Documents.php): pages hold rows, rows
 * hold one to `perRow` fields.
 *
 * A place in the form is `{ page, row, index }` for a place beside other fields in an existing row, or
 * `{ page, row, newRow: true }` for a row of its own, put before the row at that index.
 */

/** A new UID, in the form the server takes. */
export function uid() {
  if (globalThis.crypto?.randomUUID) {
    return globalThis.crypto.randomUUID();
  }
  const bytes = globalThis.crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = [...bytes].map((byte) => byte.toString(16).padStart(2, '0')).join('');
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

/** Every field of the document in order, with where it is. */
export function fieldsOf(doc) {
  const list = [];
  doc.pages.forEach((page, p) => page.rows.forEach((row, r) => row.fields.forEach((field, index) => {
    list.push({ field, page: p, row: r, index });
  })));
  return list;
}

/** Where a field is, or null. */
export function locate(doc, fieldUid) {
  return fieldsOf(doc).find((item) => item.field.uid === fieldUid) ?? null;
}

/** A field by UID, or null. */
export function fieldByUid(doc, fieldUid) {
  return locate(doc, fieldUid)?.field ?? null;
}

/**
 * A handle made from a label: letters and digits in camel case, starting with a letter, not one that's taken or
 * reserved (compared without case), with a number after it when it would be.
 */
export function makeHandle(label, taken, reserved, fallback = 'field') {
  const words = String(label).normalize('NFKD').replace(/[\u0300-\u036f]/g, '').split(/[^A-Za-z0-9]+/).filter(Boolean);
  let base = words.map((word, i) => (i === 0 ? word.charAt(0).toLowerCase() + word.slice(1) : word.charAt(0).toUpperCase() + word.slice(1))).join('');
  base = base.replace(/^[0-9]+/, '');
  if (base === '') {
    base = fallback;
  }
  base = base.charAt(0).toLowerCase() + base.slice(1);
  base = base.slice(0, 60);
  const used = new Set([...taken, ...reserved].map((handle) => handle.toLowerCase()));
  let handle = base;
  for (let n = 2; used.has(handle.toLowerCase()); n++) {
    handle = `${base}${n}`;
  }
  return handle;
}

/** The handles a document uses, apart from one field's. */
export function handlesOf(doc, exceptUid = null) {
  return fieldsOf(doc).filter((item) => item.field.uid !== exceptUid).map((item) => item.field.handle);
}

/** A new field of a type, with its settings' defaults, a label and a free handle. */
export function newField(doc, type, types, reserved) {
  const definition = types[type];
  const settings = {};
  for (const [name, rules] of Object.entries(definition.settings)) {
    settings[name] = structuredClone(rules.default ?? null);
  }
  return {
    uid: uid(),
    type,
    handle: makeHandle(definition.name, handlesOf(doc), reserved, type),
    label: definition.name,
    instructions: '',
    required: false,
    hideLabel: false,
    settings,
  };
}

/** A copy of a field with a new UID and handle, and "(copy)" after its label. */
export function copyOf(doc, field, reserved, copyLabel) {
  return {
    ...structuredClone(field),
    uid: uid(),
    label: copyLabel,
    handle: makeHandle(field.handle, handlesOf(doc), reserved, field.type),
  };
}

function clone(doc) {
  return structuredClone(doc);
}

/** The document without empty rows. */
function tidy(doc) {
  for (const page of doc.pages) {
    page.rows = page.rows.filter((row) => row.fields.length > 0);
  }
  return doc;
}

/**
 * Puts a field at a place. Rows keep their indexes until the end, so a place found before the field was taken out
 * of its row still points where it did.
 */
function place(doc, field, at) {
  const page = doc.pages[at.page];
  if (at.newRow) {
    page.rows.splice(at.row, 0, { uid: uid(), fields: [field] });
  } else {
    page.rows[at.row].fields.splice(at.index, 0, field);
  }
}

/** Adds a field at a place. */
export function addField(doc, field, at) {
  const next = clone(doc);
  place(next, field, at);
  return tidy(next);
}

/** Takes a field out. */
export function removeField(doc, fieldUid) {
  const next = clone(doc);
  const where = locate(next, fieldUid);
  if (where) {
    next.pages[where.page].rows[where.row].fields.splice(where.index, 1);
  }
  return tidy(next);
}

/** Moves a field to a place, given as it is before the move. */
export function moveField(doc, fieldUid, at) {
  const next = clone(doc);
  const where = locate(next, fieldUid);
  if (!where) {
    return doc;
  }
  const row = next.pages[where.page].rows[where.row];
  const [field] = row.fields.splice(where.index, 1);
  // Within the same row, the indexes after the field moved one place back.
  const target = { ...at };
  if (!at.newRow && at.page === where.page && at.row === where.row && at.index > where.index) {
    target.index -= 1;
  }
  place(next, field, target);
  return tidy(next);
}

/** Changes a field: `patch` is merged into it, and `settings` into its settings. */
export function updateField(doc, fieldUid, patch) {
  const next = clone(doc);
  const where = locate(next, fieldUid);
  if (!where) {
    return doc;
  }
  const field = next.pages[where.page].rows[where.row].fields[where.index];
  const { settings, ...rest } = patch;
  Object.assign(field, rest);
  if (settings) {
    Object.assign(field.settings, settings);
  }
  return next;
}

/** A field inside a group, repeater or table, by its parent's UID and its own, or null. */
export function innerByUid(doc, parentUid, innerUid) {
  return fieldByUid(doc, parentUid)?.settings?.fields?.find((field) => field.uid === innerUid) ?? null;
}

/** Changes the fields inside a group, repeater or table: `change` gets their list and returns the new one. */
function changeInners(doc, parentUid, change) {
  const next = clone(doc);
  const where = locate(next, parentUid);
  if (!where) {
    return doc;
  }
  const parent = next.pages[where.page].rows[where.row].fields[where.index];
  parent.settings.fields = change([...(parent.settings.fields ?? [])]);
  return next;
}

/** A new field inside a group, repeater or table, with a handle free among the fields beside it. */
export function newInner(doc, parentUid, type, types) {
  const siblings = (fieldByUid(doc, parentUid)?.settings?.fields ?? []).map((field) => field.handle);
  return { ...newField({ pages: [] }, type, types, []), handle: makeHandle(types[type].name, siblings, [], type) };
}

/** Adds a field inside a group, repeater or table, at the end. */
export function addInner(doc, parentUid, field) {
  return changeInners(doc, parentUid, (fields) => [...fields, field]);
}

/** Changes a field inside a group, repeater or table, as {@see updateField} does. */
export function updateInner(doc, parentUid, innerUid, patch) {
  return changeInners(doc, parentUid, (fields) => fields.map((field) => {
    if (field.uid !== innerUid) {
      return field;
    }
    const { settings, ...rest } = patch;
    return { ...field, ...rest, settings: settings ? { ...field.settings, ...settings } : field.settings };
  }));
}

/** Takes a field out of a group, repeater or table. */
export function removeInner(doc, parentUid, innerUid) {
  return changeInners(doc, parentUid, (fields) => fields.filter((field) => field.uid !== innerUid));
}

/** Moves a field inside a group, repeater or table one place up (-1) or down (+1). */
export function moveInner(doc, parentUid, innerUid, by) {
  return changeInners(doc, parentUid, (fields) => {
    const at = fields.findIndex((field) => field.uid === innerUid);
    const to = at + by;
    if (at < 0 || to < 0 || to >= fields.length) {
      return fields;
    }
    const [field] = fields.splice(at, 1);
    fields.splice(to, 0, field);
    return fields;
  });
}

/** Adds a page after another, or at the end. */
export function addPage(doc, label, after = doc.pages.length - 1) {
  const next = clone(doc);
  next.pages.splice(after + 1, 0, { uid: uid(), label, rows: [] });
  return next;
}

/** Removes a page; its fields go to the page before it (or after it, for the first). */
export function removePage(doc, index) {
  if (doc.pages.length < 2) {
    return doc;
  }
  const next = clone(doc);
  const [page] = next.pages.splice(index, 1);
  const neighbour = next.pages[Math.max(0, index - 1)];
  if (index === 0) {
    neighbour.rows.unshift(...page.rows);
  } else {
    neighbour.rows.push(...page.rows);
  }
  return next;
}

/** Moves a page one place back (-1) or on (+1). */
export function movePage(doc, index, by) {
  const to = index + by;
  if (to < 0 || to >= doc.pages.length) {
    return doc;
  }
  const next = clone(doc);
  const [page] = next.pages.splice(index, 1);
  next.pages.splice(to, 0, page);
  return next;
}

/** Renames a page. */
export function renamePage(doc, index, label) {
  const next = clone(doc);
  next.pages[index].label = label;
  return next;
}

/**
 * Where one step of a keyboard move takes a field: `up`, `down`, `left`, `right`, `pageUp` or `pageDown`. Up and
 * down go through each row and each gap between rows in turn: a field beside others first gets a row of its own,
 * then joins the next row if there's room. Null when it can't go further.
 */
/**
 * Left and right as the person sees them: in a right-to-left language a row runs from the right, so ← moves a field
 * later in it.
 */
export function onScreen(direction, rtl = typeof document !== 'undefined' && document.documentElement.dir === 'rtl') {
  if (!rtl || (direction !== 'left' && direction !== 'right')) {
    return direction;
  }
  return direction === 'left' ? 'right' : 'left';
}

export function stepTarget(doc, fieldUid, direction, perRow) {
  const where = locate(doc, fieldUid);
  if (!where) {
    return null;
  }
  const { page: p, row: r, index } = where;
  const rows = doc.pages[p].rows;
  const shared = rows[r].fields.length > 1;
  switch (direction) {
    case 'left':
      return index > 0 ? { page: p, row: r, index: index - 1 } : null;
    case 'right':
      return index < rows[r].fields.length - 1 ? { page: p, row: r, index: index + 2 } : null;
    case 'down': {
      if (shared) {
        return { page: p, row: r + 1, newRow: true };
      }
      const next = rows[r + 1];
      if (next) {
        return next.fields.length < perRow ? { page: p, row: r + 1, index: next.fields.length } : { page: p, row: r + 2, newRow: true };
      }
      return p < doc.pages.length - 1 ? { page: p + 1, row: 0, newRow: true } : null;
    }
    case 'up': {
      if (shared) {
        return { page: p, row: r, newRow: true };
      }
      const previous = rows[r - 1];
      if (previous) {
        return previous.fields.length < perRow ? { page: p, row: r - 1, index: previous.fields.length } : { page: p, row: r - 1, newRow: true };
      }
      return p > 0 ? { page: p - 1, row: doc.pages[p - 1].rows.length, newRow: true } : null;
    }
    case 'pageUp':
      return p > 0 ? { page: p - 1, row: doc.pages[p - 1].rows.length, newRow: true } : null;
    case 'pageDown':
      return p < doc.pages.length - 1 ? { page: p + 1, row: doc.pages[p + 1].rows.length, newRow: true } : null;
    default:
      return null;
  }
}

/** Whether a field may go to a place: rows hold at most `perRow` fields. */
export function canPlace(doc, fieldUid, at, perRow) {
  if (at.newRow) {
    return true;
  }
  const row = doc.pages[at.page]?.rows[at.row];
  if (!row) {
    return false;
  }
  return row.fields.length < perRow || row.fields.some((field) => field.uid === fieldUid);
}

/** The place after a field: a row of its own below the field's row. */
export function placeAfter(doc, fieldUid) {
  const where = locate(doc, fieldUid);
  return where ? { page: where.page, row: where.row + 1, newRow: true } : null;
}

/** How many fields the document has. */
export function fieldCount(doc) {
  return fieldsOf(doc).length;
}

/**
 * Turns the server's error paths (`pages.0.rows.1.fields.0.label`) into keys the builder shows them by:
 * `<field uid>.<setting>`, `page:<page uid>.<setting>` or the path itself for the form.
 */
export function errorKeys(doc, errors) {
  const keyed = {};
  for (const [path, message] of Object.entries(errors ?? {})) {
    // A field inside a group, repeater or table is keyed by its own UID.
    const inner = path.match(/^pages\.(\d+)\.rows\.(\d+)\.fields\.(\d+)\.settings\.fields\.(\d+)(?:\.(.+))?$/);
    const innerField = inner ? doc.pages[+inner[1]]?.rows[+inner[2]]?.fields[+inner[3]]?.settings?.fields?.[+inner[4]] : null;
    if (innerField) {
      keyed[`${innerField.uid}.${inner[5] ?? ''}`] = message;
      continue;
    }
    const field = path.match(/^pages\.(\d+)\.rows\.(\d+)\.fields\.(\d+)(?:\.(.+))?$/);
    const page = path.match(/^pages\.(\d+)(?:\.(label|uid|rows))?$/);
    if (field) {
      const target = doc.pages[+field[1]]?.rows[+field[2]]?.fields[+field[3]];
      keyed[target ? `${target.uid}.${field[4] ?? ''}` : path] = message;
    } else if (page) {
      const target = doc.pages[+page[1]];
      keyed[target ? `page:${target.uid}.${page[2] ?? ''}` : path] = message;
    } else {
      keyed[path] = message;
    }
  }
  return keyed;
}
