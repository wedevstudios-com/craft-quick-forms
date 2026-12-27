<?php

namespace wedevstudios\quickforms\events;

use wedevstudios\quickforms\models\Form;
use yii\base\Event;

/**
 * A form that was saved or moved to the trash.
 */
class FormEvent extends Event
{
    public Form $form;

    public bool $isNew = false;
}
