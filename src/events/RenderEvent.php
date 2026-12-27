<?php

namespace wedevstudios\quickforms\events;

use wedevstudios\quickforms\models\Form;
use yii\base\Event;

/**
 * A form about to be drawn on a page. Change `options` as a template's `quickForms()` would: `theme`, `classes`,
 * `templates`, `includeCss` and `includeJs`.
 */
class RenderEvent extends Event
{
    public Form $form;

    /** @var array<array-key, mixed> */
    public array $options = [];
}
