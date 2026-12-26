<?php

namespace wedevstudios\quickforms\events;

use wedevstudios\quickforms\models\Form;
use yii\base\Event;

/**
 * Lets modules and plugins check a post for spam after the built-in checks. A post with any reason goes to the
 * spam folder. Add `['reason' => 'myCheck', 'detail' => '…']` to catch it, or empty `reasons` to let it through.
 */
class SpamCheckEvent extends Event
{
    public Form $form;

    /** @var array<string, mixed> Valid answers, by field UID */
    public array $values = [];

    /** @var list<array{reason: string, detail?: string}> */
    public array $reasons = [];
}
