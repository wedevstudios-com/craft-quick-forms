<?php

namespace wedevstudios\quickforms\compat\craft6\ai;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\StructuredAnonymousAgent;
use wedevstudios\quickforms\ai\Generator;

/**
 * One question for the AI provider, whose answer is an object in the shape of a JSON Schema.
 */
#[MaxTokens(Generator::MAX_TOKENS)]
final class SchemaAgent extends StructuredAnonymousAgent
{
    /**
     * @param array<string, mixed> $schema A JSON Schema of an object
     */
    public static function for(string $instructions, array $schema): self
    {
        return new self($instructions, [], [], static fn(JsonSchema $factory): array => array_map(
            static fn(array $property): Type => self::type($factory, $property)->required(),
            $schema['properties'] ?? [],
        ));
    }

    /**
     * The JSON Schema the plugin writes, in Laravel's types: objects, lists, text, numbers, yes or no, and choices.
     *
     * @param array<string, mixed> $schema
     */
    private static function type(JsonSchema $factory, array $schema): Type
    {
        $types = (array)($schema['type'] ?? 'string');
        $nullable = in_array('null', $types, true);
        $type = match (array_values(array_diff($types, ['null']))[0] ?? 'string') {
            'object' => $factory->object(array_map(
                static fn(array $property): Type => self::type($factory, $property)->required(),
                $schema['properties'] ?? [],
            ))->withoutAdditionalProperties(),
            'array' => $factory->array()->items(self::type($factory, $schema['items'] ?? ['type' => 'string'])),
            'number' => $factory->number(),
            'integer' => $factory->integer(),
            'boolean' => $factory->boolean(),
            default => $factory->string(),
        };
        if (isset($schema['enum'])) {
            $type->enum(array_values(array_filter($schema['enum'], static fn(mixed $value): bool => $value !== null)));
        }
        if (isset($schema['description'])) {
            $type->description((string)$schema['description']);
        }

        return $nullable ? $type->nullable() : $type;
    }
}
