<?php

namespace wedevstudios\quickforms\integrations;

use RuntimeException;

/**
 * Ends a call with an outcome from deep inside it, such as a token endpoint's refusal.
 */
final class Answered extends RuntimeException
{
    public function __construct(public readonly Outcome $outcome)
    {
        parent::__construct($outcome->summary);
    }
}
