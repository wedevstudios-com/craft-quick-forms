/*
 * The builder's notifications: keeping them in step with the fields, the server's errors, and the message toolbar.
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  emailFields, insertText, newNotification, notificationErrorKeys, pruneNotifications, recipientsText, renameField,
  routeFields, toggleList, updateNotification, wrapText,
} from '../../builder/src/notifications.js';

const field = (handle, type = 'text') => ({ uid: `u-${handle}`, type, handle, label: `The ${handle}`, settings: {} });
const notification = (changes = {}) => ({
  uid: 'n1', name: 'Team', enabled: true, to: 'team@example.com, {field:email}', routes: null, replyTo: '{field:email}',
  subject: 'From {field:name}', body: 'Hello {field:name}, {field:names}', when: null, ...changes,
});
const doc = {
  pages: [{ uid: 'p0', label: 'One', rows: [{ uid: 'r0', fields: [field('name'), field('email', 'email'), field('topic', 'dropdown')] }] }],
  rules: [],
  notifications: [notification()],
};
const config = {
  addressTypes: ['email'],
  routeTypes: ['dropdown', 'radios'],
  blank: { name: 'Email to the team', enabled: true, to: '', subject: 'New', body: '{allAnswers}', when: null },
};

test('finds the fields that can give an address or choose recipients', () => {
  assert.deepEqual(emailFields(doc, config).map((f) => f.handle), ['email']);
  assert.deepEqual(routeFields(doc, config).map((f) => f.handle), ['topic']);
});

test('adds, changes and removes notifications', () => {
  const added = newNotification(config, 'Copy');
  assert.equal(added.name, 'Copy');
  assert.equal(added.body, '{allAnswers}');
  assert.notEqual(added.uid, undefined);
  // The blank one isn't shared.
  added.when = { match: 'all', conditions: [] };
  assert.equal(config.blank.when, null);

  const renamed = updateNotification(doc, 'n1', { name: 'Sales' });
  assert.equal(renamed.notifications[0].name, 'Sales');
  assert.equal(doc.notifications[0].name, 'Team');
  assert.deepEqual(updateNotification(doc, 'n1', null).notifications, []);
});

test('follows a field’s new handle in addresses, the subject and the message, and only that field’s', () => {
  const next = renameField(doc, 'name', 'fullName');
  assert.equal(next.notifications[0].subject, 'From {field:fullName}');
  assert.equal(next.notifications[0].body, 'Hello {field:fullName}, {field:names}');
  assert.equal(next.notifications[0].to, 'team@example.com, {field:email}');

  assert.equal(renameField(doc, 'missing', 'other'), doc);
  assert.equal(renameField(doc, 'name', 'name'), doc);
  assert.equal(renameField({ ...doc, notifications: [] }, 'name', 'x').notifications.length, 0);
});

test('drops conditions on a field that’s gone, and a choice of recipients by it', () => {
  const withLogic = {
    ...doc,
    notifications: [notification({
      routes: { field: 'u-gone', map: [{ value: 'a', to: 'a@example.com' }] },
      when: { match: 'all', conditions: [{ field: 'u-gone', operator: 'is', value: 'x' }, { match: 'any', conditions: [{ field: 'u-gone', operator: 'isEmpty' }] }] },
    }), notification({ uid: 'n2', routes: { field: 'u-topic', map: [] }, when: { match: 'all', conditions: [{ field: 'u-name', operator: 'isEmpty' }] } })],
  };
  const pruned = pruneNotifications(withLogic);

  assert.equal(pruned.notifications[0].routes, null);
  assert.equal(pruned.notifications[0].when, null);
  assert.deepEqual(pruned.notifications[1], withLogic.notifications[1]);
  // Nothing to change: the same document.
  assert.equal(pruneNotifications(pruned), pruned);
});

test('puts the server’s errors with their notification', () => {
  assert.deepEqual(notificationErrorKeys(doc, { 'notifications.0.subject': 'Give the email a subject.', 'notifications.0': 'x', 'pages': 'y' }), {
    'n1.subject': 'Give the email a subject.',
    'n1.': 'x',
    pages: 'y',
  });
});

test('formats the message as the toolbar does', () => {
  assert.deepEqual(insertText('Hello !', 6, 6, '{form.name}'), { value: 'Hello {form.name}!', caret: 17 });
  assert.deepEqual(wrapText('Say hi now', 4, 6, '**', 'bold'), { value: 'Say **hi** now', selection: [6, 8] });
  assert.deepEqual(wrapText('Say ', 4, 4, '_', 'italic'), { value: 'Say _italic_', selection: [5, 11] });

  const listed = toggleList('Intro\none\ntwo\nend', 7, 11);
  assert.equal(listed.value, 'Intro\n- one\n- two\nend');
  assert.equal(toggleList(listed.value, 7, 12).value, 'Intro\none\ntwo\nend');
});

test('says who gets a notification in words', () => {
  assert.equal(recipientsText(doc.notifications[0], doc), 'team@example.com, “The email”');
  assert.equal(recipientsText(notification({ to: '{field:gone}' }), doc), '{field:gone}');
});
