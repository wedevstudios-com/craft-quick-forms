<?php

namespace wedevstudios\quickforms\models;

use wedevstudios\quickforms\elements\Submission;

/**
 * What became of one post to a form: the answers as they were understood, what's wrong with them, and where the
 * visitor goes next.
 */
final class SubmitResult
{
    /**
     * @param array<string, mixed> $values Answers by field UID, cleaned up, as the form shows them again
     * @param array<string, string[]> $errors Messages by field UID
     * @param string|null $formError A message about the whole form
     * @param string|null $message Plain text to show after a successful post
     * @param string|null $redirect Where to send the visitor after a successful post
     * @param list<array{reason: string, detail?: string}> $spamReasons Why the spam checks caught it; a caught post
     *   may still look like a success to the visitor
     * @param array<string, mixed>|null $results A poll's results so far, to show after a successful post
     */
    public function __construct(
        public readonly bool $success,
        public readonly array $values = [],
        public readonly array $errors = [],
        public readonly ?string $formError = null,
        public readonly ?string $message = null,
        public readonly ?string $redirect = null,
        public readonly ?Submission $submission = null,
        public readonly array $spamReasons = [],
        public readonly ?array $results = null,
    ) {
    }

    public function isSpam(): bool
    {
        return $this->spamReasons !== [];
    }
}
