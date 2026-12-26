<?php

namespace wedevstudios\quickforms\events;

use yii\base\Event;

/**
 * Lets modules and plugins add field types. Each must extend {@see \wedevstudios\quickforms\fields\FieldType}.
 */
class RegisterFieldTypesEvent extends Event
{
    /** @var array<class-string<\wedevstudios\quickforms\fields\FieldType>> */
    public array $types = [];
}
