<?php

namespace wedevstudios\quickforms\jobs;

use InvalidArgumentException;

/**
 * Background work, run by the queue of either Craft version. Each task takes IDs and plain values only, reads
 * the row it's about, and can run more than once without harm: a row that's done is skipped.
 */
final class Tasks
{
    /**
     * @param array<string, scalar|null> $args
     */
    public static function run(string $task, array $args): void
    {
        match ($task) {
            default => throw new InvalidArgumentException("Unknown task: $task"),
        };
    }
}
