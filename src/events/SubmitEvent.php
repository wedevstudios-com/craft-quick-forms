<?php

namespace wedevstudios\quickforms\events;

use craft\models\Site;
use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\models\Form;
use yii\base\Event;

/**
 * A post the form accepted: it passed validation and the spam checks, and its submission is kept (unless the form
 * keeps nothing, when `submission` is null). Its emails and integrations haven't gone yet, and a form with a payment
 * hasn't been paid: listen for `Payments::EVENT_AFTER_PAID` for that.
 */
class SubmitEvent extends Event
{
    public Form $form;

    public ?Submission $submission = null;

    /** @var array<string, mixed> Answers, by field UID */
    public array $values = [];

    public ?Site $site = null;
}
