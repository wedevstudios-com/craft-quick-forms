<?php

namespace wedevstudios\quickforms\services;

use craft\base\Component;
use InvalidArgumentException;
use wedevstudios\quickforms\events\RegisterFieldTypesEvent;
use wedevstudios\quickforms\fields;
use wedevstudios\quickforms\fields\FieldType;

/**
 * The field types a form can use. A form document names a type by its short name, never by a class, and only
 * registered types are accepted.
 */
class FieldTypes extends Component
{
    public const EVENT_REGISTER_FIELD_TYPES = 'registerFieldTypes';

    /** @var array<string, class-string<FieldType>>|null */
    private ?array $types = null;

    /**
     * @return array<string, class-string<FieldType>> By type name
     */
    public function all(): array
    {
        if ($this->types === null) {
            $event = new RegisterFieldTypesEvent(['types' => [
                fields\Text::class,
                fields\Textarea::class,
                fields\Email::class,
                fields\Number::class,
                fields\Phone::class,
                fields\Website::class,
                fields\Date::class,
                fields\Dropdown::class,
                fields\Radios::class,
                fields\Checkboxes::class,
                fields\Scale::class,
                fields\Consent::class,
                fields\Hidden::class,
                fields\Calculation::class,
                fields\Payment::class,
                fields\Product::class,
                fields\Group::class,
                fields\Repeater::class,
                fields\Table::class,
                fields\FileUpload::class,
                fields\Signature::class,
                fields\Heading::class,
                fields\Paragraph::class,
            ]]);
            $this->trigger(self::EVENT_REGISTER_FIELD_TYPES, $event);
            $this->types = [];
            foreach ($event->types as $class) {
                if (!is_subclass_of($class, FieldType::class)) {
                    throw new InvalidArgumentException("$class isn’t a field type.");
                }
                $this->types[$class::type()] = $class;
            }
        }

        return $this->types;
    }

    /**
     * @return class-string<FieldType>|null
     */
    public function classOf(string $type): ?string
    {
        return $this->all()[$type] ?? null;
    }

    /**
     * The type of a field in a form document, ready to use.
     *
     * @param array<string, mixed> $field
     */
    public function of(array $field): FieldType
    {
        $class = $this->classOf((string)($field['type'] ?? ''));
        if ($class === null) {
            throw new InvalidArgumentException("There’s no field type “{$field['type']}”.");
        }

        return new $class($field);
    }
}
