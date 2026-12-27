<?php

namespace wedevstudios\quickforms\compat\craft6\ai;

use Craft;
use CraftCms\Cms\Ai\AiTasks;
use CraftCms\Cms\Ai\Enums\Capability;
use CraftCms\Cms\Ai\Exceptions\AiUnavailableException;
use CraftCms\Cms\Support\Facades\Ai;
use Illuminate\Http\Client\RequestException;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Throwable;
use wedevstudios\quickforms\ai\Answer;
use wedevstudios\quickforms\ai\Generator;
use wedevstudios\quickforms\errors\AiException;

/**
 * Asks the AI provider that Craft 6 is set up with, through the plugin's AI tasks.
 */
final class TaskGenerator implements Generator
{
    private const HANDLES = [
        self::BUILD => BuildForms::HANDLE,
        self::SCREEN => ScreenSubmissions::HANDLE,
        self::SUMMARIZE => SummarizeAnswers::HANDLE,
    ];

    public static function register(): void
    {
        $tasks = app(AiTasks::class);
        $tasks->register(BuildForms::class);
        $tasks->register(ScreenSubmissions::class);
        $tasks->register(SummarizeAnswers::class);
    }

    public function name(string $task): string
    {
        try {
            return ucfirst(Ai::resolve(self::HANDLES[$task])->provider);
        } catch (AiUnavailableException) {
            return '';
        }
    }

    public function problem(string $task): ?string
    {
        try {
            $resolved = Ai::resolve(self::HANDLES[$task]);
        } catch (AiUnavailableException $e) {
            return $e->capability !== null ? AiException::MODEL : AiException::SETUP;
        }

        return Ai::missingKey($resolved->provider) ? AiException::SETUP : null;
    }

    public function reads(string $task, string $mimeType): bool
    {
        return match (true) {
            in_array($mimeType, self::IMAGE_TYPES, true) => Ai::supports(self::HANDLES[$task], Capability::Vision),
            $mimeType === self::PDF => Ai::supports(self::HANDLES[$task], Capability::DocumentInput),
            default => false,
        };
    }

    public function ask(string $task, string $instructions, string $material, array $schema, array $files = [], int $timeout = self::TIMEOUT): Answer
    {
        $attachments = [];
        foreach ($files as $file) {
            if (!$this->reads($task, $file['type']) || strlen($file['data']) > self::MAX_FILE_BYTES) {
                throw new AiException(AiException::FILE);
            }
            $attachments[] = $file['type'] === self::PDF
                ? Document::fromBase64(base64_encode($file['data']), $file['type'])
                : Image::fromBase64(base64_encode($file['data']), $file['type']);
        }
        try {
            $response = Ai::task(self::HANDLES[$task])->prompt(SchemaAgent::for($instructions, $schema), $material, $attachments, timeout: $timeout);
        } catch (AiUnavailableException $e) {
            throw new AiException($e->capability !== null ? AiException::MODEL : AiException::SETUP, previous: $e);
        } catch (Throwable $e) {
            // The message can have parts of the key or the question in it, so only its kind is logged.
            Craft::warning('The AI provider gave no answer: ' . $e::class, 'quick-forms');
            throw new AiException(match (true) {
                $e instanceof InvalidApiKeyException => AiException::KEY,
                $e instanceof InsufficientCreditsException => AiException::QUOTA,
                $e instanceof RateLimitedException, $e instanceof ProviderOverloadedException, $e instanceof ProviderConnectionException => AiException::BUSY,
                $e instanceof RequestException && in_array($e->response->status(), [400, 404, 422], true) => AiException::MODEL,
                $e instanceof RequestException && $e->response->status() >= 500 => AiException::BUSY,
                default => AiException::OTHER,
            }, previous: $e);
        }
        if (!$response instanceof StructuredAgentResponse || !is_array($response->structured)) {
            throw new AiException(AiException::UNUSABLE);
        }

        return new Answer($response->structured, $response->usage->inputTokens, $response->usage->outputTokens);
    }
}
