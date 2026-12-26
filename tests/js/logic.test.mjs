/*
 * Conditions and calculations in the front-end core, held to the cases in tests/fixtures/logic.json, which
 * tests/Unit/LogicTest.php holds the server to as well.
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import {
  evaluate, ExpressionError, fromDays, holds, parse, references, resolve, round, test as testGroup, toDays, toText,
} from '../../src/web/assets/front/dist/logic.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const fixture = JSON.parse(readFileSync(path.join(root, 'tests/fixtures/logic.json'), 'utf8'));

/** Numbers compare by value; everything else exactly. */
function same(actual, expected) {
  if (typeof actual === 'number' && typeof expected === 'number') {
    return actual === expected || (actual === 0 && expected === 0);
  }
  if (Array.isArray(actual) || Array.isArray(expected)) {
    return Array.isArray(actual) && Array.isArray(expected) && actual.length === expected.length
      && actual.every((item, i) => same(item, expected[i]));
  }
  if (actual && expected && typeof actual === 'object' && typeof expected === 'object') {
    const keys = Object.keys(actual);
    return JSON.stringify(keys) === JSON.stringify(Object.keys(expected)) && keys.every((key) => same(actual[key], expected[key]));
  }
  return actual === expected;
}

test('works out every formula as the shared cases say', () => {
  for (const item of fixture.expressions) {
    let outcome;
    try {
      outcome = { result: evaluate(parse(item.formula), item.values ?? {}, fixture.today) };
    } catch (error) {
      if (!(error instanceof ExpressionError)) {
        throw error;
      }
      outcome = { error: error.kind };
    }
    const expected = 'error' in item ? { error: item.error } : { result: item.result };
    assert.ok(same(outcome, expected), `${item.formula}: ${JSON.stringify(outcome)} is not ${JSON.stringify(expected)}`);
  }
});

test('tests each condition as the shared cases say', () => {
  for (const item of fixture.conditions) {
    assert.equal(holds({ operator: item.operator, value: item.value ?? null }, item.answer), item.result, JSON.stringify(item));
  }
  for (const item of fixture.groups) {
    const values = item.values ?? {};
    const handles = Object.fromEntries(Object.keys(values).map((handle) => [`u-${handle}`, handle]));
    assert.equal(testGroup(item.group, values, handles), item.result, JSON.stringify(item));
  }
});

test('works out what each form shows as the shared cases say', () => {
  for (const item of fixture.forms) {
    const result = resolve(item.spec, item.values, fixture.today);
    assert.ok(same(result, item.result), `${item.name}: ${JSON.stringify(result)}`);
  }
});

test('lists the fields a formula reads', () => {
  assert.deepEqual(references('sum({guests.age}) + {fee} * {fee} + if({member}, 1, round({x}, 2))'), ['guests.age', 'fee', 'member', 'x']);
});

test('rounds and writes numbers as the server does', () => {
  assert.equal(round(2.675, 2), 2.68);
  assert.equal(round(-1.5), -2);
  assert.equal(toText(0.000001), '0.000001');
  assert.equal(toText(1.23456789012345), '1.2345678901');
  assert.equal(fromDays(toDays('2026-12-26')), '2026-12-26');
});

test('the logic module has no dependencies and stays small', () => {
  const source = readFileSync(path.join(root, 'src/web/assets/front/dist/logic.js'), 'utf8');
  assert.doesNotMatch(source, /^\s*import\s/m);
  assert.ok(Buffer.byteLength(source) < 28 * 1024, 'logic.js is under 28 KB');
});
