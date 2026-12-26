<?php

namespace wedevstudios\quickforms\tests\Support;

use ArrayObject;
use Craft;
use craft\db\Query;
use craft\db\Table as CraftTable;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\helpers\Compat;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\models\SubmitResult;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Deliveries;

/**
 * Integrations' calls in tests: recorded answers instead of the network, deliveries sent as the queue would, and
 * the contact form's usual answers.
 */
final class Calls
{
    /**
     * Answers the plugin's requests in order, and keeps them in the list returned, as
     * `['request' => RequestInterface, 'response' => …]`.
     *
     * @param list<mixed> $answers Responses, or exceptions to throw
     */
    public static function record(array $answers): ArrayObject
    {
        $log = new ArrayObject();
        $stack = HandlerStack::create(new MockHandler($answers));
        $stack->push(Middleware::history($log));
        Compat::$httpHandler = $stack;

        return $log;
    }

    /**
     * Sends every delivery that's due, as the queue's jobs would. Returns how many there were.
     */
    public static function deliver(): int
    {
        $ids = (new Query())->select(['id'])->from(Table::DELIVERIES)
            ->where(['state' => [Deliveries::QUEUED, Deliveries::RETRYING]])
            ->orderBy(['id' => SORT_ASC])->column();
        foreach ($ids as $id) {
            Plugin::getInstance()->getDeliveries()->send((int)$id);
        }

        return count($ids);
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>> Oldest first
     */
    public static function rows(array $filters = []): array
    {
        return array_reverse(Plugin::getInstance()->getDeliveries()->find($filters, 100));
    }

    public static function jobs(): int
    {
        return (int)(new Query())->from(CraftApp::isCraft6() ? '{{%jobs}}' : CraftTable::QUEUE)->count();
    }

    /**
     * Sets an environment variable as Craft reads them.
     */
    public static function env(string $name, string $value): void
    {
        $_SERVER[$name] = $_ENV[$name] = $value;
        putenv("$name=$value");
    }

    /**
     * Sends the contact form ({@see Forms::contact()}) with Ada's answers, changed as given.
     *
     * @param array<string, mixed> $changes
     */
    public static function submit(Form $form, array $changes = []): SubmitResult
    {
        return Plugin::getInstance()->getSubmit()->submit($form, [
            'firstName' => 'Ada',
            'lastName' => 'Lovelace',
            'email' => 'ada@example.com',
            'topic' => 'sales',
            'message' => 'Hello there.',
            'agree' => '1',
            ...$changes,
            'qf' => Visitor::qf($form),
        ], Craft::$app->getSites()->getPrimarySite());
    }
}
