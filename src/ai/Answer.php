<?php

namespace wedevstudios\quickforms\ai;

/**
 * What an AI service answered, and how much it read and wrote for it.
 */
final class Answer
{
    /**
     * @param array<string, mixed> $data The answer, in the shape asked for; nobody has checked it yet
     */
    public function __construct(
        public readonly array $data,
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
    ) {
    }
}
