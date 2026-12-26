/*
 * The builder's rules: finding, adding, moving and pruning them, and checking a calculation as it's typed.
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { addInner, errorKeys, moveInner, newInner, removeField, removeInner, updateInner } from '../../builder/src/model.js';
import {
  conditionCount, conditionFields, formulaProblem, moveRule, newRule, operatorLabel, pruneRules, putRule, ruleFor,
} from '../../builder/src/rules.js';

const field = (handle, type = 'text', settings = {}) => ({ uid: `u-${handle}`, type, handle, label: handle, instructions: '', required: false, hideLabel: false, settings });
const doc = {
  pages: [
    { uid: 'p0', label: 'One', rows: [{ uid: 'r0', fields: [field('name'), field('age', 'number'), field('intro', 'heading')] }] },
    { uid: 'p1', label: 'Two', rows: [{ uid: 'r1', fields: [field('total', 'calculation', { formula: '{age} * 2' }), field('people', 'repeater', { fields: [] })] }] },
  ],
  rules: [],
};
const config = {
  types: {
    text: { name: 'Text', hasValue: true, kind: 'text', settings: { placeholder: { default: '' } } },
    number: { name: 'Number', hasValue: true, kind: 'number', settings: {} },
    heading: { name: 'Heading', hasValue: false, kind: 'none', settings: {} },
    calculation: { name: 'Calculation', hasValue: true, kind: 'calc', computed: true, settings: {} },
    repeater: { name: 'Repeater', hasValue: true, kind: 'items', settings: {} },
  },
  operators: { text: ['is', 'isEmpty'], number: ['gt', 'isEmpty'], calc: ['gt'], items: ['isNotEmpty', 'isEmpty'] },
};

test('lists the fields a condition can look at', () => {
  assert.deepEqual(conditionFields(doc, config).map((item) => item.handle), ['name', 'age', 'total', 'people']);
  assert.deepEqual(conditionFields(doc, config, 'u-age').map((item) => item.handle), ['name', 'total', 'people']);
});

test('adds, finds, changes, orders and removes rules', () => {
  const show = newRule('field', 'u-name', 'show', field('age', 'number'), config);
  assert.deepEqual(show.when, { match: 'all', conditions: [{ field: 'u-age', operator: 'gt', value: '' }] });
  let next = putRule(doc, null, show);
  assert.equal(ruleFor(next, 'field', 'u-name').uid, show.uid);
  assert.equal(ruleFor(next, 'field', 'u-age'), null);

  next = putRule(next, show.uid, { ...show, action: 'hide' });
  assert.equal(next.rules.length, 1);
  assert.equal(next.rules[0].action, 'hide');

  const first = newRule('redirect', null, 'goTo', field('name'), config, { url: '/a' });
  const second = newRule('redirect', null, 'goTo', field('name'), config, { url: '/b' });
  next = putRule(putRule(next, null, first), null, second);
  next = moveRule(next, second.uid, -1);
  assert.deepEqual(next.rules.filter((rule) => rule.target === 'redirect').map((rule) => rule.url), ['/b', '/a']);
  assert.equal(moveRule(next, second.uid, -1), next);

  next = putRule(next, show.uid, null);
  assert.equal(ruleFor(next, 'field', 'u-name'), null);
  assert.equal(doc.rules.length, 0, 'the document it was given stays as it was');
});

test('drops rules and conditions for a field that’s gone', () => {
  const group = { match: 'any', conditions: [{ field: 'u-age', operator: 'gt', value: '1' }, { field: 'u-name', operator: 'isEmpty', value: null }] };
  let next = putRule(doc, null, { uid: 'a', target: 'field', of: 'u-total', action: 'show', when: { match: 'all', conditions: [group] } });
  next = putRule(next, null, { uid: 'b', target: 'field', of: 'u-name', action: 'hide', when: { match: 'all', conditions: [{ field: 'u-age', operator: 'gt', value: '1' }] } });
  next = putRule(next, null, { uid: 'c', target: 'page', of: 'p1', action: 'show', when: { match: 'all', conditions: [{ field: 'u-name', operator: 'isEmpty', value: null }] } });
  assert.equal(conditionCount(next.rules[0].when), 2);

  const pruned = pruneRules(removeField(next, 'u-age'));
  assert.deepEqual(pruned.rules.map((rule) => rule.uid), ['a', 'c']);
  assert.deepEqual(pruned.rules[0].when.conditions[0].conditions, [{ field: 'u-name', operator: 'isEmpty', value: null }]);
  assert.deepEqual(pruneRules(removeField(next, 'u-name')).rules.map((rule) => rule.uid), ['a']);
  assert.equal(pruneRules(next), next, 'nothing to prune: the same document');
});

test('checks a calculation as the server would', () => {
  assert.equal(formulaProblem('{age} * 2', doc, 'total'), null);
  assert.equal(formulaProblem('{total} + 1', doc, 'total').message, 'A calculation can’t use its own result.');
  assert.deepEqual(formulaProblem('{nobody} + {age}', doc, 'total').unknown, ['nobody']);
  assert.equal(formulaProblem('{age} *', doc, 'total').message, 'The calculation stops before it’s complete.');
  assert.equal(formulaProblem('sqrt({age})', doc, 'total').message, 'The calculation uses “sqrt”, which isn’t one of its functions.');
  assert.equal(formulaProblem('round(1, 2, 3)', doc, 'total').message, '“round” in the calculation has the wrong number of values.');
});

test('words comparisons for the kind of answer', () => {
  assert.equal(operatorLabel('lt', 'date'), 'is before');
  assert.equal(operatorLabel('lt', 'number'), 'is less than');
  assert.equal(operatorLabel('isNotEmpty', 'bool'), 'is checked');
  assert.equal(operatorLabel('isEmpty', 'items'), 'has no items');
});

test('adds, changes, moves and removes the fields inside a repeater', () => {
  const a = newInner(doc, 'u-people', 'text', config.types);
  let next = addInner(doc, 'u-people', a);
  const b = newInner(next, 'u-people', 'number', config.types);
  next = addInner(next, 'u-people', b);
  assert.deepEqual(next.pages[1].rows[0].fields[1].settings.fields.map((item) => item.handle), ['text', 'number']);

  next = updateInner(next, 'u-people', a.uid, { label: 'Name', settings: { placeholder: 'Ada' } });
  next = moveInner(next, 'u-people', a.uid, 1);
  const inner = next.pages[1].rows[0].fields[1].settings.fields;
  assert.deepEqual(inner.map((item) => item.label), ['Number', 'Name']);
  assert.equal(inner[1].settings.placeholder, 'Ada');
  assert.deepEqual(errorKeys(next, { 'pages.1.rows.0.fields.1.settings.fields.1.handle': 'Taken.' }), { [`${a.uid}.handle`]: 'Taken.' });

  next = removeInner(next, 'u-people', b.uid);
  assert.deepEqual(next.pages[1].rows[0].fields[1].settings.fields.map((item) => item.uid), [a.uid]);
});
