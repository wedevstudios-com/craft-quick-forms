<?php

namespace wedevstudios\quickforms\elements\concerns;

use wedevstudios\quickforms\compat\craft6\Validation;
use wedevstudios\quickforms\helpers\Compat;

/**
 * Element validation that runs the same way on Craft 5 and Craft 6.
 *
 * Craft 5 validates elements with Yii rules, Craft 6 with Laravel rulesets, and the Yii 2 adapter only
 * partly bridges the two. So the plugin's elements keep their own checks in plain PHP,
 * {@see self::validationErrors()}, and normalise input in {@see self::normalizeValues()}; this trait
 * hooks both into whichever validation the running Craft version uses.
 */
trait ValidatesOnAnyCraft
{
    /**
     * Cleans up user input (trimming, upper-casing codes, …) before validation.
     */
    protected function normalizeValues(): void
    {
    }

    /**
     * The element's own validation errors, as `attribute => messages`.
     *
     * @return array<string, array<int, string|null>>
     */
    abstract protected function validationErrors(): array;

    /**
     * Whether this is an element draft being saved as work in progress (autosave), when only checks
     * that keep the data storable apply, not business rules.
     */
    protected function isWorkInProgress(): bool
    {
        if (!$this->getIsDraft()) {
            return false;
        }
        $scenario = Compat::isCraft6()
            // @phpstan-ignore property.notFound (Craft 6 keeps the scenario on the element's ruleset)
            ? $this->ruleset->getScenario()
            // @phpstan-ignore method.notFound (Craft 5 elements are Yii models)
            : $this->getScenario();

        return $scenario === 'essentials';
    }

    /**
     * Craft 5 (Yii): runs before validation.
     */
    public function beforeValidate(): bool
    {
        $this->normalizeValues();

        // @phpstan-ignore staticMethod.notFound (Craft 6 has no such method)
        return Compat::isCraft6() || parent::beforeValidate();
    }

    /**
     * Craft 6 (Laravel): the element's ruleset calls this before validating.
     */
    public function prepareForValidation(): void
    {
        // @phpstan-ignore staticMethod.notFound (Craft 5 has no such method; it never calls this one)
        parent::prepareForValidation();
        $this->normalizeValues();
    }

    /**
     * Runs after validation on both versions. Craft 6 passes its Laravel validator.
     */
    public function afterValidate(mixed $validator = null): void
    {
        $craft6 = Compat::isCraft6() && Validation::isValidator($validator);
        foreach ($this->validationErrors() as $attribute => $messages) {
            foreach (array_filter($messages) as $message) {
                if ($craft6) {
                    Validation::addError($validator, $attribute, $message);
                } else {
                    $this->addError($attribute, $message);
                }
            }
        }

        if ($validator !== null) {
            // @phpstan-ignore arguments.count (Craft 6 passes the validator on)
            parent::afterValidate($validator);
        } else {
            parent::afterValidate();
        }
    }
}
