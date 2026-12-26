<?php

use craft\db\Query;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\tests\Support\CraftApp;
use yii\db\Expression;

/**
 * Open item 1 of the plan: Craft's JSON helpers under Craft 6's Yii 2 adapter, on PostgreSQL, MySQL and MariaDB.
 * Values are kept by field UID, so the keys have hyphens.
 */
beforeAll(function() {
    // A table of its own, made outside the tests' transactions: MySQL can't make tables within one.
    $db = Craft::$app->getDb();
    $db->createCommand()->dropTableIfExists('{{%qftest_json}}')->execute();
    $db->createCommand()->createTable('{{%qftest_json}}', ['id' => 'pk', 'data' => $db->getSchema()->createColumnSchemaBuilder('json')])->execute();
    $db->getSchema()->refresh();
});

beforeEach(function() {
    $db = Craft::$app->getDb();
    $this->email = StringHelper::UUID();
    $this->amount = StringHelper::UUID();
    $rows = [
        [$this->email => 'ann@example.test', $this->amount => 9],
        [$this->email => 'bob@example.test', $this->amount => 120.5],
        [$this->email => 'Zoë "Z" O’Neil', $this->amount => 'not a number'],
        [$this->email => '', $this->amount => -3],
        [$this->amount => 40],
    ];
    foreach ($rows as $row) {
        $db->createCommand()->insert('{{%qftest_json}}', ['data' => Compat::json($row)])->execute();
    }
});

afterAll(function() {
    Craft::$app->getDb()->createCommand()->dropTableIfExists('{{%qftest_json}}')->execute();
});

function jsonRows(array $condition): array
{
    return (new Query())->from('{{%qftest_json}}')->where($condition)->orderBy(['id' => SORT_ASC])->select(['data'])->column();
}

it('knows the database', function() {
    expect(Compat::database())->toBe(CraftApp::database());
});

it('writes a JSON column the same way on every database', function() {
    $stored = (new Query())->from('{{%qftest_json}}')->select(['data'])->orderBy(['id' => SORT_ASC])->column();
    expect(Json::decode($stored[0]))->toEqual([$this->email => 'ann@example.test', $this->amount => 9]);
});

it('reads one value from a JSON column on every database', function() {
    $values = (new Query())->from('{{%qftest_json}}')->select(['value' => Compat::jsonValue('data', [$this->email])])->orderBy(['id' => SORT_ASC])->column();
    expect($values)->toBe(['ann@example.test', 'bob@example.test', 'Zoë "Z" O’Neil', '', null]);
});

it('filters by a JSON value with the same meaning on every database', function() {
    $emails = fn(array $condition): array => array_map(fn(string $row) => Json::decode($row)[$this->email] ?? null, jsonRows($condition));

    expect($emails(Compat::jsonCondition('data', [$this->email], '=', 'BOB@example.test')))->toBe(['bob@example.test'])
        ->and($emails(Compat::jsonCondition('data', [$this->email], 'contains', 'ZOË')))->toBe(['Zoë "Z" O’Neil'])
        ->and($emails(Compat::jsonCondition('data', [$this->email], 'contains', '%')))->toBe([])
        ->and($emails(Compat::jsonCondition('data', [$this->email], 'contains', 'example')))->toBe(['ann@example.test', 'bob@example.test'])
        ->and($emails(Compat::jsonCondition('data', [$this->email], 'starts', 'Zoë "Z')))->toBe(['Zoë "Z" O’Neil'])
        ->and($emails(Compat::jsonCondition('data', [$this->email], 'empty')))->toBe(['', null])
        ->and(count(jsonRows(Compat::jsonCondition('data', [$this->email], 'notEmpty'))))->toBe(3)
        ->and(count(jsonRows(Compat::jsonCondition('data', [$this->email], '!=', 'ann@example.test'))))->toBe(4);
});

it('compares JSON numbers as numbers, and ignores text that isn’t one', function() {
    $amounts = fn(array $condition): array => array_map(fn(string $row) => Json::decode($row)[$this->amount], jsonRows($condition));

    expect($amounts(Compat::jsonCondition('data', [$this->amount], '>', 10)))->toBe([120.5, 40])
        ->and($amounts(Compat::jsonCondition('data', [$this->amount], '<=', 9)))->toBe([9, -3])
        ->and($amounts(Compat::jsonCondition('data', [$this->amount], '<', 0)))->toBe([-3]);

    $number = Compat::jsonNumber('data', [$this->amount])->expression;
    $sorted = (new Query())->from('{{%qftest_json}}')->select(['data'])
        ->where(['not', ['is', new Expression($number), null]])
        ->orderBy([new Expression("$number DESC")])->column();
    expect(array_map(fn(string $row) => Json::decode($row)[$this->amount], $sorted))->toBe([120.5, 40, 9, -3]);
});

it('treats a key with dots as one key, not a path', function() {
    $db = Craft::$app->getDb();
    $db->createCommand()->insert('{{%qftest_json}}', ['data' => Compat::json(['a.b' => 'dotted', 'a' => ['b' => 'nested']])])->execute();
    $values = (new Query())->from('{{%qftest_json}}')->select(['value' => Compat::jsonValue('data', ['a.b'])])->column();
    expect(array_values(array_filter($values)))->toBe(['dotted']);
});
