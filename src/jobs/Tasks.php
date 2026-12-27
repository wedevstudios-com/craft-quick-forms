<?php

namespace wedevstudios\quickforms\jobs;

use InvalidArgumentException;
use wedevstudios\quickforms\Plugin;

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
            'sendEmail' => Plugin::getInstance()->getEmails()->send((int)$args['id']),
            'exportStep' => Plugin::getInstance()->getExports()->step((int)$args['id']),
            'deliver' => Plugin::getInstance()->getDeliveries()->send((int)$args['id']),
            'import' => Plugin::getInstance()->getImporters()->runAndKeep(
                (string)$args['importer'],
                isset($args['keys']) && $args['keys'] !== '' ? explode(',', (string)$args['keys']) : null,
                isset($args['userId']) ? (int)$args['userId'] : null,
            ),
            default => throw new InvalidArgumentException("Unknown task: $task"),
        };
    }
}
