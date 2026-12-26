<?php

namespace wedevstudios\quickforms\services;

use Craft;
use craft\base\Component;
use craft\helpers\StringHelper;
use wedevstudios\quickforms\Plugin;

/**
 * The forms a new form can start from. Each is an ordinary document, written in the language of the person who
 * creates it; nothing ties the new form to its starter afterwards.
 */
class Starters extends Component
{
    public const BLANK = 'blank';

    /**
     * The starters, by key, with their names and what they hold.
     *
     * @return array<string, array{name: string, description: string}>
     */
    public function all(): array
    {
        $t = static fn(string $message): string => Craft::t('quick-forms', $message);

        return [
            self::BLANK => ['name' => $t('Blank'), 'description' => $t('One empty page.')],
            'contact' => ['name' => $t('Contact'), 'description' => $t('Name, email, phone, a message and consent.')],
            'feedback' => ['name' => $t('Feedback'), 'description' => $t('A rating and comments, with an optional name and email.')],
            'event' => ['name' => $t('Event sign-up'), 'description' => $t('Name, email, how many people and dietary needs.')],
            'newsletter' => ['name' => $t('Newsletter sign-up'), 'description' => $t('Email, first name and consent.')],
        ];
    }

    /**
     * A new form's document from a starter.
     *
     * @return array<string, mixed>|null Null for a starter that doesn't exist
     */
    public function document(string $key, string $name, string $handle): ?array
    {
        $t = static fn(string $message): string => Craft::t('quick-forms', $message);
        $rows = match ($key) {
            self::BLANK => [],
            'contact' => [
                [$this->field('text', 'firstName', $t('First name'), true, ['autocomplete' => 'given-name']), $this->field('text', 'lastName', $t('Last name'), false, ['autocomplete' => 'family-name'])],
                [$this->field('email', 'email', $t('Email'), true)],
                [$this->field('phone', 'phone', $t('Phone'))],
                [$this->field('textarea', 'message', $t('Message'), true)],
                [$this->field('consent', 'privacy', $t('Privacy'), true)],
            ],
            'feedback' => [
                [$this->field('radios', 'rating', $t('How did we do?'), true, ['options' => $this->options(['Very good' => $t('Very good'), 'Good' => $t('Good'), 'Okay' => $t('Okay'), 'Poor' => $t('Poor'), 'Very poor' => $t('Very poor')])])],
                [$this->field('textarea', 'comments', $t('Comments'))],
                [$this->field('text', 'fullName', $t('Name'), false, ['autocomplete' => 'name']), $this->field('email', 'email', $t('Email'))],
            ],
            'event' => [
                [$this->field('text', 'firstName', $t('First name'), true, ['autocomplete' => 'given-name']), $this->field('text', 'lastName', $t('Last name'), true, ['autocomplete' => 'family-name'])],
                [$this->field('email', 'email', $t('Email'), true)],
                [$this->field('number', 'people', $t('How many people are coming?'), true, ['default' => 1, 'min' => 1, 'max' => 10])],
                [$this->field('checkboxes', 'dietaryNeeds', $t('Dietary needs'), false, ['options' => $this->options(['Vegetarian' => $t('Vegetarian'), 'Vegan' => $t('Vegan'), 'Gluten-free' => $t('Gluten-free'), 'Dairy-free' => $t('Dairy-free')])])],
                [$this->field('textarea', 'anythingElse', $t('Anything else we should know?'))],
            ],
            'newsletter' => [
                [$this->field('email', 'email', $t('Email'), true)],
                [$this->field('text', 'firstName', $t('First name'), false, ['autocomplete' => 'given-name'])],
                [$this->field('consent', 'consent', $t('Consent'), true, ['text' => $t('Send me the newsletter. I can unsubscribe at any time.')])],
            ],
            default => null,
        };
        if ($rows === null) {
            return null;
        }
        $document = Plugin::getInstance()->getDocuments()->blank($name, $handle);
        $document['pages'][0]['rows'] = array_map(static fn(array $fields): array => ['uid' => StringHelper::UUID(), 'fields' => $fields], $rows);

        return Plugin::getInstance()->getDocuments()->normalize($document);
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function field(string $type, string $handle, string $label, bool $required = false, array $settings = []): array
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
     * Choices whose values are their English labels in camel case, so answers read the same in every language.
     *
     * @param array<string, string> $labels Translated labels by English label
     * @return array<int, array{label: string, value: string, selected: bool}>
     */
    private function options(array $labels): array
    {
        $options = [];
        foreach ($labels as $english => $label) {
            $options[] = ['label' => $label, 'value' => StringHelper::toCamelCase($english), 'selected' => false];
        }

        return $options;
    }
}
