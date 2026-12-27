<?php

namespace wedevstudios\quickforms\gql;

use craft\gql\GqlEntityRegistry;
use craft\helpers\Json;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;

/**
 * The GraphQL types of the plugin, made once and registered with Craft's type registry. They describe what
 * {@see \wedevstudios\quickforms\services\Headless} gives: a form's description, a start token and a result.
 * Settings, rules, proofs and results are JSON text, as the JSON endpoints give them.
 */
final class Types
{
    public static function form(): ObjectType
    {
        return self::make('QuickForm', 'A form, in a site’s language, as a front end draws it.', static fn(): array => [
            'uid' => Type::nonNull(Type::string()),
            'handle' => Type::nonNull(Type::string()),
            'name' => Type::nonNull(Type::string()),
            'language' => ['type' => Type::nonNull(Type::string()), 'description' => 'The language of the texts.'],
            'settings' => self::json('The form’s labels and display settings, as JSON.'),
            'pages' => Type::nonNull(Type::listOf(Type::nonNull(self::page()))),
            'rules' => self::json('The form’s rules, as JSON: what shows, what’s required and what’s worked out, by condition.'),
            'protection' => ['type' => Type::nonNull(self::protection()), 'description' => 'What a submit needs besides the answers.'],
        ]);
    }

    public static function page(): ObjectType
    {
        return self::make('QuickFormPage', 'A page of a form.', static fn(): array => [
            'uid' => Type::nonNull(Type::string()),
            'label' => Type::nonNull(Type::string()),
            'rows' => Type::nonNull(Type::listOf(Type::nonNull(self::row()))),
        ]);
    }

    public static function row(): ObjectType
    {
        return self::make('QuickFormRow', 'A row of fields, side by side where there’s room.', static fn(): array => [
            'fields' => Type::nonNull(Type::listOf(Type::nonNull(self::field()))),
        ]);
    }

    public static function field(): ObjectType
    {
        return self::make('QuickFormField', 'A field of a form. Answers are sent by its handle.', static fn(): array => [
            'uid' => Type::nonNull(Type::string()),
            'handle' => Type::nonNull(Type::string()),
            'type' => ['type' => Type::nonNull(Type::string()), 'description' => 'The field type, such as text, email, dropdown or file.'],
            'label' => Type::nonNull(Type::string()),
            'instructions' => Type::nonNull(Type::string()),
            'required' => Type::nonNull(Type::boolean()),
            'hideLabel' => Type::nonNull(Type::boolean()),
            'hasValue' => ['type' => Type::nonNull(Type::boolean()), 'description' => 'Whether the field takes an answer; headings and text don’t.'],
            'valueKind' => ['type' => Type::string(), 'description' => 'The kind of answer: text, number, date, list, file and so on.'],
            'options' => Type::listOf(Type::nonNull(self::option())),
            'fields' => ['type' => Type::listOf(Type::nonNull(self::field())), 'description' => 'The fields inside a group or a repeater.'],
            'settings' => self::json('The field type’s settings, as JSON.'),
        ]);
    }

    public static function option(): ObjectType
    {
        return self::make('QuickFormOption', 'A choice of a field.', static fn(): array => [
            'value' => Type::nonNull(Type::string()),
            'label' => Type::nonNull(Type::string()),
            'selected' => ['type' => Type::nonNull(Type::boolean()), 'description' => 'Whether the choice is chosen to begin with.'],
        ]);
    }

    public static function protection(): ObjectType
    {
        return self::make('QuickFormProtection', 'What a submit needs besides the answers.', static fn(): array => [
            'wait' => ['type' => Type::nonNull(Type::int()), 'description' => 'The seconds to wait at least between the start and the submit.'],
            'proofOfWork' => ['type' => Type::nonNull(Type::boolean()), 'description' => 'Whether the start gives a proof of work to solve.'],
            'captcha' => self::captcha(),
        ]);
    }

    public static function captcha(): ObjectType
    {
        return self::make('QuickFormCaptcha', 'The captcha a form asks for.', static fn(): array => [
            'provider' => Type::nonNull(Type::string()),
            'siteKey' => Type::nonNull(Type::string()),
        ]);
    }

    public static function start(): ObjectType
    {
        return self::make('QuickFormStart', 'A start token for one submit of a form.', static fn(): array => [
            'form' => Type::nonNull(Type::string()),
            'token' => Type::nonNull(Type::string()),
            'wait' => ['type' => Type::nonNull(Type::int()), 'description' => 'The seconds to wait at least before the submit.'],
            'proof' => self::json('The proof of work to solve, as JSON (ALTCHA’s format), or null.'),
            'today' => ['type' => Type::nonNull(Type::string()), 'description' => 'Today in the site’s time zone, for calculations.'],
        ]);
    }

    public static function result(): ObjectType
    {
        return self::make('QuickFormResult', 'What a submit did.', static fn(): array => [
            'success' => Type::nonNull(Type::boolean()),
            'message' => Type::string(),
            'redirect' => ['type' => Type::string(), 'description' => 'Where to send the visitor, for forms that go somewhere after sending.'],
            'errors' => Type::nonNull(Type::listOf(Type::nonNull(self::error()))),
            'results' => self::json('A poll’s results so far, as JSON, for forms that show them.'),
        ]);
    }

    public static function error(): ObjectType
    {
        return self::make('QuickFormError', 'Something to fix before the form can be sent.', static fn(): array => [
            'field' => ['type' => Type::string(), 'description' => 'The field’s handle, or null for the form as a whole.'],
            'message' => Type::nonNull(Type::string()),
        ]);
    }

    /**
     * @return array{type: Type, description: string, resolve: callable}
     */
    private static function json(string $description): array
    {
        return [
            'type' => Type::string(),
            'description' => $description,
            'resolve' => static function(mixed $source, array $arguments, mixed $context, \GraphQL\Type\Definition\ResolveInfo $info): ?string {
                $value = is_array($source) ? ($source[$info->fieldName] ?? null) : null;

                return $value === null ? null : Json::encode($value);
            },
        ];
    }

    /**
     * @param callable(): array<string, mixed> $fields
     */
    private static function make(string $name, string $description, callable $fields): ObjectType
    {
        /** @var ObjectType */
        return GqlEntityRegistry::getOrCreate($name, static fn(): ObjectType => new ObjectType([
            'name' => $name,
            'description' => $description,
            'fields' => $fields,
        ]));
    }
}
