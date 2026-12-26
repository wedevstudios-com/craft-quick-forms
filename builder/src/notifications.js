/**
 * What the builder does to a form's notifications. Like model.js, these return a new document, or the same one when
 * nothing changed. A notification is `{ uid, name, enabled, to, routes, replyTo, fromName, fromEmail, subject, body,
 * layout, attachPdf, attachFiles, when }`; the server checks them all again.
 */
import { fieldsOf, uid } from './model.js';

/** The settings that decide who gets a form's answers: only people with "Change advanced form settings" change them. */
export const ADVANCED_KEYS = ['to', 'routes', 'replyTo', 'fromName', 'fromEmail', 'attachPdf', 'attachFiles'];

/** The fields whose answer can be an address. */
export function emailFields(doc, config) {
  return fieldsOf(doc).map((item) => item.field).filter((field) => config.addressTypes.includes(field.type));
}

/** The fields whose answer can choose recipients: one choice each. */
export function routeFields(doc, config) {
  return fieldsOf(doc).map((item) => item.field).filter((field) => config.routeTypes.includes(field.type));
}

/** The fields with an answer, for placeholders. */
export function answerFields(doc, config) {
  return fieldsOf(doc).map((item) => item.field).filter((field) => config.types[field.type]?.hasValue);
}

/** A new notification, from the server's blank one. */
export function newNotification(config, name) {
  return { ...structuredClone(config.blank), uid: uid(), ...(name ? { name } : {}) };
}

/** Changes the notification with a UID: `patch` is merged into it, and `null` removes it. */
export function updateNotification(doc, notificationUid, patch) {
  const list = doc.notifications ?? [];
  return {
    ...doc,
    notifications: patch === null
      ? list.filter((item) => item.uid !== notificationUid)
      : list.map((item) => (item.uid === notificationUid ? { ...item, ...patch } : item)),
  };
}

/** A field's handle changed: its placeholders in notifications follow. */
export function renameField(doc, from, to) {
  if (!from || from === to || !(doc.notifications ?? []).length) {
    return doc;
  }
  const token = `{field:${from}}`;
  let changed = false;
  const notifications = doc.notifications.map((item) => {
    const next = { ...item };
    for (const key of ['to', 'replyTo', 'subject', 'body']) {
      if (typeof item[key] === 'string' && item[key].includes(token)) {
        next[key] = item[key].split(token).join(`{field:${to}}`);
        changed = true;
      }
    }
    return next;
  });
  return changed ? { ...doc, notifications } : doc;
}

/** After a field goes: conditions on its answer go, and so does a choice of recipients by it. */
export function pruneNotifications(doc) {
  if (!(doc.notifications ?? []).length) {
    return doc;
  }
  const fields = new Set(fieldsOf(doc).map((item) => item.field.uid));
  const prune = (group) => ({
    ...group,
    conditions: group.conditions
      .map((condition) => ('match' in condition ? prune(condition) : condition))
      .filter((condition) => ('match' in condition ? condition.conditions.length > 0 : fields.has(condition.field))),
  });
  const notifications = doc.notifications.map((item) => {
    const when = item.when ? prune(item.when) : null;
    return {
      ...item,
      when: when && when.conditions.length > 0 ? when : null,
      routes: item.routes && !fields.has(item.routes.field) ? null : item.routes,
    };
  });
  return JSON.stringify(notifications) === JSON.stringify(doc.notifications) ? doc : { ...doc, notifications };
}

/** The server's errors (`notifications.2.subject`) keyed by notification (`<uid>.subject`). */
export function notificationErrorKeys(doc, errors) {
  const keyed = {};
  for (const [path, message] of Object.entries(errors ?? {})) {
    const match = path.match(/^notifications\.(\d+)(?:\.(.+))?$/);
    const item = match ? (doc.notifications ?? [])[+match[1]] : null;
    keyed[item ? `${item.uid}.${match[2] ?? ''}` : path] = message;
  }
  return keyed;
}

/** Puts text in place of a text box's selection; returns the new value and where the caret goes. */
export function insertText(value, start, end, text) {
  return { value: value.slice(0, start) + text + value.slice(end), caret: start + text.length };
}

/** Wraps the selection in marks, such as `**`; with nothing selected, wraps a word to replace. */
export function wrapText(value, start, end, mark, placeholder) {
  const inner = value.slice(start, end) || placeholder;
  const next = value.slice(0, start) + mark + inner + mark + value.slice(end);
  return { value: next, selection: [start + mark.length, start + mark.length + inner.length] };
}

/** Makes the selected lines a list, or plain lines again when they all are one. */
export function toggleList(value, start, end) {
  const from = value.lastIndexOf('\n', start - 1) + 1;
  const lineEnd = value.indexOf('\n', end);
  const to = lineEnd === -1 ? value.length : lineEnd;
  const lines = value.slice(from, to).split('\n');
  const listed = lines.every((line) => /^\s*[-*]\s+/.test(line));
  const changed = lines.map((line) => (listed ? line.replace(/^\s*[-*]\s+/, '') : `- ${line}`)).join('\n');
  return { value: value.slice(0, from) + changed + value.slice(to), selection: [from, from + changed.length] };
}

/** A notification's recipients in words, for the list. */
export function recipientsText(item, doc) {
  const parts = String(item.to ?? '').split(/[\s,;]+/).filter(Boolean).map((entry) => {
    const match = entry.match(/^\{field:([a-zA-Z0-9_]+)\}$/);
    if (!match) {
      return entry;
    }
    const field = fieldsOf(doc).map((found) => found.field).find((candidate) => candidate.handle === match[1]);
    return field ? `“${field.label || field.handle}”` : entry;
  });
  return parts.join(', ');
}
