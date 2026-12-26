<?php

namespace wedevstudios\quickforms\tests\Support;

use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use wedevstudios\quickforms\db\Table;
use wedevstudios\quickforms\models\Form;
use wedevstudios\quickforms\Plugin;
use wedevstudios\quickforms\services\Forms as FormsService;

/**
 * Form documents for tests.
 */
final class Forms
{
    /**
     * A field as a document holds it.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function field(string $type, string $handle, string $label, array $settings = [], bool $required = false): array
    {
        return [
            'uid' => StringHelper::UUID(),
            'type' => $type,
            'handle' => $handle,
            'label' => $label,
            'required' => $required,
            'settings' => $settings,
        ];
    }

    /**
     * A contact form with one field of most types, each in its own row but the names.
     *
     * @param array<string, mixed> $overrides Top-level keys to replace
     * @return array<string, mixed>
     */
    public static function contact(string $handle = 'contact', array $overrides = []): array
    {
        $options = [
            ['label' => 'Sales', 'value' => 'sales'],
            ['label' => 'Support', 'value' => 'support'],
        ];

        return [
            'uid' => StringHelper::UUID(),
            'handle' => $handle,
            'name' => 'Contact us',
            'settings' => ['submitLabel' => 'Send message'],
            'pages' => [[
                'uid' => StringHelper::UUID(),
                'label' => 'Your message',
                'rows' => [
                    ['uid' => StringHelper::UUID(), 'fields' => [
                        self::field('text', 'firstName', 'First name', ['autocomplete' => 'given-name'], true),
                        self::field('text', 'lastName', 'Last name', ['autocomplete' => 'family-name']),
                    ]],
                    ['uid' => StringHelper::UUID(), 'fields' => [self::field('email', 'email', 'Email', [], true)]],
                    ['uid' => StringHelper::UUID(), 'fields' => [self::field('dropdown', 'topic', 'Topic', ['options' => $options])]],
                    ['uid' => StringHelper::UUID(), 'fields' => [self::field('textarea', 'message', 'Message', ['rows' => 6], true)]],
                    ['uid' => StringHelper::UUID(), 'fields' => [self::field('number', 'people', 'How many people', ['min' => 1, 'max' => 20])]],
                    ['uid' => StringHelper::UUID(), 'fields' => [self::field('checkboxes', 'interests', 'Interests', ['options' => $options])]],
                    ['uid' => StringHelper::UUID(), 'fields' => [self::field('consent', 'agree', 'Privacy', [], true)]],
                ],
            ]],
            ...$overrides,
        ];
    }

    /**
     * The contact form with one field changed.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    public static function withField(int $row, array $changes, int $index = 0): array
    {
        $document = self::contact();
        $document['pages'][0]['rows'][$row]['fields'][$index] = [...$document['pages'][0]['rows'][$row]['fields'][$index], ...$changes];

        return $document;
    }

    /**
     * Saves a contact form.
     *
     * @param array<string, mixed> $overrides
     */
    public static function save(string $handle = 'contact', array $overrides = []): Form
    {
        return Plugin::getInstance()->getForms()->save(self::contact($handle, $overrides), FormsService::SOURCE_CONSOLE);
    }

    /**
     * Removes every form, for tests that run outside a transaction.
     */
    public static function removeAll(): void
    {
        Db::delete(Table::FORMS);
        Plugin::getInstance()->set('forms', FormsService::class);
    }

    /**
     * A form's row as the database has it, with its document decoded.
     *
     * @return array<string, mixed>
     */
    public static function storedDocument(int $formId): array
    {
        $json = (new Query())->select(['document'])->from(Table::FORMS)->where(['id' => $formId])->scalar();

        return json_decode((string)$json, true, 64, JSON_THROW_ON_ERROR);
    }
}
