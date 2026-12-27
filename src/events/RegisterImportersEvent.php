<?php

namespace wedevstudios\quickforms\events;

use yii\base\Event;

/**
 * Lets modules and plugins add importers from other form plugins. Each must extend
 * {@see \wedevstudios\quickforms\importers\Importer}.
 */
class RegisterImportersEvent extends Event
{
    /** @var list<\wedevstudios\quickforms\importers\Importer> */
    public array $importers = [];
}
