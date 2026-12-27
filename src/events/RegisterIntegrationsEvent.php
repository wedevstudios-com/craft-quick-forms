<?php

namespace wedevstudios\quickforms\events;

use wedevstudios\quickforms\integrations\Provider;
use yii\base\Event;

/**
 * Lets modules and plugins add integrations of their own: classes that extend {@see Provider}, each with a handle no
 * other uses.
 */
class RegisterIntegrationsEvent extends Event
{
    /** @var list<class-string<Provider>> */
    public array $types = [];
}
