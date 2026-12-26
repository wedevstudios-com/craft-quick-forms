/**
 * What the builder does to a form's integrations. Like model.js, these return a new document, or the same one when
 * nothing changed. An integration is `{ uid, name, enabled, type, settings, mapping: [{ to, from }], when }`; the
 * server checks them all again, and refuses entry and user integrations from anyone but an admin.
 */
import { fieldsOf, uid } from './model.js';

/** A new integration of a kind, from the server's blank one, named apart from the others of its kind. */
export function newIntegration(provider, existing) {
  const same = existing.filter((item) => item.type === provider.handle).length;
  return {
    ...structuredClone(provider.blank),
    uid: uid(),
    name: same === 0 ? provider.name : `${provider.name} ${same + 1}`,
  };
}

export function updateIntegration(doc, integrationUid, patch) {
  const list = doc.integrations ?? [];
  return {
    ...doc,
    integrations: patch === null
      ? list.filter((item) => item.uid !== integrationUid)
      : list.map((item) => (item.uid === integrationUid ? { ...item, ...patch } : item)),
  };
}

/** The server's errors (`integrations.2.settings.token`) keyed by integration (`<uid>.settings.token`). */
export function integrationErrorKeys(doc, errors) {
  const keyed = {};
  for (const [path, message] of Object.entries(errors ?? {})) {
    const match = path.match(/^integrations\.(\d+)(?:\.(.+))?$/);
    const item = match ? (doc.integrations ?? [])[+match[1]] : null;
    keyed[item ? `${item.uid}.${match[2] ?? ''}` : path] = message;
  }
  return keyed;
}

/** A field's handle changed: its placeholders in integrations follow. */
export function renameInIntegrations(doc, from, to) {
  if (!from || from === to || !(doc.integrations ?? []).length) {
    return doc;
  }
  const token = `{field:${from}}`;
  const swap = (value) => (typeof value === 'string' && value.includes(token) ? value.split(token).join(`{field:${to}}`) : value);
  const integrations = doc.integrations.map((item) => ({
    ...item,
    settings: Object.fromEntries(Object.entries(item.settings ?? {}).map(([key, value]) => [key, swap(value)])),
    mapping: (item.mapping ?? []).map((line) => ({ ...line, from: swap(line.from) })),
  }));
  return JSON.stringify(integrations) === JSON.stringify(doc.integrations) ? doc : { ...doc, integrations };
}

/** After a field goes: conditions on its answer go. */
export function pruneIntegrations(doc) {
  if (!(doc.integrations ?? []).length) {
    return doc;
  }
  const fields = new Set(fieldsOf(doc).map((item) => item.field.uid));
  const prune = (group) => ({
    ...group,
    conditions: group.conditions
      .map((condition) => ('match' in condition ? prune(condition) : condition))
      .filter((condition) => ('match' in condition ? condition.conditions.length > 0 : fields.has(condition.field))),
  });
  const integrations = doc.integrations.map((item) => {
    const when = item.when ? prune(item.when) : null;
    return { ...item, when: when && when.conditions.length > 0 ? when : null };
  });
  return JSON.stringify(integrations) === JSON.stringify(doc.integrations) ? doc : { ...doc, integrations };
}

/**
 * What fills a line of the mapping, for the screen: one answer (`{field:email}`), one detail (`{form.name}`), or
 * `text`: fixed text, or a mix of text and placeholders.
 */
export function sourceOf(from, fields, placeholders) {
  const field = /^\{field:([a-zA-Z0-9_]+)\}$/.exec(from);
  if (field && fields.some((candidate) => candidate.handle === field[1])) {
    return from;
  }
  if (placeholders.some((placeholder) => placeholder.token === from) || from === '{allAnswers}') {
    return from;
  }
  return 'text';
}

/** The lines a provider's mapping starts with: its required fields, then the ones an answer clearly fills. */
export function suggestMapping(provider, fields) {
  const byWord = (word) => fields.find((field) => field.handle.toLowerCase() === word || field.type === word);
  const lines = [];
  for (const target of provider.targets) {
    const key = target.key.toLowerCase().replace(/[^a-z]/g, '');
    const match = key.includes('email') ? byWord('email')
      : key === 'firstname' || key === 'fname' ? fields.find((field) => /^(first_?name|firstname|given_?name)$/i.test(field.handle))
        : key === 'lastname' || key === 'lname' ? fields.find((field) => /^(last_?name|lastname|family_?name|surname)$/i.test(field.handle))
          : key.includes('phone') ? byWord('phone')
            : fields.find((field) => field.handle.toLowerCase() === key);
    if (match || target.required) {
      lines.push({ to: target.key, from: match ? `{field:${match.handle}}` : '' });
    }
  }
  return lines;
}
