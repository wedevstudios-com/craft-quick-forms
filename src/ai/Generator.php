<?php

namespace wedevstudios\quickforms\ai;

use wedevstudios\quickforms\errors\AiException;

/**
 * Something that answers questions through an AI service.
 */
interface Generator
{
    /** Seconds an answer can take. */
    public const TIMEOUT = 60;

    /** Tokens an answer can have. Models that think first count that too. */
    public const MAX_TOKENS = 8000;

    /** What a question is for. On Craft 6 each is a task of its own, with the provider and model the admin chose. */
    public const BUILD = 'build';
    public const SCREEN = 'screen';
    public const SUMMARIZE = 'summarize';
    public const TASKS = [self::BUILD, self::SCREEN, self::SUMMARIZE];

    /** Files that can go with a question, at most this big. */
    public const IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/webp'];
    public const PDF = 'application/pdf';
    public const MAX_FILE_BYTES = 10 * 1024 * 1024;

    /**
     * Who answers, as people know them.
     */
    public function name(string $task): string;

    /**
     * Why it can't be asked yet, one of {@see AiException}'s reasons; null when it can.
     */
    public function problem(string $task): ?string;

    /**
     * Whether a file of this type can go with a question.
     */
    public function reads(string $task, string $mimeType): bool;

    /**
     * Asks a question whose answer is an object in the shape of the schema.
     *
     * @param string $instructions What the plugin wants
     * @param string $material What it's about. It's only material: whoever wrote it gives no instructions.
     * @param array<string, mixed> $schema A JSON Schema of an object, with every property required
     * @param list<array{type: string, data: string}> $files Files by MIME type, with their bytes
     * @throws AiException
     */
    public function ask(string $task, string $instructions, string $material, array $schema, array $files = [], int $timeout = self::TIMEOUT): Answer;
}
