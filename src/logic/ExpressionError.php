<?php

namespace wedevstudios\quickforms\logic;

use Exception;

/**
 * A formula that can't be read, or a result that can't be worked out. `kind` says which, for a message in the
 * reader's language: `empty`, `tooLong`, `tooDeep`, `unexpected`, `expected`, `incomplete`, `unclosedText`,
 * `badReference`, `unknownFunction` or `arguments` when reading; `notNumber`, `divisionByZero` or `date` when working
 * it out.
 */
final class ExpressionError extends Exception
{
    /**
     * @param array<string, scalar> $params
     */
    public function __construct(public readonly string $kind, public readonly array $params = [], public readonly int $position = -1)
    {
        parent::__construct($kind);
    }
}
