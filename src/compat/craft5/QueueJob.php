<?php

namespace wedevstudios\quickforms\compat\craft5;

use craft\queue\BaseJob;
use wedevstudios\quickforms\jobs\Tasks;

/**
 * Craft 5 only: runs a plugin task from Craft's queue. It carries IDs and plain values, never objects.
 */
final class QueueJob extends BaseJob
{
    public string $task = '';

    /** @var array<string, scalar|null> */
    public array $args = [];

    public function execute($queue): void
    {
        Tasks::run($this->task, $this->args);
    }

    protected function defaultDescription(): string
    {
        return $this->task;
    }
}
