/**
 * What the builder does to a form's rules: show or hide a field, a page or the send button, go to another address,
 * or set a status, when conditions on the answers hold. Like model.js, these return a new document.
 *
 * A rule is `{ uid, target, of, action, when: { match: 'all'|'any', conditions: [...] }, url, status }`; a condition
 * is `{ field, operator, value }` or another group, up to three deep. The server checks them all again.
 */
import { parse, references, ExpressionError } from '../../src/web/assets/front/dist/logic.js';
import { t } from './i18n.js';
import { fieldsOf, uid } from './model.js';
import { pruneNotifications } from './notifications.js';
import { pruneIntegrations } from './integrations.js';

/** Operators that take no value, and those that take a list. */
export const NO_VALUE = ['isEmpty', 'isNotEmpty'];
export const LIST_VALUE = ['isOneOf', 'isNoneOf'];

/** How each operator reads, for a kind of answer. */
export function operatorLabel(operator, kind) {
  if (kind === 'date') {
    const dates = { lt: t('is before'), lte: t('is on or before'), gt: t('is after'), gte: t('is on or after') };
    if (dates[operator]) {
      return dates[operator];
    }
  }
  if (kind === 'bool') {
    return operator === 'isNotEmpty' ? t('is checked') : t('isn’t checked');
  }
  if (kind === 'items') {
    return operator === 'isNotEmpty' ? t('has at least one item') : t('has no items');
  }
  return {
    is: t('is'),
    isNot: t('isn’t'),
    contains: t('contains'),
    notContains: t('doesn’t contain'),
    startsWith: t('starts with'),
    endsWith: t('ends with'),
    isEmpty: t('has no answer'),
    isNotEmpty: t('has an answer'),
    lt: t('is less than'),
    lte: t('is at most'),
    gt: t('is more than'),
    gte: t('is at least'),
    isOneOf: t('is one of'),
    isNoneOf: t('is none of'),
    includes: t('includes'),
    excludes: t('doesn’t include'),
  }[operator] ?? operator;
}

/** The fields a condition can look at: those with an answer whose kind has operators, except one. */
export function conditionFields(doc, config, exceptUid = null) {
  return fieldsOf(doc)
    .map((item) => item.field)
    .filter((field) => field.uid !== exceptUid && config.types[field.type]?.hasValue && (config.operators[config.types[field.type].kind] ?? []).length > 0);
}

/** The rule of a kind for a field, a page or the send button, or null. */
export function ruleFor(doc, target, of = null) {
  return (doc.rules ?? []).find((rule) => rule.target === target && (rule.of ?? null) === of) ?? null;
}

/** A new condition on a field, with the first operator its kind has. */
export function newCondition(field, config) {
  const operator = config.operators[config.types[field.type].kind][0];
  return { field: field.uid, operator, value: NO_VALUE.includes(operator) ? null : (LIST_VALUE.includes(operator) ? [] : '') };
}

/** A new rule, with one condition on the first field it can look at. */
export function newRule(target, of, action, firstField, config, extra = {}) {
  return {
    uid: uid(),
    target,
    of,
    action,
    when: { match: 'all', conditions: firstField ? [newCondition(firstField, config)] : [] },
    url: null,
    status: null,
    ...extra,
  };
}

/** The document with a rule put in place of the one with its UID, added at the end, or taken out (`null`). */
export function putRule(doc, ruleUid, rule) {
  const rules = doc.rules ?? [];
  const at = rules.findIndex((item) => item.uid === ruleUid);
  let next;
  if (rule === null) {
    next = rules.filter((item) => item.uid !== ruleUid);
  } else if (at >= 0) {
    next = rules.map((item, i) => (i === at ? rule : item));
  } else {
    next = [...rules, rule];
  }
  return { ...doc, rules: next };
}

