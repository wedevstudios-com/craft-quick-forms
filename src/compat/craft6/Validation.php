<?php

namespace wedevstudios\quickforms\compat\craft6;

use Illuminate\Validation\Validator;

/**
 * Craft 6 only: adds errors to the Laravel validator that is validating an element.
 */
final class Validation
{
    public static function isValidator(mixed $validator): bool
    {
        return $validator instanceof Validator;
    }

    /**
     * Validates only what a new, empty draft needs, as Craft does when it creates one.
     */
    public static function useEssentialsScenario(object $element): void
    {
        $element->ruleset->useScenario(\CraftCms\Cms\Element\Validation\ElementRules::SCENARIO_ESSENTIALS);
    }

    public static function addError(mixed $validator, string $attribute, string $message): void
    {
        if ($validator instanceof Validator) {
            $validator->errors()->add($attribute, $message);
        }
    }
}
