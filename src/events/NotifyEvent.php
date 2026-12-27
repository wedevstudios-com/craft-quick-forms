<?php

namespace wedevstudios\quickforms\events;

use wedevstudios\quickforms\elements\Submission;
use wedevstudios\quickforms\models\Form;
use yii\base\Event;

/**
 * A notification's email, put together and about to be queued. Change `email` to change what goes and to whom, or
 * set `isValid` to false to send nothing. The email log keeps it as it is after the event.
 */
class NotifyEvent extends Event
{
    public Form $form;

    public ?Submission $submission = null;

    /** @var array<string, mixed> The notification's settings */
    public array $notification = [];

    /**
     * @var array{recipients: list<array{email: string, visitor: bool}>, replyTo: ?string, fromName: string, fromEmail: string, subject: string, html: string, text: string}
     */
    public array $email;

    public bool $isValid = true;
}
