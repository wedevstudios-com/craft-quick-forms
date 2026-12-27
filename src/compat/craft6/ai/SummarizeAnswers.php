<?php

namespace wedevstudios\quickforms\compat\craft6\ai;

use Craft;
use CraftCms\Cms\Ai\Enums\Capability;
use CraftCms\Cms\Ai\Task;

/**
 * Quick Forms' entry in Craft 6's AI settings for summaries of open answers.
 */
final class SummarizeAnswers extends Task
{
    public const HANDLE = 'quick-forms:summarize';

    public static function handle(): string
    {
        return self::HANDLE;
    }

    public static function label(): string
    {
        return Craft::t('quick-forms', 'Summarize form answers');
    }

    public static function description(): ?string
    {
        return Craft::t('quick-forms', 'Sums up the answers people wrote to a field, from fields a form allows, once enough people have answered.');
    }

    /**
     * @return Capability[]
     */
    public static function requirements(): array
    {
        return [Capability::StructuredOutput];
    }
}