/** Moves a rule one place earlier (-1) or later (+1) among the rules of its target. */
export function moveRule(doc, ruleUid, by) {
  const rules = [...(doc.rules ?? [])];
  const at = rules.findIndex((item) => item.uid === ruleUid);
  if (at < 0) {
    return doc;
  }
  const same = rules.map((rule, i) => [rule, i]).filter(([rule]) => rule.target === rules[at].target).map(([, i]) => i);
  const to = same[same.indexOf(at) + by];
  if (to === undefined) {
    return doc;
  }
  [rules[at], rules[to]] = [rules[to], rules[at]];
  return { ...doc, rules };
}

/**
 * The document without rules that can no longer work after a field or page went: rules for it, and conditions on
 * a field that's gone (a rule left with no conditions goes too).
 */
export function pruneRules(doc) {
  const fields = new Set(fieldsOf(doc).map((item) => item.field.uid));
  const pages = new Set(doc.pages.map((page) => page.uid));
  const prune = (group) => ({
    ...group,
    conditions: group.conditions
      .map((condition) => ('match' in condition ? prune(condition) : condition))
      .filter((condition) => ('match' in condition ? condition.conditions.length > 0 : fields.has(condition.field))),
  });
  const rules = (doc.rules ?? [])
    .filter((rule) => (rule.target === 'field' ? fields.has(rule.of) : rule.target === 'page' ? pages.has(rule.of) : true))
    .map((rule) => ({ ...rule, when: prune(rule.when) }))
    .filter((rule) => rule.when.conditions.length > 0);
  const pruned = rules.length === (doc.rules ?? []).length && JSON.stringify(rules) === JSON.stringify(doc.rules ?? []) ? doc : { ...doc, rules };
  // Notifications' and integrations' conditions on the field go too, and a choice of recipients by it.
  return pruneIntegrations(pruneNotifications(pruned));
}

/** How many conditions a rule has, in all its groups. */
export function conditionCount(group) {
  return group.conditions.reduce((sum, condition) => sum + ('match' in condition ? conditionCount(condition) : 1), 0);
}

/**
 * What's wrong with a calculation, as the server would say it, or null: the formula, and the handles it uses.
 *
 * @returns {{message: string, unknown: string[]}|null}
 */
export function formulaProblem(formula, doc, selfHandle) {
  try {
    parse(String(formula ?? ''));
  } catch (error) {
    if (error instanceof ExpressionError) {
      return { message: formulaMessage(error), unknown: [] };
    }
    throw error;
  }
  const handles = new Set(fieldsOf(doc).map((item) => item.field.handle));
  const used = references(String(formula)).map((reference) => reference.split('.')[0]);
  if (used.includes(selfHandle)) {
    return { message: t('A calculation can’t use its own result.'), unknown: [] };
  }
  const unknown = [...new Set(used.filter((handle) => !handles.has(handle)))];
  return unknown.length > 0
    ? { message: t('There’s no field with the handle “{handle}” to calculate with.', { handle: unknown[0] }), unknown }
    : null;
}

/** The server's message for a formula that can't be read (see Logic::message()). */
export function formulaMessage(error) {
  const params = error.params ?? {};
  switch (error.kind) {
    case 'empty':
      return t('Write the calculation.');
    case 'tooLong':
      return t('A calculation can be {max, number} characters at most.').replace('{max, number}', '1000');
    case 'tooDeep':
      return t('This calculation has too many brackets inside each other.');
    case 'expected':
      return t('The calculation needs “{token}” here.', { token: params.token ?? '' });
    case 'incomplete':
      return t('The calculation stops before it’s complete.');
    case 'unclosedText':
      return t('Text in the calculation needs a closing quotation mark.');
    case 'badReference':
      return t('Write a field in a calculation as its handle in curly brackets, such as {example}.').replace('{example}', '{price}');
    case 'unknownFunction':
      return t('The calculation uses “{name}”, which isn’t one of its functions.', { name: params.name ?? '' });
    case 'arguments':
      return t('“{name}” in the calculation has the wrong number of values.', { name: params.name ?? '' });
    default:
      return t('There’s something unexpected in the calculation: “{token}”.', { token: params.token ?? '' });
  }
}
