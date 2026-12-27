<?php

namespace wedevstudios\quickforms\tests\Support;

use wedevstudios\quickforms\ai\Answer;
use wedevstudios\quickforms\ai\Generator;
use wedevstudios\quickforms\errors\AiException;

/**
 * An AI service for tests: it answers from a list, and keeps every question it was asked.
 */
final class FakeGenerator implements Generator
{
    /** @var list<array{task: string, instructions: string, material: string, schema: array<string, mixed>, files: list<array{type: string, data: string}>}> */
    public array $asked = [];

    /**
     * @param list<array<string, mixed>|AiException> $answers
     * @param string[] $reads The file types it reads
     */
    public function __construct(public array $answers = [], public array $reads = self::IMAGE_TYPES, public ?string $problem = null)
    {
    }

    public function name(string $task): string
    {
        return 'Fake';
    }

    public function problem(string $task): ?string
    {
        return $this->problem;
    }

    public function reads(string $task, string $mimeType): bool
    {
        return in_array($mimeType, $this->reads, true);
    }

    public function ask(string $task, string $instructions, string $material, array $schema, array $files = [], int $timeout = self::TIMEOUT): Answer
    {
        $this->asked[] = compact('task', 'instructions', 'material', 'schema', 'files');
        $answer = array_shift($this->answers) ?? throw new AiException(AiException::OTHER, 'The fake has no more answers.');
        if ($answer instanceof AiException) {
            throw $answer;
        }

        return new Answer($answer, 100, 20);
    }
}
