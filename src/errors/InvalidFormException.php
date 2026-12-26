<?php

namespace wedevstudios\quickforms\errors;

use RuntimeException;

/**
 * A form, or a file with one, that can't be saved, with what's wrong by path (`pages.0.rows.1.fields.0.handle`).
 */
final class InvalidFormException extends RuntimeException
{
    /**
     * @param array<string, string> $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', array_map(
            static fn(string $path, string $error): string => $path === '' ? $error : "$path: $error",
            array_keys($errors),
            $errors,
        )));
    }
}
