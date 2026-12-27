<?php

namespace wedevstudios\quickforms\events;

use wedevstudios\quickforms\models\Form;
use yii\base\Event;

/**
 * Lets modules and plugins check a post's answers after the form's own rules and validation, and add errors that
 * show beside the fields, as the built-in ones do. A post with errors isn't kept.
 *
 * Answers are by field UID; {@see value()} and {@see addError()} take a field's handle.
 */
class ValidateEvent extends Event
{
    public Form $form;

    /** @var array<string, mixed> The form in the site's language */
    public array $document = [];

    /** @var array<string, mixed> Answers, by field UID */
    public array $values = [];

    /** @var array<string, list<string>> Errors, by field UID */
    public array $errors = [];

    /** @var array<string, string> Field UIDs, by handle */
    public array $uids = [];

    /**
     * An answer, by the field's handle.
     */
    public function value(string $handle): mixed
    {
        return isset($this->uids[$handle]) ? ($this->values[$this->uids[$handle]] ?? null) : null;
    }

    /**
     * Adds an error to a field, by its handle. The message shows as it is, so translate it first.
     */
    public function addError(string $handle, string $message): void
    {
        if (isset($this->uids[$handle])) {
            $this->errors[$this->uids[$handle]][] = $message;
        }
    }
}
