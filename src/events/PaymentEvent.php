<?php

namespace wedevstudios\quickforms\events;

use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\models\Form;
use yii\base\Event;

/**
 * A payment the provider says is paid. The form's emails and integrations go right after.
 */
class PaymentEvent extends Event
{
    public Form $form;

    public Submission $submission;

    /** @var array<string, mixed> The payment, as `Payments::one()` gives it */
    public array $payment = [];
}
